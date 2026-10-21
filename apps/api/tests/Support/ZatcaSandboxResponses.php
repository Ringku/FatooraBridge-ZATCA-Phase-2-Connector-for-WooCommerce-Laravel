<?php

namespace Tests\Support;

/**
 * Response bodies modelled on the examples in ZATCA's Sandbox Release 2.1.0 OpenAPI files
 * (docs/zatca-sources/zatca-api-sandbox-2.1.0.md). Tokens and secrets are placeholders.
 */
final class ZatcaSandboxResponses
{
    public const TOKEN = 'VEVTVC1DRVJULUJBU0U2NA=='; // base64("TEST-CERT-BASE64")

    public static function csidIssued(string $requestId = '1234567890123'): array
    {
        return ['requestID' => (int) $requestId, 'dispositionMessage' => 'ISSUED', 'binarySecurityToken' => self::TOKEN, 'secret' => 'test-secret-value'];
    }

    public static function invalidOtp(): array
    {
        return ['errors' => [['code' => 'Invalid-OTP', 'message' => 'The provided OTP is invalid']]];
    }

    public static function reported(): array
    {
        return ['validationResults' => self::results('PASS'), 'reportingStatus' => 'REPORTED'];
    }

    public static function reportedWithWarnings(): array
    {
        return ['validationResults' => self::results('WARNING', warnings: [
            ['type' => 'WARNING', 'code' => 'BR-KSA-98', 'category' => 'KSA', 'message' => '[BR-KSA-98] - The simplified invoice should be submitted within 24 hours of issuing the invoice.', 'status' => 'WARNING'],
        ]), 'reportingStatus' => 'REPORTED'];
    }

    public static function notReported(): array
    {
        return ['validationResults' => self::results('ERROR', errors: [
            ['type' => 'ERROR', 'code' => 'invalid-invoice-hash', 'category' => 'INVOICE_HASHING_ERRORS', 'message' => 'The invoice hash API body does not match the (calculated) Hash of the XML', 'status' => 'ERROR'],
        ]), 'reportingStatus' => 'NOT_REPORTED'];
    }

    public static function alreadyReported(): array
    {
        return ['validationResults' => ['infoMessages' => [], 'warningMessages' => [], 'errorMessages' => [
            ['type' => 'ERROR', 'code' => null, 'category' => null, 'message' => 'Invoice was already Reported successfully earlier.', 'status' => 'ERROR'],
        ], 'status' => 'ERROR'], 'reportingStatus' => 'NOT_REPORTED'];
    }

    public static function cleared(string $clearedXml): array
    {
        return ['validationResults' => self::results('PASS'), 'clearanceStatus' => 'CLEARED', 'clearedInvoice' => base64_encode($clearedXml)];
    }

    public static function clearanceDisabled(): array
    {
        return ['message' => 'Clearance is deactiviated. Please use the /invoices/reporting/single endpoint instead.'];
    }

    public static function notCompliant(): array
    {
        return ['requestID' => 1234567890123, 'tokenType' => null, 'dispositionMessage' => 'NOT_COMPLIANT', 'binarySecurityToken' => self::TOKEN, 'secret' => 'compliance-secret', 'errors' => null];
    }

    public static function serverError(): array
    {
        return ['category' => 'HTTP-Errors', 'code' => '500', 'message' => 'Something went wrong and caused an Internal Server Error.'];
    }

    private static function results(string $status, array $warnings = [], array $errors = []): array
    {
        return [
            'infoMessages' => [['type' => 'INFO', 'code' => 'XSD_ZATCA_VALID', 'category' => 'XSD validation', 'message' => 'Complied with UBL 2.1 standards in line with ZATCA specifications', 'status' => 'PASS']],
            'warningMessages' => $warnings,
            'errorMessages' => $errors,
            'status' => $status,
        ];
    }
}
