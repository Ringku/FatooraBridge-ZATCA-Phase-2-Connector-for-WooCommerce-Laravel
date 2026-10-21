<?php

namespace App\Modules\ComplianceEngine\Security;

use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use App\Modules\Platform\Contracts\SecretVault;
use RuntimeException;
use SensitiveParameter;

/**
 * Signing keys stored in the SecretVault and used through ext-openssl.
 *
 * Curve: secp256k1, as in the certificates issued by ZATCA's test CA bundled with the
 * official SDK 3.0.8 (the Security Features standard's illustrative profile says "P-256";
 * register item Z-CSR-01).
 */
final class VaultKeyOperator implements KeyOperator
{
    public const PURPOSE = 'egs_signing_key';

    private const CURVE = 'secp256k1';

    public function __construct(private readonly SecretVault $vault) {}

    public function generate(string $environment): array
    {
        $config = array_filter(['config' => $this->opensslConfig()]);
        $key = openssl_pkey_new([...$config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => self::CURVE]);
        if ($key === false || ! openssl_pkey_export($key, $privatePem, null, $config)) {
            throw new RuntimeException('Could not generate an EC key pair: '.openssl_error_string());
        }

        try {
            $reference = $this->vault->put($environment, self::PURPOSE, $privatePem);
        } finally {
            sodium_memzero($privatePem);
        }

        return [$reference, openssl_pkey_get_details($key)['key']];
    }

    public function sign(string $reference, string $environment, string $data): string
    {
        $privatePem = $this->vault->get($reference, $environment, self::PURPOSE);

        try {
            return $this->signWithPem($privatePem, $data);
        } finally {
            sodium_memzero($privatePem);
        }
    }

    private function signWithPem(#[SensitiveParameter] string $privatePem, string $data): string
    {
        $key = openssl_pkey_get_private($privatePem);
        if ($key === false || ! openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Signing failed.');
        }

        return $signature;
    }

    /** Windows PHP builds need an explicit openssl.cnf for key export. */
    private function opensslConfig(): ?string
    {
        $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return getenv('OPENSSL_CONF') ?: (is_file($bundled) ? $bundled : null);
    }
}
