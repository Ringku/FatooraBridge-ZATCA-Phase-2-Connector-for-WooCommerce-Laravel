<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Validation\Sdk\SdkOutputParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Output samples are trimmed copies of real ZATCA SDK 3.0.8 runs on the golden corpus.
 */
class SdkOutputParserTest extends TestCase
{
    private const DEFERRED = ['BR-KSA-27', 'BR-KSA-60'];

    private const PASSED = <<<'LOG'
        2026-10-21 18:20:47,959 [INFO] ValidationProcessorImpl - [XSD] validation result : PASSED
        2026-10-21 18:20:48,918 [INFO] ValidationProcessorImpl - [EN] validation result : PASSED
        2026-10-21 18:20:49,181 [INFO] ValidationProcessorImpl - [KSA] validation result : PASSED
        2026-10-21 18:20:49,181 [INFO] InvoiceValidationService -  *** GLOBAL VALIDATION RESULT = PASSED
        LOG;

    private const UNSIGNED_SIMPLIFIED = <<<'LOG'
        2026-10-21 18:20:49,181 [INFO] ValidationProcessorImpl - [KSA] validation result : FAILED
        2026-10-21 18:20:49,181 [ERROR] ValidationProcessorImpl - ksa validation errors :
        2026-10-21 18:20:49,181 [ERROR] ValidationProcessorImpl - CODE : BR-KSA-60, MESSAGE : [BR-KSA-60]-Cryptographic stamp (KSA-15) must exist in simplified tax invoices.
        2026-10-21 18:20:49,181 [ERROR] ValidationProcessorImpl - CODE : BR-KSA-50, MESSAGE : [BR-KSA-50]-The line VAT amount (KSA-11) must be Invoice line net amount (BT-131) x (Line VAT rate (BT-152)/100).
        2026-10-21 18:20:49,181 [ERROR] ValidationProcessorImpl - CODE : BR-KSA-27, MESSAGE : [BR-KSA-27]-The document must contain aa QR code (KSA-14).
        2026-10-21 18:20:49,181 [WARN] ValidationProcessorImpl - ksa validation warnings :
        2026-10-21 18:20:49,181 [WARN] ValidationProcessorImpl - CODE : BR-KSA-08, MESSAGE : [BR-KSA-08]-Seller identification is recommended.
        2026-10-21 18:20:49,181 [INFO] InvoiceValidationService -  *** GLOBAL VALIDATION RESULT = FAILED
        LOG;

    #[Test]
    public function a_passing_run_has_no_issues(): void
    {
        $result = (new SdkOutputParser)->parse(self::PASSED, '3.0.8', false, self::DEFERRED, 1200);

        $this->assertSame(LayerStatus::Passed, $result->status);
        $this->assertSame('3.0.8', $result->validatorVersion);
        $this->assertSame([], $result->issues);
    }

    #[Test]
    public function signing_rules_are_deferred_for_unsigned_documents_and_other_errors_kept(): void
    {
        $result = (new SdkOutputParser)->parse(self::UNSIGNED_SIMPLIFIED, '3.0.8', false, self::DEFERRED, 900);

        $this->assertSame(LayerStatus::Failed, $result->status);
        $this->assertSame(['BR-KSA-50', 'BR-KSA-08'], array_map(fn ($i) => $i->code, $result->issues));
        $this->assertSame(['error', 'warning'], array_map(fn ($i) => $i->severity, $result->issues));
        $this->assertSame('The line VAT amount (KSA-11) must be Invoice line net amount (BT-131) x (Line VAT rate (BT-152)/100).', $result->issues[0]->message);
        $this->assertSame('zatca_sdk', $result->issues[0]->source);
        $this->assertStringContainsString('BR-KSA-60, BR-KSA-27', (string) $result->note);
    }

    #[Test]
    public function signed_documents_keep_every_rule(): void
    {
        $result = (new SdkOutputParser)->parse(self::UNSIGNED_SIMPLIFIED, '3.0.8', true, self::DEFERRED, 900);

        $this->assertSame(['BR-KSA-60', 'BR-KSA-50', 'BR-KSA-27', 'BR-KSA-08'], array_map(fn ($i) => $i->code, $result->issues));
    }

    #[Test]
    public function internal_sdk_failures_are_errors_with_an_explanation(): void
    {
        $log = "[ERROR] ValidationProcessorImpl - en validation errors : \n[ERROR] ValidationProcessorImpl - CODE : SaxonApiException, MESSAGE : A sequence of more than one item is not allowed\n *** GLOBAL VALIDATION RESULT = FAILED";
        $result = (new SdkOutputParser)->parse($log, '3.0.8', false, self::DEFERRED, 10);

        $this->assertSame(LayerStatus::Failed, $result->status);
        $this->assertStringContainsString('Z-SDK-01', (string) $result->issues[0]->solution);
    }

    #[Test]
    public function output_without_a_verdict_is_unavailable_not_passed(): void
    {
        $result = (new SdkOutputParser)->parse('Error: Unable to access jarfile', '3.0.8', false, self::DEFERRED, 5);

        $this->assertSame(LayerStatus::Unavailable, $result->status);
        $this->assertStringContainsString('Unable to access jarfile', (string) $result->note);
    }
}
