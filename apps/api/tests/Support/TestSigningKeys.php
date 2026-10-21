<?php

namespace Tests\Support;

use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use RuntimeException;

/**
 * Throwaway secp256k1 keys and self-signed certificates for tests, plus an in-memory
 * KeyOperator. Nothing here is a ZATCA-issued credential.
 */
final class TestSigningKeys implements KeyOperator
{
    /** @var array<string, string> reference => private key PEM */
    private array $keys = [];

    /** @return array{0: string, 1: string} [private key PEM, certificate PEM] */
    public static function keyAndCertificate(string $commonName = 'TST-EGS-1'): array
    {
        $config = self::config();
        $key = openssl_pkey_new([...$config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1']);
        $csr = openssl_csr_new(['CN' => $commonName, 'O' => 'Test Org', 'C' => 'SA'], $key, [...$config, 'digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 30, [...$config, 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        if ($certificate === false || ! openssl_pkey_export($key, $privatePem, null, $config) || ! openssl_x509_export($certificate, $certificatePem)) {
            throw new RuntimeException('Test certificate generation failed: '.openssl_error_string());
        }

        return [$privatePem, $certificatePem];
    }

    /**
     * Stand-in for the ZATCA CA: issues a certificate for the key in a CSR, signed by a
     * throwaway test CA. Proves the CSR parses and gives a certificate matching the EGS key.
     */
    public static function certificateForCsr(string $csrPem, int $days = 30): string
    {
        [$caKeyPem, $caCertificatePem] = self::keyAndCertificate('TEST-ZATCA-CA');
        $config = self::config();
        $certificate = openssl_csr_sign($csrPem, $caCertificatePem, $caKeyPem, $days, [...$config, 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        if ($certificate === false || ! openssl_x509_export($certificate, $certificatePem)) {
            throw new RuntimeException('Could not issue a test certificate for the CSR: '.openssl_error_string());
        }

        return $certificatePem;
    }

    public function add(string $reference, string $privatePem): void
    {
        $this->keys[$reference] = $privatePem;
    }

    public function generate(string $environment): array
    {
        [$privatePem] = self::keyAndCertificate();
        $reference = 'test-key-'.count($this->keys);
        $this->keys[$reference] = $privatePem;

        return [$reference, openssl_pkey_get_details(openssl_pkey_get_private($privatePem))['key']];
    }

    public function sign(string $reference, string $environment, string $data): string
    {
        openssl_sign($data, $signature, openssl_pkey_get_private($this->keys[$reference]), OPENSSL_ALGO_SHA256);

        return $signature;
    }

    /** @return array<string, string> */
    private static function config(): array
    {
        $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return is_file($bundled) ? ['config' => $bundled] : [];
    }
}
