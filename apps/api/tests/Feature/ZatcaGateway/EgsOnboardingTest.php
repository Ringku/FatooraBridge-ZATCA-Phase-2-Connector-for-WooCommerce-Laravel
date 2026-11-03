<?php

namespace Tests\Feature\ZatcaGateway;

use App\Models\User;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\TaxCategorySeeder;
use Database\Seeders\ZatcaApiProfileSeeder;
use Database\Seeders\ZatcaErrorCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\Support\TestSigningKeys;
use Tests\Support\ZatcaSandboxResponses;
use Tests\TestCase;

/**
 * Onboarding wizard against a faked ZATCA developer portal that behaves like the sandbox:
 * it issues real certificates for the CSRs it receives (from a throwaway test CA).
 */
class EgsOnboardingTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private const ZATCA = 'https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal';

    private const OTP = '482913';

    private User $user;

    private Organization $org;

    /** CSR of the last CSID request, so the faked production CSID is issued for the same key. */
    private ?string $lastCsr = null;

    private bool $renewalNeedsCompliance = false;

    private int $failComplianceChecks = 0;

    private bool $rejectOtp = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['fatoora.validation.sdk.run_on_create' => false]);
        $this->seedAccessControl();
        $this->seed([TaxCategorySeeder::class, ZatcaApiProfileSeeder::class, ZatcaErrorCatalogSeeder::class]);

        ['user' => $this->user, 'organization' => $this->org] = $this->registerAccount();
        $this->completeProfile($this->org);
        $this->fakeZatca();
    }

    #[Test]
    public function an_egs_unit_is_onboarded_end_to_end_and_then_signs_and_reports_documents(): void
    {
        $session = $this->start()->assertStatus(201)
            ->assertJsonPath('data.current_step', 2)
            ->assertJsonPath('data.egs_unit.status', 'onboarding')
            ->json('data');
        $this->assertMatchesRegularExpression('/^1-FatooraBridge\|2-1\.0\|3-[0-9a-f-]{36}$/', $session['egs_unit']['serial_number']);

        $this->wizard()->postJson("/app/onboarding/{$session['id']}/compliance-csid", ['otp' => '12345'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_OTP');
        $this->wizard()->postJson("/app/onboarding/{$session['id']}/production-csid")
            ->assertStatus(409)->assertJsonPath('error.code', 'ONBOARDING_STEP_NOT_AVAILABLE');

        $this->wizard()->postJson("/app/onboarding/{$session['id']}/compliance-csid", ['otp' => self::OTP])
            ->assertOk()->assertJsonPath('data.current_step', 3)->assertJsonPath('data.steps.compliance_csid.status', 'done');
        Http::assertSent(fn (Request $r) => $r->url() === self::ZATCA.'/compliance' && $r->hasHeader('OTP', self::OTP) && $r->hasHeader('Accept-Version', 'V2'));

        $checks = $this->wizard()->postJson("/app/onboarding/{$session['id']}/compliance-checks")
            ->assertOk()->assertJsonPath('data.current_step', 4)->json('data.compliance_checks');
        $this->assertSame([
            'standard-invoice', 'standard-debit_note', 'standard-credit_note',
            'simplified-invoice', 'simplified-debit_note', 'simplified-credit_note',
        ], array_keys($checks), 'guideline §3.3.4.2: invoice, debit and credit note per declared kind');
        $this->assertSame(['passed'], array_values(array_unique(array_column($checks, 'status'))));
        $this->assertSame(6, DB::table('compliance_checks')->where('status', 'passed')->count());

        $this->wizard()->postJson("/app/onboarding/{$session['id']}/production-csid")
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.egs_unit.status', 'active');

        // The new unit signs and reports real documents with its production CSID.
        $key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);
        $id = $this->withToken($key)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/invoices', [
            'number' => 'INV-1', 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
            'currency' => 'SAR', 'payment' => ['means_code' => '10'],
            'lines' => [['name' => 'Item', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 'S', 'vat_rate' => '15']],
        ])->assertStatus(202)->json('data.id');

        $document = app(TenantContext::class)->run($this->org->id, fn () => Document::query()->findOrFail($id));
        $this->assertSame(['REPORTED', $session['egs_unit']['id'], 1], [$document->status->value, $document->egs_unit_id, $document->icv]);
        Http::assertSent(fn (Request $r) => $r->url() === self::ZATCA.'/invoices/reporting/single'
            && str_ends_with(base64_decode(substr($r->header('Authorization')[0], 6)), ':production-secret'));

        // The OTP is never stored.
        foreach (['onboarding_sessions', 'audit_logs', 'compliance_checks', 'zatca_credentials'] as $table) {
            $this->assertStringNotContainsString(self::OTP, (string) json_encode(DB::table($table)->get()), $table);
        }
    }

    #[Test]
    public function an_incomplete_organization_profile_is_reported_before_any_otp_is_spent(): void
    {
        $this->org->forceFill(['street' => null, 'postal_code' => null])->save();

        $this->start()->assertStatus(422)->assertJsonPath('error.code', 'ORGANIZATION_PROFILE_INCOMPLETE');

        $this->assertSame(0, DB::table('egs_units')->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function unverified_zatca_environments_cannot_be_onboarded(): void
    {
        $this->start(['environment' => 'production'])->assertStatus(422)->assertJsonPath('error.code', 'ZATCA_ENVIRONMENT_NOT_AVAILABLE');
        $this->start(['environment' => 'simulation'])->assertStatus(422)->assertJsonPath('error.code', 'ZATCA_ENVIRONMENT_NOT_AVAILABLE');
    }

    #[Test]
    public function csr_rules_are_enforced(): void
    {
        $this->org->forceFill(['vat_number' => '399999999910003'])->save(); // 11th digit 1: VAT group

        $this->start(['branch_name' => 'Riyadh Branch'])->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_CSR_INPUT')
            ->assertJsonPath('error.details.0.field', 'organizationUnit');
        $this->start(['organization_unit' => '3999999999'])->assertStatus(201);
    }

    #[Test]
    public function failed_compliance_checks_block_the_production_csid_until_they_pass(): void
    {
        $this->failComplianceChecks = 1;
        $sessionId = $this->start()->json('data.id');
        $this->wizard()->postJson("/app/onboarding/{$sessionId}/compliance-csid", ['otp' => self::OTP])->assertOk();

        $checks = $this->wizard()->postJson("/app/onboarding/{$sessionId}/compliance-checks")
            ->assertOk()->assertJsonPath('data.current_step', 3)->assertJsonPath('data.steps.compliance_checks.status', 'failed')
            ->json('data.compliance_checks');
        $this->assertSame('failed', $checks['standard-invoice']['status']);
        $this->assertSame('invalid-invoice-hash', $checks['standard-invoice']['messages'][1]['code']);
        $this->assertSame('FatooraBridge interpretation', $checks['standard-invoice']['messages'][1]['explanation']['label']);
        $this->wizard()->postJson("/app/onboarding/{$sessionId}/production-csid")->assertStatus(409);

        $this->wizard()->postJson("/app/onboarding/{$sessionId}/compliance-checks")->assertOk()->assertJsonPath('data.current_step', 4);
    }

    #[Test]
    public function zatca_refusing_the_otp_is_explained(): void
    {
        $this->rejectOtp = true;
        $sessionId = $this->start()->json('data.id');

        $this->wizard()->postJson("/app/onboarding/{$sessionId}/compliance-csid", ['otp' => '111111'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'COMPLIANCE_CSID_FAILED')
            ->assertJsonPath('error.details.0.code', 'Invalid-OTP')
            ->assertJsonPath('error.details.0.explanation.title', 'OTP not accepted');
        $this->wizard()->getJson("/app/onboarding/{$sessionId}")->assertJsonPath('data.current_step', 2);
    }

    #[Test]
    public function the_production_csid_is_renewed_with_a_new_key_and_the_chain_continues(): void
    {
        $egsId = $this->onboard();
        $oldKey = DB::table('egs_units')->where('id', $egsId)->value('signing_key_ref');

        $this->wizard()->postJson("/app/egs-units/{$egsId}/renew", ['otp' => self::OTP])->assertOk();

        $this->assertNotSame($oldKey, DB::table('egs_units')->where('id', $egsId)->value('signing_key_ref'));
        $this->assertSame(['superseded', 'active'], DB::table('zatca_credentials')->where('egs_unit_id', $egsId)->where('kind', 'production')->orderBy('issued_at')->orderBy('id')->pluck('status')->all());
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->url() === self::ZATCA.'/production/csids' && $r->hasHeader('OTP', self::OTP));
    }

    #[Test]
    public function a_renewal_that_needs_compliance_checks_leaves_the_unit_unchanged(): void
    {
        $egsId = $this->onboard();
        $before = DB::table('egs_units')->where('id', $egsId)->value('signing_key_ref');
        $this->renewalNeedsCompliance = true;

        $this->wizard()->postJson("/app/egs-units/{$egsId}/renew", ['otp' => self::OTP])
            ->assertStatus(409)->assertJsonPath('error.code', 'RENEWAL_REQUIRES_COMPLIANCE');

        $this->assertSame($before, DB::table('egs_units')->where('id', $egsId)->value('signing_key_ref'));
        $this->assertSame(1, DB::table('vault_secrets')->where('purpose', 'egs_signing_key')->whereNotNull('destroyed_at')->count(), 'the unused new key is destroyed');
    }

    #[Test]
    public function only_members_allowed_to_onboard_can_do_it(): void
    {
        ['user' => $viewer, 'organization' => $viewerOrg] = $this->registerAccount(OrganizationType::Merchant, 'viewer');

        $this->actingAs($viewer)->spa($viewerOrg)->postJson('/app/egs-units', $this->input())->assertStatus(403);
        $this->actingAs($viewer)->spa($viewerOrg)->getJson('/app/egs-units')->assertOk();
    }

    #[Test]
    public function expiring_certificates_are_reported(): void
    {
        $this->onboard();

        $this->artisan('fatoora:certificates:check', ['--days' => 60, '--database' => config('database.default')])
            ->expectsOutputToContain('Main counter')
            ->assertSuccessful();
        $this->wizard()->getJson('/app/egs-units')->assertJsonPath('data.0.certificate.expires_soon', true);
    }

    #[Test]
    public function an_unfinished_onboarding_can_be_resumed_from_the_unit_list(): void
    {
        $session = $this->start()->assertCreated()->json('data');

        $this->wizard()->getJson('/app/egs-units')
            ->assertJsonPath('data.0.status', 'onboarding')
            ->assertJsonPath('data.0.onboarding_session_id', $session['id']);

        $this->onboardSession($session['id']);
        $this->wizard()->getJson('/app/egs-units')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.onboarding_session_id', null);
    }

    private function onboardSession(string $id): void
    {
        $this->wizard()->postJson("/app/onboarding/{$id}/compliance-csid", ['otp' => self::OTP])->assertOk();
        $this->wizard()->postJson("/app/onboarding/{$id}/compliance-checks")->assertOk();
        $this->wizard()->postJson("/app/onboarding/{$id}/production-csid")->assertOk();
    }

    private function onboard(): string
    {
        $session = $this->start()->json('data');
        $this->wizard()->postJson("/app/onboarding/{$session['id']}/compliance-csid", ['otp' => self::OTP])->assertOk();
        $this->wizard()->postJson("/app/onboarding/{$session['id']}/compliance-checks")->assertOk();
        $this->wizard()->postJson("/app/onboarding/{$session['id']}/production-csid")->assertOk();

        return $session['egs_unit']['id'];
    }

    /** @param  array<string, mixed>  $overrides */
    private function start(array $overrides = []): TestResponse
    {
        return $this->wizard()->postJson('/app/egs-units', $this->input($overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    private function input(array $overrides = []): array
    {
        return [
            'name' => 'Main counter '.Str::random(4), 'environment' => 'sandbox', 'invoice_type' => '1100',
            'location' => 'RRRD2929', 'industry' => 'Retail', 'branch_name' => 'Riyadh Branch',
            ...$overrides,
        ];
    }

    private function wizard(): static
    {
        return $this->actingAs($this->user)->spa($this->org);
    }

    private function completeProfile(Organization $organization): void
    {
        $organization->forceFill([
            'legal_name' => 'Fatoora Bridge Test Trading Co.', 'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
    }

    private function fakeZatca(): void
    {
        $issue = function (string $csrPem, string $secret) {
            $certificate = TestSigningKeys::certificateForCsr($csrPem);
            $token = base64_encode((string) preg_replace('/-----[^-]+-----|\s+/', '', $certificate));

            return Http::response(['requestID' => 1234567890123, 'dispositionMessage' => 'ISSUED', 'binarySecurityToken' => $token, 'secret' => $secret]);
        };

        Http::fake([
            self::ZATCA.'/compliance' => function (Request $request) use ($issue) {
                if ($this->rejectOtp) {
                    return Http::response(ZatcaSandboxResponses::invalidOtp(), 400);
                }
                $this->lastCsr = base64_decode($request['csr']);

                return $issue($this->lastCsr, 'compliance-secret');
            },
            self::ZATCA.'/compliance/invoices' => function () {
                if ($this->failComplianceChecks-- > 0) {
                    return Http::response(ZatcaSandboxResponses::notReported(), 400);
                }

                return Http::response(ZatcaSandboxResponses::reported());
            },
            self::ZATCA.'/production/csids' => function (Request $request) use ($issue) {
                if ($request->method() === 'PATCH') {
                    if ($this->renewalNeedsCompliance) {
                        return Http::response(ZatcaSandboxResponses::notCompliant(), 428);
                    }
                    $this->lastCsr = base64_decode($request['csr']);
                }

                return $issue((string) $this->lastCsr, 'production-secret');
            },
            self::ZATCA.'/invoices/reporting/single' => Http::response(ZatcaSandboxResponses::reported()),
        ]);
    }
}
