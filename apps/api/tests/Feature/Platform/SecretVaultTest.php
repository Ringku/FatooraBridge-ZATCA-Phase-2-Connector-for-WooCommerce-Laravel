<?php

namespace Tests\Feature\Platform;

use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\Platform\Infrastructure\EnvelopeSecretVault;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class SecretVaultTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
        ['organization' => $this->org] = $this->registerAccount();
    }

    #[Test]
    public function secrets_round_trip_and_are_never_stored_in_plaintext(): void
    {
        $reference = $this->inTenant(fn () => app(SecretVault::class)->put('sandbox', 'test', 'top-secret-value'));

        $this->assertSame('top-secret-value', $this->inTenant(fn () => app(SecretVault::class)->get($reference, 'sandbox', 'test')));
        $row = DB::table('vault_secrets')->where('id', $reference)->first();
        $this->assertStringNotContainsString('top-secret-value', $row->ciphertext);
        $this->assertStringNotContainsString('top-secret', base64_decode($row->ciphertext));
    }

    #[Test]
    public function a_secret_cannot_be_used_in_another_environment_or_for_another_purpose(): void
    {
        $reference = $this->inTenant(fn () => app(SecretVault::class)->put('sandbox', 'egs_signing_key', 'key'));

        foreach ([['production', 'egs_signing_key'], ['sandbox', 'csid_secret']] as [$environment, $purpose]) {
            try {
                $this->inTenant(fn () => app(SecretVault::class)->get($reference, $environment, $purpose));
                $this->fail("Read as {$environment}/{$purpose}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function relabelled_ciphertext_does_not_decrypt(): void
    {
        $reference = $this->inTenant(fn () => app(SecretVault::class)->put('sandbox', 'egs_signing_key', 'key'));
        // An attacker with database access relabels the row as production.
        DB::table('vault_secrets')->where('id', $reference)->update(['environment' => 'production']);

        $this->expectExceptionMessage('could not be decrypted');
        $this->inTenant(fn () => app(SecretVault::class)->get($reference, 'production', 'egs_signing_key'));
    }

    #[Test]
    public function another_organization_cannot_read_a_secret(): void
    {
        $reference = $this->inTenant(fn () => app(SecretVault::class)->put('sandbox', 'test', 'mine'));
        ['organization' => $other] = $this->registerAccount();

        $this->expectExceptionMessage('not found');
        app(TenantContext::class)->run($other->id, fn () => app(SecretVault::class)->get($reference, 'sandbox', 'test'));
    }

    #[Test]
    public function destroyed_secrets_are_gone_but_the_record_remains(): void
    {
        $reference = $this->inTenant(fn () => app(SecretVault::class)->put('sandbox', 'test', 'bye'));
        $this->inTenant(fn () => app(SecretVault::class)->destroy($reference));

        $this->assertNotNull(DB::table('vault_secrets')->where('id', $reference)->value('destroyed_at'));
        $this->expectExceptionMessage('destroyed');
        $this->inTenant(fn () => app(SecretVault::class)->get($reference, 'sandbox', 'test'));
    }

    #[Test]
    public function the_vault_refuses_to_work_without_a_master_key(): void
    {
        $vault = new EnvelopeSecretVault(app(TenantContext::class), null);

        $this->expectExceptionMessage('master key is not configured');
        $this->inTenant(fn () => $vault->put('sandbox', 'test', 'x'));
    }

    #[Test]
    public function generated_signing_keys_stay_in_the_vault(): void
    {
        [$reference, $publicPem] = $this->inTenant(fn () => app(KeyOperator::class)->generate('sandbox'));
        $signature = $this->inTenant(fn () => app(KeyOperator::class)->sign($reference, 'sandbox', 'data'));

        $this->assertSame(1, openssl_verify('data', $signature, $publicPem, OPENSSL_ALGO_SHA256));
        $this->assertSame('secp256k1', openssl_pkey_get_details(openssl_pkey_get_public($publicPem))['ec']['curve_name']);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) DB::table('vault_secrets')->where('id', $reference)->value('ciphertext'));
    }

    private function inTenant(\Closure $callback): mixed
    {
        return app(TenantContext::class)->run($this->org->id, $callback);
    }
}
