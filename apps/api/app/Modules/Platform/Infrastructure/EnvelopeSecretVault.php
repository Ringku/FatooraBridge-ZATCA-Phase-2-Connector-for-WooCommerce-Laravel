<?php

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\Tenancy\Contracts\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;

/**
 * Envelope encryption with libsodium (XChaCha20-Poly1305).
 *
 * Each secret gets a random data key; the data key is wrapped with a key derived from the
 * master key for the secret's environment. Both layers bind organization, environment and
 * purpose as associated data, so a ciphertext copied to another tenant, environment or use
 * fails to decrypt. The master key comes from configuration, never from the database.
 */
final class EnvelopeSecretVault implements SecretVault
{
    private const ENVIRONMENT_SUBKEYS = ['sandbox' => 1, 'simulation' => 2, 'production' => 3];

    private const KDF_CONTEXT = 'fbvault1';

    public function __construct(
        private readonly TenantContext $tenant,
        #[SensitiveParameter] private readonly ?string $masterKeyBase64,
        private readonly int $keyVersion = 1,
    ) {}

    public function put(string $environment, string $purpose, #[SensitiveParameter] string $plaintext): string
    {
        $organizationId = $this->tenant->require();
        $reference = (string) Str::uuid7();
        $aad = $this->associatedData($reference, $organizationId, $environment, $purpose);

        $dataKey = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $kek = $this->keyEncryptionKey($environment);

        try {
            DB::table('vault_secrets')->insert([
                'id' => $reference,
                'organization_id' => $organizationId,
                'environment' => $environment,
                'purpose' => $purpose,
                'key_version' => $this->keyVersion,
                'wrapped_key' => $this->seal($dataKey, $kek, $aad),
                'ciphertext' => $this->seal($plaintext, $dataKey, $aad),
                'created_at' => now(),
            ]);
        } finally {
            sodium_memzero($dataKey);
            sodium_memzero($kek);
        }

        return $reference;
    }

    public function get(string $reference, string $environment, string $purpose): string
    {
        $row = DB::table('vault_secrets')->where('id', $reference)->first();
        if ($row === null || $row->ciphertext === null) {
            throw new RuntimeException('Vault secret not found or destroyed.');
        }
        if ($row->environment !== $environment || $row->purpose !== $purpose) {
            throw new RuntimeException('Vault secret requested for a different environment or purpose.');
        }

        $aad = $this->associatedData($reference, $row->organization_id, $environment, $purpose);
        $kek = $this->keyEncryptionKey($environment);
        $dataKey = $this->open($row->wrapped_key, $kek, $aad);
        sodium_memzero($kek);

        try {
            return $this->open($row->ciphertext, $dataKey, $aad);
        } finally {
            sodium_memzero($dataKey);
        }
    }

    public function destroy(string $reference): void
    {
        DB::table('vault_secrets')->where('id', $reference)->update([
            'ciphertext' => null,
            'wrapped_key' => '',
            'destroyed_at' => now(),
        ]);
    }

    private function keyEncryptionKey(string $environment): string
    {
        $subkey = self::ENVIRONMENT_SUBKEYS[$environment] ?? throw new RuntimeException("Unknown vault environment '{$environment}'.");
        $master = base64_decode((string) $this->masterKeyBase64, true);
        if ($master === false || strlen($master) !== SODIUM_CRYPTO_KDF_KEYBYTES) {
            throw new RuntimeException('Vault master key is not configured (FATOORA_VAULT_MASTER_KEY, 32 bytes base64).');
        }

        try {
            return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, $subkey, self::KDF_CONTEXT, $master);
        } finally {
            sodium_memzero($master);
        }
    }

    private function associatedData(string $reference, string $organizationId, string $environment, string $purpose): string
    {
        return implode('|', [$reference, $organizationId, $environment, $purpose, $this->keyVersion]);
    }

    private function seal(#[SensitiveParameter] string $plaintext, #[SensitiveParameter] string $key, string $aad): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key));
    }

    private function open(string $sealed, #[SensitiveParameter] string $key, string $aad): string
    {
        $raw = base64_decode($sealed, true) ?: '';
        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), $aad, $nonce, $key);
        if ($plaintext === false) {
            throw new RuntimeException('Vault secret could not be decrypted.');
        }

        return $plaintext;
    }
}
