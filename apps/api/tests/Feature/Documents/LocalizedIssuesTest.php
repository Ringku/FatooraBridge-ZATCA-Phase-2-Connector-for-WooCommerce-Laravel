<?php

namespace Tests\Feature\Documents;

use App\Models\User;
use App\Modules\ComplianceEngine\Validation\IssueLocalizer;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Modules\ZatcaGateway\Contracts\ErrorCatalog;
use Database\Seeders\TaxCategorySeeder;
use Database\Seeders\ZatcaErrorCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

/**
 * Our own validation texts and ZATCA code explanations in Arabic; tool and ZATCA messages verbatim.
 */
class LocalizedIssuesTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        config(['fatoora.validation.sdk.run_on_create' => false, 'fatoora.submission.auto' => false]);
        $this->seedAccessControl();
        $this->seed(TaxCategorySeeder::class);

        ['organization' => $this->org] = $this->registerAccount();
        $this->org->forceFill([
            'vat_number' => '399999999900003', 'commercial_registration' => '1010010000',
            'street' => 'King Fahd Road', 'building_number' => '1234', 'district' => 'Al Olaya',
            'city' => 'Riyadh', 'postal_code' => '12211', 'country_code' => 'SA', 'country_subentity' => 'Riyadh Region',
        ])->save();
    }

    #[Test]
    public function stored_validation_issues_are_shown_in_the_request_language(): void
    {
        $id = $this->createStandardInvoiceWithoutSupplyDateAndRegion();

        $arabic = $this->actingAs($this->owner())->spa($this->org)->withHeader('Accept-Language', 'ar')
            ->getJson("/app/documents/{$id}/validation")->assertOk();
        $issues = collect($arabic->json('data.layers'))->flatMap(fn ($layer) => $layer['issues'])->keyBy('code');

        $this->assertSame('الفاتورة الضريبية تتطلب تاريخ التوريد.', $issues['SUPPLY_DATE_REQUIRED']['message']);
        $this->assertSame('supply_date', $issues['SUPPLY_DATE_REQUIRED']['field'], 'codes and fields never change');
        $this->assertSame('XML Std v1.2 BR-KSA-15', $issues['SUPPLY_DATE_REQUIRED']['reference']);
        $this->assertSame('عنوان المشتري ينقصه المنطقة.', $issues['BUYER_ADDRESS_INCOMPLETE']['message']);

        $english = $this->actingAs($this->owner())->spa($this->org)->withHeader('Accept-Language', 'en')
            ->getJson("/app/documents/{$id}/validation")->assertOk();
        $issues = collect($english->json('data.layers'))->flatMap(fn ($layer) => $layer['issues'])->keyBy('code');
        $this->assertSame('A standard tax invoice needs the supply date.', $issues['SUPPLY_DATE_REQUIRED']['message']);
    }

    #[Test]
    public function placeholders_carry_the_address_part_qr_tag_and_accepted_codes(): void
    {
        $localizer = app(IssueLocalizer::class);

        $this->assertSame('عنوان البائع ينقصه الحي.', $localizer->localize(['code' => 'SELLER_ADDRESS_INCOMPLETE', 'field' => 'seller.address.district', 'message' => 'x', 'solution' => 'y'], 'ar')['message']);
        $this->assertSame('الحقل 6 (تجزئة الفاتورة) في رمز QR لا يطابق الفاتورة.', $localizer->localize(['code' => 'QR_TAG_MISMATCH', 'field' => 'qr.tag6', 'message' => 'x', 'solution' => null], 'ar')['message']);
        $this->assertSame('استخدم أحد الرموز: 10, 30, 42.', $localizer->localize(['code' => 'PAYMENT_MEANS_CODE_INVALID', 'field' => 'payment.means_code', 'message' => 'x', 'solution' => 'Use one of: 10, 30, 42 (UNTDID 4461).'], 'ar')['solution']);
    }

    #[Test]
    public function messages_from_the_official_tools_are_never_translated(): void
    {
        $sdk = ['code' => 'BR-KSA-15', 'field' => null, 'message' => '[BR-KSA-15] - The tax invoice must contain the supply date', 'solution' => null];

        $this->assertSame($sdk, app(IssueLocalizer::class)->localize($sdk, 'ar'));
    }

    #[Test]
    public function every_issue_code_our_checks_emit_has_an_arabic_text(): void
    {
        $sources = [
            ...File::files(app_path('Modules/ComplianceEngine/Validation/BusinessRules')),
            app_path('Modules/ComplianceEngine/Contracts/Qr/QrCodeService.php'),
            app_path('Modules/ComplianceEngine/Contracts/Security/InvoiceSigner.php'),
        ];
        $codes = [];
        foreach ($sources as $file) {
            preg_match_all("/(?:error|warning|issue)\\(\\s*'([A-Z][A-Z0-9_]+)'/", File::get((string) $file), $m);
            $codes = [...$codes, ...$m[1]];
        }

        $this->assertNotEmpty($codes);
        $missing = array_values(array_filter(array_unique($codes), fn ($code) => ! trans()->hasForLocale("issues.codes.{$code}", 'ar')));
        $this->assertSame([], $missing, 'add these codes to lang/ar/issues.php');
    }

    #[Test]
    public function every_catalogued_zatca_code_has_an_arabic_explanation_labelled_as_ours(): void
    {
        $this->seed(ZatcaErrorCatalogSeeder::class);

        $this->assertSame(0, DB::table('zatca_error_catalog')->whereNull('title_ar')->orWhereNull('cause_ar')->orWhereNull('fix_ar')->count());

        $explanation = app(ErrorCatalog::class)->explain('zatca_api', 'Invalid-OTP', 'ar');
        $this->assertSame('رمز التحقق غير مقبول', $explanation['title']);
        $this->assertFalse($explanation['verified']);
        $this->assertSame(ErrorCatalog::INTERPRETATION_LABEL, $explanation['label']);
    }

    private function owner(): User
    {
        return $this->org->users()->firstOrFail();
    }

    private function createStandardInvoiceWithoutSupplyDateAndRegion(): string
    {
        $key = $this->issueApiKey($this->org, ['invoices:read', 'invoices:write']);

        $id = $this->withToken($key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/invoices', [
                'number' => 'INV-'.Str::random(6), 'kind' => 'standard', 'issue_date' => '2026-10-21', 'issue_time' => '10:00:00',
                'currency' => 'SAR', 'payment' => ['means_code' => '10'],
                'customer' => [
                    'name' => 'Buyer Co', 'vat_number' => '300000000000003',
                    'address' => ['street' => 'Olaya St', 'building_number' => '1111', 'district' => 'Al Malaz', 'city' => 'Riyadh', 'postal_code' => '12345', 'country_code' => 'SA'],
                ],
                'lines' => [['name' => 'Item', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 'S', 'vat_rate' => '15']],
            ])->assertStatus(202)->json('data.id');
        $this->assertSame('VALIDATION_FAILED', DB::table('documents')->where('id', $id)->value('status'));

        return $id;
    }
}
