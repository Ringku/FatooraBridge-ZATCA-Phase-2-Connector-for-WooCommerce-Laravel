<?php

namespace Tests\Feature\Documents;

use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class ValidationApiTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Organization $org;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);
        // The SDK is exercised in OfficialToolingTest; keep these tests independent of it.
        config(['fatoora.validation.sdk.run_on_create' => false]);

        ['organization' => $this->org] = $this->registerAccount();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write', 'validate']);
    }

    #[Test]
    public function dry_run_reports_missing_seller_profile_without_storing_anything(): void
    {
        $this->post('/api/v1/validate')->assertStatus(401);

        $this->validateDraft()
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.statuses.local_validation', 'failed')
            ->assertJsonPath('data.statuses.sdk_validation', 'skipped')
            ->assertJsonFragment(['code' => 'SELLER_VAT_NUMBER_REQUIRED', 'field' => 'seller.vat_number', 'layer' => 'business', 'source' => 'internal', 'reference' => 'XML Std v1.2 BR-KSA-39'])
            ->assertJsonFragment(['code' => 'SELLER_ADDRESS_INCOMPLETE', 'field' => 'seller.address.street']);

        $this->assertSame(0, DB::table('documents')->count());
    }

    #[Test]
    public function dry_run_passes_for_a_complete_profile(): void
    {
        $this->completeSellerProfile();

        $response = $this->validateDraft()->assertOk()->assertJsonPath('data.valid', true);

        $this->assertSame([], $response->json('data.errors'));
        $layers = array_column($response->json('data.layers'), 'status', 'layer');
        $this->assertSame('passed', $layers['business']);
        $this->assertContains($layers['schema'], ['passed', 'unavailable']);
    }

    #[Test]
    public function input_errors_come_back_as_an_application_layer_result(): void
    {
        $this->validateDraft(['lines' => [['name' => 'X', 'quantity' => '1', 'unit_price' => '1', 'vat_category' => 'Q', 'vat_rate' => '15']]])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.layers.0.layer', 'application')
            ->assertJsonFragment(['code' => 'UNKNOWN_VAT_CATEGORY']);
    }

    #[Test]
    public function the_validate_scope_is_required(): void
    {
        $this->withToken($this->issueApiKey($this->org, ['invoices:write']))
            ->postJson('/api/v1/validate', $this->body())
            ->assertStatus(403);
    }

    #[Test]
    public function new_documents_are_validated_and_failures_are_stored(): void
    {
        $id = $this->createInvoice()->json('data.id');

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}")
            ->assertJsonPath('data.status', 'VALIDATION_FAILED')
            ->assertJsonPath('data.statuses.local_validation', 'failed');

        $validation = $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/validation")->assertOk();
        $layers = collect($validation->json('data.layers'))->keyBy('layer');
        $this->assertSame('failed', $layers['business']['status']);
        $this->assertContains('SELLER_VAT_NUMBER_REQUIRED', array_column($layers['business']['issues'], 'code'));
        $this->assertSame('skipped', $layers['zatca_sdk']['status']);

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/timeline")
            ->assertJsonPath('data.1.type', 'validated')
            ->assertJsonPath('data.2.to_status', 'VALIDATION_FAILED');
    }

    #[Test]
    public function documents_of_a_complete_profile_stay_queued_after_validation(): void
    {
        $this->completeSellerProfile();
        $id = $this->createInvoice()->json('data.id');

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}")
            ->assertJsonPath('data.status', 'QUEUED')
            ->assertJsonPath('data.statuses.local_validation', 'passed')
            ->assertJsonPath('data.statuses.sdk_validation', 'pending');
    }

    #[Test]
    public function validation_results_of_another_organization_are_not_visible(): void
    {
        $id = $this->createInvoice()->json('data.id');
        ['organization' => $other] = $this->registerAccount();

        $this->withToken($this->issueApiKey($other, ['invoices:read']))->getJson("/api/v1/invoices/{$id}/validation")->assertStatus(404);
    }

    private function completeSellerProfile(): void
    {
        $this->org->forceFill([
            'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
    }

    /** @param  array<string, mixed>  $overrides */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'number' => 'INV-'.Str::random(6), 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
            'currency' => 'SAR', 'payment' => ['means_code' => '10'],
            'lines' => [['name' => 'Item', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    private function validateDraft(array $overrides = []): TestResponse
    {
        return $this->withToken($this->key)->postJson('/api/v1/validate', $this->body($overrides));
    }

    private function createInvoice(): TestResponse
    {
        return $this->withToken($this->key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', $this->body())->assertStatus(202);
    }
}
