<?php

namespace Tests\Feature\Documents;

use App\Models\User;
use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Documents\Pdf\ChromePdfRenderer;
use App\Modules\Documents\Pdf\InvoicePdf;
use App\Modules\Documents\Pdf\PdfRenderer;
use App\Modules\Documents\Pdf\PdfRenderingFailed;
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
 * Invoice PDF: built from the signed document, bilingual, honest about test copies, and stored
 * once the document reached its final ZATCA status.
 */
class InvoicePdfTest extends TestCase
{
    use InteractsWithAccounts, ProvisionsEgsUnits, RefreshDatabase;

    private Organization $org;

    private string $key;

    /** @var list<string> */
    private array $rendered = [];

    private bool $failRendering = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['fatoora.validation.sdk.run_on_create' => false, 'fatoora.submission.auto' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill([
            'legal_name' => 'Al Noor Trading Est.', 'legal_name_ar' => 'مؤسسة النور التجارية',
            'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
        $this->key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);

        $this->app->instance(PdfRenderer::class, new class($this) implements PdfRenderer
        {
            public function __construct(private readonly InvoicePdfTest $test) {}

            public function render(string $html): string
            {
                return $this->test->recordRender($html);
            }
        });
    }

    public function recordRender(string $html): string
    {
        if ($this->failRendering) {
            throw new PdfRenderingFailed('renderer down');
        }
        $this->rendered[] = $html;

        return '%PDF-1.7 fake';
    }

    #[Test]
    public function the_public_api_serves_a_bilingual_pdf_of_a_signed_invoice(): void
    {
        $this->provisionEgsUnit($this->org);
        $id = $this->createInvoice();

        $response = $this->withToken($this->key)->get("/api/v1/invoices/{$id}/pdf")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('%PDF-1.7 fake', $response->getContent());
        $this->assertMatchesRegularExpression('/filename="399999999900003_20261021T100000_INV-\w+\.pdf"/', (string) $response->headers->get('Content-Disposition'));

        $html = $this->rendered[0];
        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $html);
        $this->assertStringContainsString('فاتورة ضريبية مبسطة', $html);
        $this->assertStringContainsString('Simplified Tax Invoice', $html);
        $this->assertStringContainsString('مؤسسة النور التجارية', $html);
        $this->assertStringContainsString('399999999900003', $html);
        $this->assertStringContainsString('1234 King Fahd Road', $html);
        $this->assertStringContainsString('1448', $html, 'issue date also shown in the Umm al-Qura calendar');
        $this->assertStringContainsString('115.00', $html);
        $this->assertStringContainsString('&#x20C1;', $html, 'SAR amounts use the Saudi Riyal sign');
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('Test environment copy. Not a valid tax invoice.', $html);
        $this->assertStringNotContainsString('http://', preg_replace('#xmlns(:\w+)?="http://[^"]+"#', '', $html), 'the page loads nothing from outside');
    }

    #[Test]
    public function the_pdf_shows_the_qr_code_we_signed(): void
    {
        $this->provisionEgsUnit($this->org);
        $document = $this->document($this->createInvoice());

        $this->withToken($this->key)->get("/api/v1/invoices/{$document->id}/pdf")->assertOk();

        $this->assertStringContainsString(app(QrCodeService::class)->svg($document->qr_tlv_base64, 220), $this->rendered[0]);
    }

    #[Test]
    public function after_clearance_the_pdf_uses_the_qr_code_from_the_cleared_xml(): void
    {
        $this->provisionEgsUnit($this->org);
        $document = $this->document($this->createInvoice());
        $clearedQr = base64_encode('cleared-by-zatca');
        app(TenantContext::class)->run($this->org->id, function () use ($document, $clearedQr) {
            $signed = app(ArtifactStore::class)->get($document, 'signed_xml');
            $cleared = preg_replace('#(<cbc:ID>QR</cbc:ID>\s*<cac:Attachment>\s*<cbc:EmbeddedDocumentBinaryObject[^>]*>)[^<]+#', '${1}'.$clearedQr, $signed);
            app(ArtifactStore::class)->put($document, 'cleared_xml', $cleared, 'application/xml', 'xml');
        });
        DB::table('documents')->where('id', $document->id)->update(['status' => 'CLEARED']);

        $this->withToken($this->key)->get("/api/v1/invoices/{$document->id}/pdf")->assertOk();

        $this->assertStringContainsString(app(QrCodeService::class)->svg($clearedQr, 220), $this->rendered[0]);
    }

    #[Test]
    public function a_pdf_is_stored_once_the_document_is_final_and_rendered_fresh_before(): void
    {
        $this->provisionEgsUnit($this->org);
        $id = $this->createInvoice();

        $this->withToken($this->key)->get("/api/v1/invoices/{$id}/pdf")->assertOk();
        $this->withToken($this->key)->get("/api/v1/invoices/{$id}/pdf")->assertOk();
        $this->assertCount(2, $this->rendered, 'SIGNED is not final: rendered every time');
        $this->assertDatabaseMissing('document_artifacts', ['document_id' => $id, 'kind' => 'pdf']);

        DB::table('documents')->where('id', $id)->update(['status' => 'REPORTED']);
        $this->withToken($this->key)->get("/api/v1/invoices/{$id}/pdf")->assertOk();
        $this->withToken($this->key)->get("/api/v1/invoices/{$id}/pdf")->assertOk();

        $this->assertCount(3, $this->rendered, 'REPORTED is final: rendered once, then served from storage');
        $this->assertDatabaseHas('document_artifacts', ['document_id' => $id, 'kind' => 'pdf', 'content_type' => 'application/pdf']);
    }

    #[Test]
    public function the_pdf_needs_a_signed_document_of_the_same_tenant_and_the_read_scope(): void
    {
        $id = $this->createInvoice(); // no EGS unit: stays QUEUED
        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/pdf")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_NOT_SIGNED');

        $this->provisionEgsUnit($this->org);
        $signed = $this->createInvoice();
        ['organization' => $other] = $this->registerAccount();
        $this->withToken($this->issueApiKey($other, ['invoices:read']))->getJson("/api/v1/invoices/{$signed}/pdf")->assertStatus(404);
        $this->withToken($this->issueApiKey($this->org, ['invoices:write']))->getJson("/api/v1/invoices/{$signed}/pdf")->assertStatus(403);
        $this->assertSame([], $this->rendered);
    }

    #[Test]
    public function the_dashboard_serves_the_pdf_to_members(): void
    {
        $this->provisionEgsUnit($this->org);
        $id = $this->createInvoice();

        $this->actingAs($this->owner())->spa($this->org)->get("/app/documents/{$id}/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    #[Test]
    public function a_renderer_outage_is_reported_as_temporarily_unavailable(): void
    {
        $this->provisionEgsUnit($this->org);
        $id = $this->createInvoice();
        $this->failRendering = true;

        $this->withToken($this->key)->getJson("/api/v1/invoices/{$id}/pdf")
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'PDF_UNAVAILABLE');
    }

    /** Real render with a local Chrome, when one is configured (FATOORA_CHROME_BINARY). */
    #[Test]
    public function chrome_renders_the_invoice_page_into_a_pdf(): void
    {
        $binary = (string) env('FATOORA_CHROME_BINARY');
        if ($binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('No local Chrome configured.');
        }
        $this->provisionEgsUnit($this->org);
        $document = $this->document($this->createInvoice());

        $html = app(TenantContext::class)->run($this->org->id, fn () => app(InvoicePdf::class)->html($document));
        $pdf = (new ChromePdfRenderer($binary, 60))->render($html);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(20_000, strlen($pdf), 'fonts are embedded');
        if ($out = env('FATOORA_PDF_PREVIEW')) {
            file_put_contents($out, $pdf);
        }
    }

    private function owner(): User
    {
        return $this->org->users()->firstOrFail();
    }

    private function createInvoice(): string
    {
        return $this->withToken($this->key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-'.Str::random(6), 'kind' => 'simplified', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
                'currency' => 'SAR', 'payment' => ['means_code' => '10'],
                'lines' => [['name' => 'Coffee beans 1 kg', 'name_ar' => 'بن قهوة 1 كجم', 'quantity' => '2', 'unit_price' => '50.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ])->assertStatus(202)->json('data.id');
    }

    private function document(string $id): Document
    {
        return app(TenantContext::class)->run($this->org->id, fn () => Document::query()->findOrFail($id));
    }
}
