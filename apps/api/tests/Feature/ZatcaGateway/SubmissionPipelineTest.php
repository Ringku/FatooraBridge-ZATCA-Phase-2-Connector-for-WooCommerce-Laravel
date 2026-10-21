<?php

namespace Tests\Feature\ZatcaGateway;

use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Modules\ZatcaGateway\Application\Actions\ResumeEgsSubmissions;
use App\Modules\ZatcaGateway\Application\Actions\SubmitDocument;
use App\Modules\ZatcaGateway\Contracts\EgsCredentials;
use Database\Seeders\TaxCategorySeeder;
use Database\Seeders\ZatcaErrorCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\InteractsWithAccounts;
use Tests\Concerns\ProvisionsEgsUnits;
use Tests\Support\ZatcaSandboxResponses;
use Tests\TestCase;

/**
 * Signed document -> ZATCA reporting / clearance, against faked ZATCA responses modelled on
 * the official Sandbox API 2.1.0 examples.
 */
class SubmissionPipelineTest extends TestCase
{
    use InteractsWithAccounts, ProvisionsEgsUnits, RefreshDatabase;

    private const REPORTING = self::FAKE_ZATCA_URL.'/invoices/reporting/single';

    private const CLEARANCE = self::FAKE_ZATCA_URL.'/invoices/clearance/single';

    private Organization $org;

    private string $key;

    private string $egs;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['fatoora.validation.sdk.run_on_create' => false]);
        $this->seedAccessControl();
        $this->seed([TaxCategorySeeder::class, ZatcaErrorCatalogSeeder::class]);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill([
            'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write', 'invoices:submit']);
        $this->egs = $this->provisionEgsUnit($this->org);
    }

    #[Test]
    public function simplified_invoices_are_reported_with_the_stored_signed_xml(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::reported())]);

        $document = $this->document($this->createInvoice());

        $this->assertSame('REPORTED', $document->status->value);
        $this->assertSame('reported', $document->zatca_status);
        $submission = DB::table('submissions')->where('document_id', $document->id)->first();
        $this->assertSame(['reporting', 'succeeded', 1], [$submission->channel, $submission->status, $submission->attempt_count]);

        $signedXml = $this->tenant(fn () => app(ArtifactStore::class)->get($document, 'signed_xml'));
        $certificate = DB::table('certificates')->value('certificate_pem');
        Http::assertSent(fn (Request $request) => $request->url() === self::REPORTING
            && $request->hasHeader('Clearance-Status', '1')
            && $request->hasHeader('Accept-Version', 'V2')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(EgsCredentials::binarySecurityToken($certificate).':test-secret'))
            && $request['uuid'] === $document->zatca_uuid
            && $request['invoiceHash'] === DB::table('document_hashes')->where('document_id', $document->id)->value('invoice_hash')
            && $request['invoice'] === base64_encode($signedXml));

        $attempt = DB::table('submission_attempts')->first();
        $this->assertSame([1, 'reporting', 200, 'accepted', null], [$attempt->attempt_no, $attempt->endpoint, $attempt->http_status, $attempt->outcome, $attempt->failure_class]);
        $response = DB::table('zatca_responses')->where('submission_attempt_id', $attempt->id)->first();
        $this->assertSame('REPORTED', $response->status_value);
        $raw = Storage::disk('local')->get($response->raw_storage_key);
        $this->assertStringContainsString('XSD_ZATCA_VALID', $raw);
        $this->assertStringNotContainsString('test-secret', $raw.json_encode(DB::table('submission_attempts')->get()));
    }

    #[Test]
    public function standard_invoices_are_cleared_and_the_cleared_xml_is_what_the_buyer_gets(): void
    {
        Http::fake([self::CLEARANCE => fn (Request $request) => Http::response(ZatcaSandboxResponses::cleared(base64_decode($request['invoice']).'<!-- cleared by ZATCA -->'))]);

        $id = $this->createInvoice(standard: true);
        $document = $this->document($id);

        $this->assertSame('CLEARED', $document->status->value);
        Http::assertSent(fn (Request $request) => $request->url() === self::CLEARANCE && $request->hasHeader('Clearance-Status', '1'));

        $cleared = $this->withToken($this->key)->get("/api/v1/invoices/{$id}/xml")->assertOk();
        $this->assertSame('cleared', $cleared->headers->get('X-Fatoora-Xml-Variant'));
        $this->assertStringEndsWith('<!-- cleared by ZATCA -->', $cleared->getContent());

        $signed = $this->withToken($this->key)->get("/api/v1/invoices/{$id}/xml?variant=signed")->assertOk();
        $this->assertSame('signed', $signed->headers->get('X-Fatoora-Xml-Variant'));
        $this->assertStringNotContainsString('cleared by ZATCA', $signed->getContent());
    }

    #[Test]
    public function a_clearance_answer_without_the_cleared_invoice_is_not_trusted(): void
    {
        Http::fake([self::CLEARANCE => Http::response(['validationResults' => ['status' => 'PASS'], 'clearanceStatus' => 'CLEARED'])]);

        $document = $this->document($this->createInvoice(standard: true));

        $this->assertSame('FAILED', $document->status->value);
        $this->assertSame('unknown', DB::table('submissions')->value('last_failure_class'));
    }

    #[Test]
    public function warnings_are_kept_verbatim_and_explained(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::reportedWithWarnings(), 202)]);

        $id = $this->createInvoice();

        $this->assertSame('REPORTED_WITH_WARNINGS', $this->document($id)->status->value);
        $messages = $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/submission")
            ->assertOk()
            ->assertJsonPath('data.submission.status', 'succeeded')
            ->json('data.attempts.0.messages');
        $warning = collect($messages)->firstWhere('code', 'BR-KSA-98');
        $this->assertStringStartsWith('[BR-KSA-98]', $warning['message'], 'ZATCA text is unchanged');
        $this->assertSame('FatooraBridge interpretation', $warning['explanation']['label']);

        $layer = collect($this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/validation")->json('data.layers'))->firstWhere('layer', 'submission');
        $this->assertSame('passed', $layer['status']);
        $this->assertContains('BR-KSA-98', array_column($layer['issues'], 'code'));
    }

    #[Test]
    public function rejected_documents_are_final_and_cannot_be_retried(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::notReported(), 400)]);

        $id = $this->createInvoice();

        $this->assertSame('REJECTED', $this->document($id)->status->value);
        $this->assertSame(['rejected', 'permanent'], [DB::table('submissions')->value('status'), DB::table('submissions')->value('last_failure_class')]);
        $layer = collect($this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/validation")->json('data.layers'))->firstWhere('layer', 'submission');
        $this->assertSame('failed', $layer['status']);
        $error = collect($layer['issues'])->firstWhere('severity', 'error');
        $this->assertSame(['invalid-invoice-hash', 'zatca_api'], [$error['code'], $error['source']]);

        $this->withToken($this->key)->postJson("/api/v1/invoices/{$id}/retry")->assertStatus(409)->assertJsonPath('error.code', 'SUBMISSION_NOT_RETRYABLE');
        Http::assertSentCount(1);
    }

    #[Test]
    public function transient_failures_are_retried_with_the_identical_payload(): void
    {
        Http::fake([self::REPORTING => Http::sequence()
            ->push(ZatcaSandboxResponses::serverError(), 500)
            ->push(ZatcaSandboxResponses::reported())]);

        $id = $this->createInvoice();
        $document = $this->document($id);
        $this->assertSame('RETRYING', $document->status->value);
        $submission = DB::table('submissions')->first();
        $this->assertSame('retry_scheduled', $submission->status);
        $this->assertTrue(now()->addSeconds(40)->lt($submission->next_attempt_at), 'backoff of about a minute');

        $this->artisan('fatoora:submissions:dispatch')->assertSuccessful();
        Http::assertSentCount(1); // not due yet

        $this->travel(5)->minutes();
        $this->artisan('fatoora:submissions:dispatch')->assertSuccessful();

        $this->assertSame('REPORTED', $this->document($id)->status->value);
        $this->assertSame(['server_error', 'accepted'], DB::table('submission_attempts')->orderBy('attempt_no')->pluck('outcome')->all());
        $bodies = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->body())->unique();
        $this->assertCount(1, $bodies, 'the retry resends exactly the same request');
    }

    #[Test]
    public function exhausted_retries_fail_and_a_manual_retry_starts_a_new_round(): void
    {
        config(['fatoora.submission.max_attempts' => 2]);
        Http::fake([self::REPORTING => Http::sequence()
            ->push(ZatcaSandboxResponses::serverError(), 503)
            ->push(ZatcaSandboxResponses::serverError(), 503)
            ->push(ZatcaSandboxResponses::reported())]);

        $id = $this->createInvoice();
        $this->travel(5)->minutes();
        $this->artisan('fatoora:submissions:dispatch');

        $this->assertSame('FAILED', $this->document($id)->status->value);
        $this->assertSame('transient', DB::table('submissions')->value('last_failure_class'));

        $this->withToken($this->key)->postJson("/api/v1/invoices/{$id}/retry")->assertStatus(202);

        $this->assertSame('REPORTED', $this->document($id)->status->value);
        $this->assertSame([1, 2, 3], DB::table('submission_attempts')->orderBy('attempt_no')->pluck('attempt_no')->all());
    }

    #[Test]
    public function connection_errors_are_transient(): void
    {
        Http::fake([self::REPORTING => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

        $document = $this->document($this->createInvoice());

        $this->assertSame('RETRYING', $document->status->value);
        $attempt = DB::table('submission_attempts')->first();
        $this->assertSame(['transport_error', 'transient', null], [$attempt->outcome, $attempt->failure_class, $attempt->http_status]);
        $this->assertStringContainsString('timed out', $attempt->error_message);
    }

    #[Test]
    public function credential_errors_pause_the_egs_unit_until_it_is_fixed(): void
    {
        Http::fake([self::REPORTING => Http::sequence()
            ->push(null, 401)
            ->push(ZatcaSandboxResponses::reported())]);

        $id = $this->createInvoice();

        $document = $this->document($id);
        $this->assertSame(['RETRYING', 'paused_credentials'], [$document->status->value, $document->zatca_status]);
        $this->assertSame('paused', DB::table('submissions')->value('status'));
        $this->assertSame('credential_error', DB::table('egs_units')->where('id', $this->egs)->value('status'));

        // No retries are burnt while paused, and new documents are not signed with the unit.
        $this->travel(2)->hours();
        $this->artisan('fatoora:submissions:dispatch');
        Http::assertSentCount(1);
        $this->assertSame('QUEUED', $this->document($this->createInvoice())->status->value);

        $this->assertSame(1, $this->tenant(fn () => app(ResumeEgsSubmissions::class)->handle($this->egs)));

        $this->assertSame('REPORTED', $this->document($id)->status->value);
        $this->assertSame('active', DB::table('egs_units')->where('id', $this->egs)->value('status'));
    }

    #[Test]
    public function standard_documents_are_reported_when_zatca_has_clearance_switched_off(): void
    {
        Http::fake([
            self::CLEARANCE => Http::response(ZatcaSandboxResponses::clearanceDisabled(), 303),
            self::REPORTING => Http::response(ZatcaSandboxResponses::reported()),
        ]);

        $document = $this->document($this->createInvoice(standard: true));

        $this->assertSame('REPORTED', $document->status->value);
        $this->assertSame('reporting', DB::table('submissions')->value('channel'));
        $this->assertSame(['clearance', 'reporting'], DB::table('submission_attempts')->orderBy('attempt_no')->pluck('endpoint')->all());
        Http::assertSent(fn (Request $request) => $request->url() === self::REPORTING && $request->hasHeader('Clearance-Status', '0'));
        $this->assertDatabaseHas('document_events', ['document_id' => $document->id, 'type' => 'clearance_disabled']);
    }

    #[Test]
    public function a_duplicate_answer_counts_as_reported(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::alreadyReported(), 409)]);

        $document = $this->document($this->createInvoice());

        $this->assertSame('REPORTED', $document->status->value);
        $this->assertSame(0, DB::table('validation_results')->where('layer', 'submission')->count(), 'a duplicate says nothing about this document');
    }

    #[Test]
    public function a_crashed_worker_is_recovered_by_resending_the_same_document(): void
    {
        $calls = 0;
        Http::fake([self::REPORTING => function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('worker killed');
            }

            return Http::response(ZatcaSandboxResponses::reported());
        }]);
        config(['fatoora.submission.auto' => false]);
        $document = $this->document($this->createInvoice());

        try {
            $this->tenant(fn () => app(SubmitDocument::class)->handle($document));
            $this->fail('The simulated crash should propagate.');
        } catch (RuntimeException) {
        }
        $this->assertSame(['SUBMITTED', 'in_flight'], [$this->document($document->id)->status->value, DB::table('submissions')->value('status')]);

        $this->artisan('fatoora:submissions:dispatch');
        $this->assertSame('SUBMITTED', $this->document($document->id)->status->value, 'a fresh claim is left alone');

        $this->travel(11)->minutes();
        $this->artisan('fatoora:submissions:dispatch');

        $this->assertSame('REPORTED', $this->document($document->id)->status->value);
        $this->assertDatabaseHas('document_events', ['document_id' => $document->id, 'type' => 'submission_reconciled']);
    }

    #[Test]
    public function documents_with_auto_submit_off_wait_for_an_explicit_submit(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::reported())]);

        $id = $this->createInvoice(extra: ['auto_submit' => false]);
        $this->travel(1)->hours();
        $this->artisan('fatoora:submissions:dispatch');
        $this->assertSame('SIGNED', $this->document($id)->status->value);
        Http::assertNothingSent();

        $this->withToken($this->key)->postJson("/api/v1/invoices/{$id}/submit")->assertStatus(202);

        $this->assertSame('REPORTED', $this->document($id)->status->value);
        $this->withToken($this->key)->postJson("/api/v1/invoices/{$id}/submit")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_SUBMITTABLE');
    }

    #[Test]
    public function lost_submit_jobs_are_found_across_organizations_under_row_level_security(): void
    {
        Http::fake([self::REPORTING => Http::response(ZatcaSandboxResponses::reported())]);
        config(['fatoora.submission.auto' => false]);
        $id = $this->createInvoice(); // signed, auto_submit on, but its job never ran
        config(['fatoora.submission.auto' => true]);
        $this->travel(11)->minutes();

        // The runtime role sees no tenant rows without a tenant, yet the definer function finds the work.
        DB::statement('SET ROLE '.config('database.app_role'));
        try {
            $this->assertSame(0, DB::table('documents')->count());
            $due = DB::select('SELECT document_id FROM fb_due_submissions(?, ?, 10)', [now(), now()->subMinutes(10)]);
        } finally {
            DB::statement('RESET ROLE');
        }
        $this->assertSame([$id], array_column($due, 'document_id'));

        $this->artisan('fatoora:submissions:dispatch');
        $this->assertSame('REPORTED', $this->document($id)->status->value);
    }

    /** @param  array<string, mixed>  $extra */
    private function createInvoice(bool $standard = false, array $extra = []): string
    {
        $buyer = $standard ? ['customer' => [
            'name' => 'Buyer Co', 'vat_number' => '300000000000003',
            'address' => ['street' => 'Olaya Street', 'building_number' => '4321', 'district' => 'Al Malqa', 'city' => 'Riyadh', 'postal_code' => '13521', 'country_subentity' => 'Riyadh Region', 'country_code' => 'SA'],
        ]] : [];

        return $this->withToken($this->key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-'.Str::random(6), 'kind' => $standard ? 'standard' : 'simplified',
                'issue_date' => '2026-10-21', 'issue_time' => '10:00:00', 'supply_date' => '2026-10-21',
                'currency' => 'SAR', 'payment' => ['means_code' => '10'],
                'lines' => [['name' => 'Item', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
                ...$buyer,
                ...$extra,
            ])->assertStatus(202)->json('data.id');
    }

    private function document(string $id): Document
    {
        return $this->tenant(fn () => Document::query()->findOrFail($id));
    }

    private function tenant(\Closure $callback): mixed
    {
        return app(TenantContext::class)->run($this->org->id, $callback);
    }
}
