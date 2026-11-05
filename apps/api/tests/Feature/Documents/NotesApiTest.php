<?php

namespace Tests\Feature\Documents;

use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Documents\Pdf\InvoicePdf;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Database\Seeders\TaxCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\Concerns\ProvisionsEgsUnits;
use Tests\TestCase;

/**
 * Credit and debit notes through the public API (/credit-notes, /debit-notes).
 */
class NotesApiTest extends TestCase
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
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write', 'credit_notes:read', 'credit_notes:write', 'debit_notes:read', 'debit_notes:write']);
        $this->provisionEgsUnit($this->org);
    }

    #[Test]
    public function a_credit_note_takes_number_date_kind_and_buyer_from_the_original_invoice(): void
    {
        $invoice = $this->createInvoice(['customer' => ['name' => 'Walk-in buyer']]);

        $response = $this->send('/api/v1/credit-notes', $this->note($invoice, '50.00'))->assertStatus(202)
            ->assertJsonPath('data.type', 'credit_note')
            ->assertJsonPath('data.kind', 'simplified')
            ->assertJsonPath('data.buyer.name', 'Walk-in buyer')
            ->assertJsonPath('data.billing_references.0.invoice_id', $invoice->id)
            ->assertJsonPath('data.billing_references.0.number', $invoice->number)
            ->assertJsonPath('data.billing_references.0.issue_date', '2026-10-21')
            ->assertJsonPath('data.billing_references.0.reason', 'Returned goods')
            ->assertJsonPath('data.totals.tax_inclusive', '57.50');

        $note = $this->document($response->json('data.id'));
        $this->assertSame('SIGNED', $note->status->value, 'validated and signed like an invoice');

        $xml = app(TenantContext::class)->run($this->org->id, fn () => app(ArtifactStore::class)->get($note, 'signed_xml'));
        $this->assertStringContainsString('<cbc:InvoiceTypeCode name="0200000">381</cbc:InvoiceTypeCode>', $xml);
        $this->assertMatchesRegularExpression('#<cac:BillingReference>\s*<cac:InvoiceDocumentReference>\s*<cbc:ID>'.preg_quote($invoice->number).'</cbc:ID>#', $xml);
        $this->assertStringContainsString('Returned goods', $xml);
    }

    #[Test]
    public function credit_notes_cannot_credit_more_than_the_open_amount_of_the_invoice(): void
    {
        $invoice = $this->createInvoice(); // 115.00 incl. VAT

        $this->send('/api/v1/credit-notes', $this->note($invoice, '80.00'))->assertStatus(202); // 92.00

        $this->send('/api/v1/credit-notes', $this->note($invoice, '30.00')) // 34.50 > 23.00 open
            ->assertStatus(422)
            ->assertJsonPath('error.details.0.code', 'CREDIT_EXCEEDS_INVOICE');

        $this->send('/api/v1/credit-notes', $this->note($invoice, '20.00'))->assertStatus(202); // 23.00 = open
    }

    #[Test]
    public function the_original_must_be_an_issued_invoice_of_the_same_organization_and_environment(): void
    {
        $this->send('/api/v1/credit-notes', [...$this->note($this->createInvoice(), '10.00'), 'original_invoice_id' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'ORIGINAL_INVOICE_NOT_FOUND');

        // Created first: creating an invoice sets this organization's token.
        $body = $this->note($this->createInvoice(), '10.00');
        ['organization' => $other] = $this->registerAccount();
        $this->withToken($this->issueApiKey($other, ['credit_notes:write']))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/credit-notes', $body)
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'ORIGINAL_INVOICE_NOT_FOUND');

        $body = $this->note($this->createInvoice(), '10.00');
        $this->withToken($this->issueApiKey($this->org, ['credit_notes:write'], 'live'))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/credit-notes', $body)
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'ORIGINAL_INVOICE_NOT_FOUND');

        $this->send('/api/v1/credit-notes', [...$this->note($this->createInvoice(), '10.00'), 'kind' => 'standard'])
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'ORIGINAL_INVOICE_KIND_MISMATCH');
    }

    #[Test]
    public function unsigned_invoices_cannot_be_corrected_with_a_note(): void
    {
        config(['fatoora.signing.auto' => false]);
        $queued = $this->createInvoice();

        $this->send('/api/v1/credit-notes', $this->note($queued, '10.00'))
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'ORIGINAL_INVOICE_NOT_ISSUED');
    }

    #[Test]
    public function an_invoice_issued_elsewhere_is_referenced_by_number_and_date(): void
    {
        $body = $this->note(null, '10.00');
        unset($body['original_invoice_id']);

        $this->send('/api/v1/credit-notes', [...$body, 'kind' => 'simplified', 'original_invoice' => ['number' => 'OLD-1001', 'issue_date' => '2026-09-01']])
            ->assertStatus(202)
            ->assertJsonPath('data.billing_references.0.invoice_id', null)
            ->assertJsonPath('data.billing_references.0.number', 'OLD-1001');

        $this->send('/api/v1/credit-notes', [...$body, 'original_invoice' => ['number' => 'OLD-1002']])
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED'); // kind needed without an original id
    }

    #[Test]
    public function a_reason_is_required(): void
    {
        $body = $this->note($this->createInvoice(), '10.00');
        unset($body['reason']);

        $this->send('/api/v1/credit-notes', $body)->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    #[Test]
    public function debit_notes_are_issued_the_same_way(): void
    {
        $invoice = $this->createInvoice();

        $id = $this->send('/api/v1/debit-notes', [...$this->note($invoice, '200.00'), 'reason' => 'Price adjustment'])
            ->assertStatus(202)
            ->assertJsonPath('data.type', 'debit_note')
            ->json('data.id');

        $this->assertSame('SIGNED', $this->document($id)->status->value, 'debit notes are not capped by the invoice total');
        $this->withToken($this->key)->getJson("/api/v1/debit-notes/{$id}")->assertOk()->assertJsonPath('data.billing_references.0.reason', 'Price adjustment');
    }

    #[Test]
    public function each_path_serves_only_its_own_document_type_and_scopes(): void
    {
        $invoice = $this->createInvoice();
        $note = $this->send('/api/v1/credit-notes', $this->note($invoice, '10.00'))->json('data.id');

        $this->withToken($this->key)->getJson("/api/v1/credit-notes/{$note}")->assertOk();
        $this->withToken($this->key)->getJson("/api/v1/credit-notes/{$note}/xml")->assertOk();
        $this->withToken($this->key)->getJson("/api/v1/credit-notes/{$invoice->id}")->assertStatus(404);
        $this->withToken($this->key)->getJson("/api/v1/invoices/{$note}")->assertStatus(404);
        $this->withToken($this->key)->getJson("/api/v1/debit-notes/{$note}")->assertStatus(404);
        $this->assertSame([$note], array_column($this->withToken($this->key)->getJson('/api/v1/credit-notes')->json('data'), 'id'));

        $invoicesOnly = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);
        $this->withToken($invoicesOnly)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/credit-notes', $this->note($invoice, '1.00'))->assertStatus(403);
        $this->withToken($invoicesOnly)->getJson("/api/v1/credit-notes/{$note}")->assertStatus(403);
    }

    #[Test]
    public function the_credit_note_pdf_names_the_document_and_the_original_invoice(): void
    {
        $invoice = $this->createInvoice();
        $note = $this->document($this->send('/api/v1/credit-notes', $this->note($invoice, '10.00'))->json('data.id'));

        $html = app(TenantContext::class)->run($this->org->id, fn () => app(InvoicePdf::class)->html($note));

        $this->assertStringContainsString('إشعار دائن', $html);
        $this->assertStringContainsString('Credit Note', $html);
        $this->assertStringContainsString($invoice->number, $html);
        $this->assertStringContainsString('Returned goods', $html);
    }

    /** @param  array<string, mixed>  $overrides */
    private function createInvoice(array $overrides = []): Document
    {
        $id = $this->send('/api/v1/invoices', [
            'number' => 'INV-'.Str::random(6), 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
            'currency' => 'SAR', 'payment' => ['means_code' => '10'],
            'lines' => [['name' => 'Item', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ...$overrides,
        ])->assertStatus(202)->json('data.id');

        return $this->document($id);
    }

    /** @return array<string, mixed> */
    private function note(?Document $invoice, string $netAmount): array
    {
        return [
            'number' => 'CN-'.Str::random(6),
            'original_invoice_id' => $invoice?->id,
            'reason' => 'Returned goods',
            'issue_date' => '2026-10-22', 'issue_time' => '09:00:00', 'currency' => 'SAR',
            'payment' => ['means_code' => '10'],
            'lines' => [['name' => 'Item', 'quantity' => '1', 'unit_price' => $netAmount, 'vat_category' => 'S', 'vat_rate' => '15']],
        ];
    }

    /** @param  array<string, mixed>  $body */
    private function send(string $uri, array $body): TestResponse
    {
        return $this->withToken($this->key)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson($uri, $body);
    }

    private function document(string $id): Document
    {
        return app(TenantContext::class)->run($this->org->id, fn () => Document::query()->findOrFail($id));
    }
}
