<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithTenantDatabase;
use Tests\TestCase;

class RowLevelSecurityTest extends TestCase
{
    use InteractsWithTenantDatabase, RefreshDatabase;

    #[Test]
    public function runtime_role_sees_only_the_current_tenants_rows(): void
    {
        $orgA = $this->createOrganization();
        $orgB = $this->createOrganization();
        $this->createCustomer($orgA, 'A customer');
        $this->createCustomer($orgB, 'B customer');
        $docA = $this->createDocument($orgA, $this->createEgsUnit($orgA));
        $this->createDocument($orgB, $this->createEgsUnit($orgB));

        $this->actAsRuntimeRole($orgA);

        $this->assertSame(['A customer'], DB::table('customers')->pluck('name')->all());
        $this->assertSame([$docA], DB::table('documents')->pluck('id')->all());
        $this->assertSame(1, DB::table('egs_units')->count());
    }

    #[Test]
    public function runtime_role_without_tenant_context_sees_nothing(): void
    {
        $org = $this->createOrganization();
        $this->createCustomer($org);
        $this->createDocument($org, $this->createEgsUnit($org));

        $this->actAsRuntimeRole(null);

        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(0, DB::table('documents')->count());
    }

    #[Test]
    public function runtime_role_cannot_write_rows_for_another_tenant(): void
    {
        $orgA = $this->createOrganization();
        $orgB = $this->createOrganization();

        $this->actAsRuntimeRole($orgA);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('row-level security');
        $this->createCustomer($orgB);
    }

    #[Test]
    public function runtime_role_cannot_move_a_row_to_another_tenant(): void
    {
        $orgA = $this->createOrganization();
        $orgB = $this->createOrganization();
        $customer = $this->createCustomer($orgA);

        $this->actAsRuntimeRole($orgA);

        $this->expectException(QueryException::class);
        DB::table('customers')->where('id', $customer)->update(['organization_id' => $orgB]);
    }

    #[Test]
    public function every_tenant_table_has_row_level_security_enabled(): void
    {
        $unprotected = DB::table('information_schema.columns as c')
            ->join('pg_class as t', 't.relname', '=', 'c.table_name')
            ->where('c.table_schema', 'public')
            ->where('c.column_name', 'organization_id')
            ->where('t.relkind', 'r')
            ->where('t.relrowsecurity', false)
            ->pluck('c.table_name')
            ->all();

        // Resolved before a tenant context exists, or (spatie team tables) read across a user's
        // organizations; isolation for these is enforced in the application layer.
        $allowed = [
            'organization_user', 'invitations', 'branding_profiles',
            'roles', 'model_has_roles', 'model_has_permissions',
        ];

        $this->assertEqualsCanonicalizing($allowed, $unprotected);
    }

    #[Test]
    public function api_keys_resolve_without_tenant_context_only_through_the_resolver(): void
    {
        $org = $this->createOrganization();
        $hash = hash('sha256', 'fb_test_example');
        DB::table('api_keys')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $org,
            'name' => 'Woo store',
            'prefix' => 'fb_test_',
            'key_hash' => $hash,
            'last_four' => 'mple',
            'scopes' => json_encode(['invoices:write']),
            'environment' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actAsRuntimeRole(null);

        $this->assertSame(0, DB::table('api_keys')->count());
        $resolved = DB::selectOne('SELECT organization_id FROM fb_resolve_api_key(?)', [$hash]);
        $this->assertSame($org, $resolved->organization_id);
    }
}
