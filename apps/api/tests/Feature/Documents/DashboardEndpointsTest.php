<?php

namespace Tests\Feature\Documents;

use App\Models\User;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Modules\ZatcaGateway\Contracts\ErrorCatalog;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

/**
 * Endpoints the dashboard SPA needs beyond the public API: overview summary, business
 * profile, per-document timeline and validation, and the permissions sent with the user.
 */
class DashboardEndpointsTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Organization $org;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['fatoora.validation.on_create' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill(['vat_number' => '310122393500003'])->save();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);
    }

    #[Test]
    public function the_summary_counts_documents_of_the_selected_environment_and_reports_health(): void
    {
        $first = $this->createInvoice();
        $this->createInvoice();
        DB::table('documents')->where('id', $first)->update(['status' => 'REJECTED']);

        $response = $this->actingAs($this->owner())->spa($this->org)->getJson('/app/dashboard/summary?environment=test')
            ->assertOk()
            ->assertJsonPath('data.environment', 'test')
            ->assertJsonPath('data.totals.all', 2)
            ->assertJsonPath('data.totals.needs_attention', 1)
            ->assertJsonPath('data.by_status.REJECTED', 1)
            ->assertJsonPath('data.attention.0.id', $first)
            ->assertJsonCount(30, 'data.daily')
            ->assertJsonPath('data.egs.active', 0)
            ->assertJsonPath('data.health.level', 'amber');

        $codes = array_column($response->json('data.health.reasons'), 'code');
        $this->assertContains('NO_ACTIVE_EGS_UNIT', $codes);
        $this->assertContains('DOCUMENTS_REJECTED', $codes);

        // Live documents are counted separately: none exist.
        $this->actingAs($this->owner())->spa($this->org)->getJson('/app/dashboard/summary?environment=live')
            ->assertOk()
            ->assertJsonPath('data.totals.all', 0);
    }

    #[Test]
    public function the_summary_never_counts_another_organizations_documents(): void
    {
        $this->createInvoice();
        ['user' => $stranger, 'organization' => $other] = $this->registerAccount();

        $this->actingAs($stranger)->spa($other)->getJson('/app/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.totals.all', 0)
            ->assertJsonCount(0, 'data.attention');
    }

    #[Test]
    public function the_business_profile_can_be_read_and_completed(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->spa($this->org)->getJson('/app/organization')
            ->assertOk()
            ->assertJsonPath('data.complete', false)
            ->assertJsonPath('data.vat_number', '310122393500003');

        $this->actingAs($owner)->spa($this->org)->putJson('/app/organization', [
            'legal_name' => 'Maktabat Al Noor Trading',
            'legal_name_ar' => 'مكتبة النور للتجارة',
            'vat_number' => '310122393500003',
            'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road',
            'building_number' => '1234',
            'additional_number' => '5678',
            'district' => 'Al Olaya',
            'city' => 'Riyadh',
            'postal_code' => '12345',
            'country_code' => 'sa',
        ])->assertOk()
            ->assertJsonPath('data.complete', true)
            ->assertJsonPath('data.country_code', 'SA')
            ->assertJsonPath('data.legal_name_ar', 'مكتبة النور للتجارة');

        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.profile_updated', 'resource_id' => $this->org->id]);
    }

    #[Test]
    public function business_profile_formats_follow_the_seller_rules(): void
    {
        $this->actingAs($this->owner())->spa($this->org)->putJson('/app/organization', [
            'legal_name' => 'Test',
            'vat_number' => '123456789012345',
            'building_number' => '12',
            'postal_code' => '1234',
        ])->assertUnprocessable();
    }

    #[Test]
    public function viewers_can_read_but_not_change_the_business_profile(): void
    {
        ['user' => $viewer] = $this->registerAccount();
        $this->addMember($this->org, $viewer, 'viewer');

        $this->actingAs($viewer)->spa($this->org)->getJson('/app/organization')->assertOk();
        $this->actingAs($viewer)->spa($this->org)->putJson('/app/organization', ['legal_name' => 'Changed'])->assertForbidden();
    }

    #[Test]
    public function document_timeline_and_validation_are_available_to_the_dashboard(): void
    {
        $id = $this->createInvoice();

        $this->actingAs($this->owner())->spa($this->org)->getJson("/app/documents/{$id}/timeline")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'created');
        $this->actingAs($this->owner())->spa($this->org)->getJson("/app/documents/{$id}/validation")
            ->assertOk()
            ->assertJsonStructure(['data' => ['statuses' => ['local_validation', 'sdk_validation'], 'layers']]);

        // Not signed yet: no QR or XML.
        $this->actingAs($this->owner())->spa($this->org)->get("/app/documents/{$id}/qr.svg")->assertStatus(409);
    }

    #[Test]
    public function another_organizations_document_is_not_found_from_the_dashboard(): void
    {
        $id = $this->createInvoice();
        ['user' => $stranger, 'organization' => $other] = $this->registerAccount();

        $this->actingAs($stranger)->spa($other)->getJson("/app/documents/{$id}/timeline")->assertNotFound();
        $this->actingAs($stranger)->spa($other)->getJson("/app/documents/{$id}/validation")->assertNotFound();
        $this->actingAs($stranger)->spa($other)->get("/app/documents/{$id}/xml")->assertNotFound();
    }

    #[Test]
    public function the_user_carries_permissions_per_organization(): void
    {
        ['user' => $viewer] = $this->registerAccount();
        $this->addMember($this->org, $viewer, 'viewer');

        $organizations = collect($this->actingAs($viewer)->spa()->getJson('/app/auth/me')->assertOk()->json('data.organizations'));
        $membership = $organizations->firstWhere('id', $this->org->id);

        $this->assertSame(['viewer'], $membership['roles']);
        $this->assertContains('documents.view', $membership['permissions']);
        $this->assertNotContains('egs.onboard', $membership['permissions']);
    }

    #[Test]
    public function error_explanations_follow_the_requested_language(): void
    {
        DB::table('zatca_error_catalog')->insert([
            'id' => (string) Str::uuid7(), 'source' => 'zatca_api', 'code' => 'TEST-CODE', 'verified' => false,
            'title_en' => 'English title', 'title_ar' => 'عنوان عربي', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $catalog = app(ErrorCatalog::class);

        $this->assertSame('English title', $catalog->explain('zatca_api', 'TEST-CODE')['title']);

        // The middleware applies Accept-Language to the request's locale.
        $this->actingAs($this->owner())->spa($this->org)->withHeader('Accept-Language', 'ar-SA,ar;q=0.9')->getJson('/app/organization')->assertOk();
        $this->assertSame('ar', app()->getLocale());
        $this->assertSame('عنوان عربي', $catalog->explain('zatca_api', 'TEST-CODE')['title']);
    }

    private function owner(): User
    {
        return $this->org->users()->firstOrFail();
    }

    private function createInvoice(): string
    {
        return $this->withToken($this->key)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-'.Str::random(6),
                'kind' => 'simplified',
                'issue_date' => now('Asia/Riyadh')->toDateString(),
                'issue_time' => '14:05:00',
                'currency' => 'SAR',
                'lines' => [['name' => 'Item', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ])->assertAccepted()->json('data.id');
    }
}
