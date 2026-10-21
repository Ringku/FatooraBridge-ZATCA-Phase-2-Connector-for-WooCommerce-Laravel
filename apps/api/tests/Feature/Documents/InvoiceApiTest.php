<?php

namespace Tests\Feature\Documents;

use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class InvoiceApiTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Organization $org;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests cover creation and lifecycle mechanics; validation-on-create has its own tests.
        config(['fatoora.validation.on_create' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill(['vat_number' => '310122393500003'])->save();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);
    }

    #[Test]
    public function creating_a_simplified_invoice_computes_totals_and_queues_it(): void
    {
        $response = $this->createInvoice([
            'lines' => [
                ['name' => 'Coffee', 'quantity' => '2', 'unit_price' => '12.50', 'vat_category' => 'S', 'vat_rate' => '15.00'],
                ['name' => 'Book', 'quantity' => '1', 'unit_price' => '40', 'vat_category' => 'Z', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-32'],
            ],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.status', 'QUEUED')
            ->assertJsonPath('data.type', 'invoice')
            ->assertJsonPath('data.kind', 'simplified')
            ->assertJsonPath('data.environment', 'test')
            ->assertJsonPath('data.statuses', ['local_validation' => 'pending', 'sdk_validation' => 'pending', 'zatca' => 'not_submitted'])
            ->assertJsonPath('data.totals.tax_exclusive', '65.00')
            ->assertJsonPath('data.totals.tax', '3.75')
            ->assertJsonPath('data.totals.payable', '68.75')
            ->assertJsonPath('data.seller.vat_number', '310122393500003')
            ->assertJsonCount(2, 'data.tax_breakdown')
            ->assertJsonCount(2, 'data.lines');

        $this->assertTrue(Str::isUuid($response->json('data.uuid')));
        $id = $response->json('data.id');
        $this->assertDatabaseHas('document_events', ['document_id' => $id, 'type' => 'created', 'to_status' => 'QUEUED', 'actor_type' => 'api_key']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.created', 'resource_id' => $id, 'organization_id' => $this->org->id]);
    }

    #[Test]
    public function client_supplied_totals_are_ignored(): void
    {
        $response = $this->createInvoice(['total_vat' => '999', 'totals' => ['tax' => '999']])->assertStatus(202);

        $response->assertJsonPath('data.totals.tax', '15.00');
    }

    #[Test]
    public function malformed_input_is_rejected_at_the_application_layer(): void
    {
        $this->createInvoice([
            'kind' => 'retail',
            'issue_time' => '25:00',
            'currency' => 'USD',
            'lines' => [['name' => 'X', 'quantity' => 1.5, 'unit_price' => '1.1234567', 'vat_category' => 'S', 'vat_rate' => '15']],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonFragment(['field' => 'kind'])
            ->assertJsonFragment(['field' => 'issue_time'])
            ->assertJsonFragment(['field' => 'exchange_rate'])
            ->assertJsonFragment(['field' => 'lines.0.quantity'])
            ->assertJsonFragment(['field' => 'lines.0.unit_price']);
    }

    #[Test]
    public function vat_category_rules_are_enforced(): void
    {
        $this->createInvoice(['lines' => [
            ['name' => 'A', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'X', 'vat_rate' => '15'],
            ['name' => 'B', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'S', 'vat_rate' => '0'],
            ['name' => 'C', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'E', 'vat_rate' => '0'],
            ['name' => 'D', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'Z', 'vat_rate' => '15', 'exemption_reason_code' => 'X1'],
            ['name' => 'E', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'S', 'vat_rate' => '15', 'exemption_reason_text' => 'no'],
        ]])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_INVOICE')
            ->assertJsonFragment(['code' => 'UNKNOWN_VAT_CATEGORY', 'field' => 'lines.0.vat_category'])
            ->assertJsonFragment(['code' => 'VAT_RATE_INVALID', 'field' => 'lines.1.vat_rate'])
            ->assertJsonFragment(['code' => 'EXEMPTION_REASON_REQUIRED', 'field' => 'lines.2.exemption_reason_code'])
            ->assertJsonFragment(['code' => 'VAT_RATE_INVALID', 'field' => 'lines.3.vat_rate'])
            ->assertJsonFragment(['code' => 'EXEMPTION_REASON_NOT_ALLOWED', 'field' => 'lines.4.exemption_reason_code'])
            ->assertJsonFragment(['source' => 'internal']);

        $this->assertSame(0, DB::table('documents')->count());
    }

    #[Test]
    public function exemption_reasons_use_zatca_codes_and_official_texts(): void
    {
        $response = $this->createInvoice(['lines' => [
            ['name' => 'Export', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'Z', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-32', 'exemption_reason_text' => 'my own words'],
            ['name' => 'Fee', 'quantity' => '1', 'unit_price' => '5', 'vat_category' => 'O', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-OOS', 'exemption_reason_text' => 'Municipal fee collected on behalf'],
        ]])->assertStatus(202);

        // Fixed-text codes always carry the official text (BR-KSA-83); OOS keeps the taxpayer's text.
        $response->assertJsonPath('data.lines.0.exemption_reason_text', 'Export of goods')
            ->assertJsonPath('data.lines.1.exemption_reason_text', 'Municipal fee collected on behalf')
            ->assertJsonFragment(['category' => 'Z', 'exemption_reason_code' => 'VATEX-SA-32', 'exemption_reason_text' => 'Export of goods']);

        $this->createInvoice(['lines' => [
            ['name' => 'A', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'E', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-32'],
            ['name' => 'B', 'quantity' => '1', 'unit_price' => '10', 'vat_category' => 'O', 'vat_rate' => '0', 'exemption_reason_code' => 'VATEX-SA-OOS'],
        ]])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'EXEMPTION_REASON_CODE_INVALID', 'field' => 'lines.0.exemption_reason_code'])
            ->assertJsonFragment(['code' => 'EXEMPTION_REASON_TEXT_REQUIRED', 'field' => 'lines.1.exemption_reason_text']);
    }

    #[Test]
    public function prepaid_amounts_are_refused_until_prepayment_references_are_supported(): void
    {
        $this->createInvoice(['prepaid_amount' => '10.00'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'PREPAYMENT_NOT_SUPPORTED']);
    }

    #[Test]
    public function standard_invoices_need_a_buyer(): void
    {
        $this->createInvoice(['kind' => 'standard'])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'BUYER_REQUIRED']);

        $this->createInvoice(['kind' => 'standard', 'customer' => [
            'name' => 'Buyer Co', 'vat_number' => '300000000000003', 'address' => ['city' => 'Riyadh', 'country_code' => 'sa'],
        ]])
            ->assertStatus(202)
            ->assertJsonPath('data.buyer.name', 'Buyer Co')
            ->assertJsonPath('data.buyer.address.country_code', 'SA');
    }

    #[Test]
    public function buyer_vat_number_format_is_checked(): void
    {
        $this->createInvoice(['customer' => ['name' => 'B', 'vat_number' => '12345']])
            ->assertStatus(422)
            ->assertJsonFragment(['field' => 'customer.vat_number']);
    }

    #[Test]
    public function an_existing_customer_is_snapshotted_and_later_edits_do_not_change_the_invoice(): void
    {
        $customerId = $this->createCustomer($this->org, 'Original Name');

        $id = $this->createInvoice(['kind' => 'standard', 'customer_id' => $customerId])
            ->assertStatus(202)
            ->assertJsonPath('data.buyer.name', 'Original Name')
            ->json('data.id');

        DB::table('customers')->where('id', $customerId)->update(['name' => 'Renamed']);

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.buyer.name', 'Original Name');
    }

    #[Test]
    public function another_organizations_customer_cannot_be_used(): void
    {
        ['organization' => $other] = $this->registerAccount();
        $foreignCustomer = $this->createCustomer($other, 'Not yours');

        $this->createInvoice(['kind' => 'standard', 'customer_id' => $foreignCustomer])
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'CUSTOMER_NOT_FOUND']);
    }

    #[Test]
    public function document_numbers_and_external_references_are_unique_per_organization(): void
    {
        $this->createInvoice(['number' => 'INV-1', 'external_ref' => 'woo:1'])->assertStatus(202);

        $this->createInvoice(['number' => 'INV-1'])->assertStatus(409)->assertJsonPath('error.code', 'DUPLICATE_DOCUMENT_NUMBER');
        $this->createInvoice(['number' => 'INV-2', 'external_ref' => 'woo:1'])->assertStatus(409)->assertJsonPath('error.code', 'DUPLICATE_EXTERNAL_REFERENCE');

        ['organization' => $other] = $this->registerAccount();
        $this->createInvoice(['number' => 'INV-1', 'external_ref' => 'woo:1'], $this->issueApiKey($other, ['invoices:write']))->assertStatus(202);
    }

    #[Test]
    public function retrying_with_the_same_idempotency_key_does_not_create_a_second_invoice(): void
    {
        $first = $this->createInvoice(['number' => 'INV-77'], idempotencyKey: 'order-77')->assertStatus(202);
        $second = $this->createInvoice(['number' => 'INV-77'], idempotencyKey: 'order-77')->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('documents')->count());
    }

    #[Test]
    public function live_keys_create_live_documents(): void
    {
        $live = $this->issueApiKey($this->org, ['invoices:write'], 'live');

        $this->createInvoice([], $live)->assertStatus(202)->assertJsonPath('data.environment', 'live');
    }

    #[Test]
    public function read_only_keys_cannot_create_invoices(): void
    {
        $this->createInvoice([], $this->issueApiKey($this->org, ['invoices:read']))
            ->assertStatus(403)->assertJsonPath('error.code', 'INSUFFICIENT_SCOPE');
    }

    #[Test]
    public function listing_filters_and_paginates_with_a_cursor(): void
    {
        foreach (['INV-1', 'INV-2', 'INV-3'] as $number) {
            $this->createInvoice(['number' => $number]);
        }
        $this->createInvoice(['number' => 'B2B-1', 'kind' => 'standard', 'customer' => ['name' => 'B']]);
        ['organization' => $other] = $this->registerAccount();
        $this->createInvoice(['number' => 'OTHER-1'], $this->issueApiKey($other, ['invoices:write']));

        $page1 = $this->withToken($this->key)->getJson('/api/v1/invoices?filter[kind]=simplified&sort=number&limit=2')->assertOk();
        $this->assertSame(['INV-1', 'INV-2'], array_column($page1->json('data'), 'number'));
        $this->assertArrayNotHasKey('lines', $page1->json('data.0'));

        $cursor = $page1->json('meta.next_cursor');
        $page2 = $this->withToken($this->key)->getJson('/api/v1/invoices?filter[kind]=simplified&sort=number&limit=2&cursor='.$cursor)->assertOk();
        $this->assertSame(['INV-3'], array_column($page2->json('data'), 'number'));
        $this->assertNull($page2->json('meta.next_cursor'));

        $this->withToken($this->key)->getJson('/api/v1/invoices?filter[number]=B2B-1')->assertJsonCount(1, 'data');
        $this->withToken($this->key)->getJson('/api/v1/invoices?filter[status]=QUEUED,REPORTED')->assertJsonCount(4, 'data');
        $this->withToken($this->key)->getJson('/api/v1/invoices?filter[status]=BOGUS')->assertStatus(422);
        $this->withToken($this->key)->getJson('/api/v1/invoices?sort=total_vat')->assertStatus(422);
    }

    #[Test]
    public function another_organizations_invoice_is_not_found(): void
    {
        ['organization' => $other] = $this->registerAccount();
        $foreignId = $this->createInvoice([], $this->issueApiKey($other, ['invoices:write']))->json('data.id');

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$foreignId}")->assertStatus(404);
        $this->withToken($this->key)->getJson("/api/v1/invoices/{$foreignId}/timeline")->assertStatus(404);
        $this->withToken($this->key)->getJson('/api/v1/invoices/not-a-uuid')->assertStatus(404);
    }

    #[Test]
    public function the_timeline_lists_technical_events(): void
    {
        $id = $this->createInvoice()->json('data.id');

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/timeline")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'created')
            ->assertJsonPath('data.0.to_status', 'QUEUED')
            ->assertJsonPath('data.0.data.calculation_policy.vat_strategy', 'per_category');
    }

    #[Test]
    public function dashboard_members_with_view_permission_can_list_documents(): void
    {
        $this->createInvoice();
        ['user' => $viewer] = $this->registerAccount();
        $this->addMember($this->org, $viewer, 'viewer');

        $this->actingAs($viewer)->spa($this->org)->getJson('/app/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /** @param  array<string, mixed>  $overrides */
    private function createInvoice(array $overrides = [], ?string $key = null, ?string $idempotencyKey = null): TestResponse
    {
        return $this->withToken($key ?? $this->key)
            ->withHeader('Idempotency-Key', $idempotencyKey ?? (string) Str::uuid())
            ->postJson('/api/v1/invoices', array_merge([
                'number' => 'INV-'.Str::random(6),
                'kind' => 'simplified',
                'issue_date' => '2026-10-21',
                'issue_time' => '14:05:00',
                'currency' => 'SAR',
                'lines' => [['name' => 'Item', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ], $overrides));
    }

    private function createCustomer(Organization $organization, string $name): string
    {
        $id = (string) Str::uuid7();
        app(TenantContext::class)->run($organization->id, fn () => DB::table('customers')->insert([
            'id' => $id, 'organization_id' => $organization->id, 'name' => $name, 'city' => 'Jeddah',
            'created_at' => now(), 'updated_at' => now(),
        ]));

        return $id;
    }
}
