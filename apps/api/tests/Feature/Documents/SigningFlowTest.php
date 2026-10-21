<?php

namespace Tests\Feature\Documents;

use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Security\HashService;
use App\Modules\Documents\Application\Actions\SignDocument;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\Concerns\ProvisionsEgsUnits;
use Tests\TestCase;

/**
 * Create -> validate -> sign, with the EGS chain (ICV / previous invoice hash).
 */
class SigningFlowTest extends TestCase
{
    use InteractsWithAccounts, ProvisionsEgsUnits, RefreshDatabase;

    private Organization $org;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['fatoora.validation.sdk.run_on_create' => false, 'fatoora.submission.auto' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill([
            'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);
    }

    #[Test]
    public function validated_documents_are_signed_into_a_continuous_chain(): void
    {
        $egs = $this->provisionEgsUnit($this->org);

        $first = $this->document($this->createInvoice());
        $second = $this->document($this->createInvoice());

        $this->assertSame('SIGNED', $first->status->value);
        $this->assertSame([1, 2], [$first->icv, $second->icv]);
        $this->assertSame($egs, $first->egs_unit_id);
        $this->assertSame('zatca-ubl-1.2', $first->xml_version);

        $hashes = DB::table('document_hashes')->orderBy('icv')->get();
        $this->assertSame(ChainContext::FIRST_PREVIOUS_INVOICE_HASH, $hashes[0]->previous_invoice_hash);
        $this->assertSame($hashes[0]->invoice_hash, $hashes[1]->previous_invoice_hash, 'each document carries the previous hash');

        $unit = DB::table('egs_units')->where('id', $egs)->first();
        $this->assertSame(2, (int) $unit->last_icv);
        $this->assertSame($hashes[1]->invoice_hash, $unit->last_invoice_hash);
    }

    #[Test]
    public function the_stored_signed_xml_verifies_and_carries_its_chain_position(): void
    {
        $this->provisionEgsUnit($this->org);
        $this->createInvoice();
        $document = $this->document($this->createInvoice());

        $xml = app(TenantContext::class)->run($this->org->id, fn () => app(ArtifactStore::class)->get($document, 'signed_xml'));

        $this->assertSame(LayerStatus::Passed, app(InvoiceSigner::class)->verify($xml)->status);
        $this->assertStringContainsString('<cbc:UUID>2</cbc:UUID>', $xml);
        $stored = DB::table('document_hashes')->where('document_id', $document->id)->first();
        $this->assertStringContainsString($stored->previous_invoice_hash, $xml);
        $this->assertSame($stored->invoice_hash, app(HashService::class)->hash($xml));
        $this->assertSame(hash('sha256', $xml), DB::table('document_artifacts')->where('document_id', $document->id)->value('sha256'));
    }

    #[Test]
    public function signed_documents_carry_a_qr_code_available_through_the_api(): void
    {
        $this->provisionEgsUnit($this->org);
        $id = $this->createInvoice();
        $document = $this->document($id);

        $this->assertNotNull($document->qr_tlv_base64);
        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/qr")
            ->assertOk()
            ->assertJsonPath('data.qr', $document->qr_tlv_base64)
            ->assertJsonPath('data.profile', 'zatca-qr-1.2')
            ->assertJsonPath('data.tags.seller_vat_number', '399999999900003')
            ->assertJsonPath('data.tags.total_with_vat', '115.00')
            ->assertJsonPath('data.tags.vat_total', '15.00')
            ->assertJsonPath('data.tags.invoice_hash', DB::table('document_hashes')->where('document_id', $id)->value('invoice_hash'));

        $svg = $this->withToken($this->key)->get("/api/v1/invoices/{$id}/qr.svg")->assertOk();
        $this->assertStringStartsWith('image/svg+xml', $svg->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $svg->getContent());

        $xml = $this->withToken($this->key)->get("/api/v1/invoices/{$id}/xml")->assertOk();
        $this->assertStringContainsString($document->qr_tlv_base64, $xml->getContent());
        $this->assertStringContainsString('399999999900003_20261021T100000_', (string) $xml->headers->get('Content-Disposition'));
    }

    #[Test]
    public function files_are_not_available_before_signing_or_to_other_tenants(): void
    {
        $id = $this->createInvoice(); // no EGS unit: stays QUEUED

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/qr")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_SIGNED');

        ['organization' => $other] = $this->registerAccount();
        $this->withToken($this->issueApiKey($other, ['invoices:read']))->get("/api/v1/invoices/{$id}/xml")->assertStatus(404);
    }

    #[Test]
    public function a_signed_document_is_frozen(): void
    {
        $this->provisionEgsUnit($this->org);
        $document = $this->document($this->createInvoice());

        $this->expectExceptionMessage('only status fields may change');
        DB::table('documents')->where('id', $document->id)->update(['total_vat' => '0.00']);
    }

    #[Test]
    public function test_documents_never_use_a_production_egs_unit(): void
    {
        $this->provisionEgsUnit($this->org, 'production');

        $document = $this->document($this->createInvoice());

        $this->assertSame('QUEUED', $document->status->value);
        $this->assertNull($document->icv);
        $this->assertDatabaseHas('document_events', ['document_id' => $document->id, 'type' => 'awaiting_egs_unit']);
    }

    #[Test]
    public function live_documents_are_signed_by_the_production_unit(): void
    {
        $this->provisionEgsUnit($this->org, 'sandbox');
        $production = $this->provisionEgsUnit($this->org, 'production');

        $document = $this->document($this->createInvoice($this->issueApiKey($this->org, ['invoices:write'], 'live')));

        $this->assertSame($production, $document->egs_unit_id);
    }

    #[Test]
    public function a_failed_signing_leaves_the_chain_untouched(): void
    {
        $egs = $this->provisionEgsUnit($this->org);
        config(['fatoora.signing.auto' => false]);
        $document = $this->document($this->createInvoice());
        // Break the key reference: the vault refuses a key stored for another purpose.
        $wrongRef = app(TenantContext::class)->run($this->org->id, fn () => DB::table('zatca_credentials')->where('egs_unit_id', $egs)->value('vault_ref'));
        DB::table('egs_units')->where('id', $egs)->update(['signing_key_ref' => $wrongRef]);

        try {
            app(TenantContext::class)->run($this->org->id, fn () => app(SignDocument::class)->handle($document));
            $this->fail('Signing should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('different environment or purpose', $e->getMessage());
        }

        $this->assertSame('QUEUED', $this->document($document->id)->status->value);
        $this->assertSame(0, (int) DB::table('egs_units')->where('id', $egs)->value('last_icv'));
        $this->assertSame(0, DB::table('document_hashes')->count());
    }

    #[Test]
    public function documents_that_failed_validation_are_not_signed(): void
    {
        $this->provisionEgsUnit($this->org);
        $this->org->forceFill(['street' => null])->save();

        $document = $this->document($this->createInvoice());

        $this->assertSame('VALIDATION_FAILED', $document->status->value);
        $this->assertNull($document->icv);
    }

    private function createInvoice(?string $key = null): string
    {
        return $this->withToken($key ?? $this->key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-'.Str::random(6), 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
                'currency' => 'SAR', 'payment' => ['means_code' => '10'],
                'lines' => [['name' => 'Item', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ])->assertStatus(202)->json('data.id');
    }

    private function document(string $id): Document
    {
        return app(TenantContext::class)->run($this->org->id, fn () => Document::query()->findOrFail($id));
    }
}
