<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithTenantDatabase;
use Tests\TestCase;

class IntegrityConstraintsTest extends TestCase
{
    use InteractsWithTenantDatabase, RefreshDatabase;

    #[Test]
    public function document_number_is_unique_per_organization_and_type(): void
    {
        $orgA = $this->createOrganization();
        $orgB = $this->createOrganization();
        $this->createDocument($orgA, $this->createEgsUnit($orgA), ['number' => 'INV-1']);
        $this->createDocument($orgB, $this->createEgsUnit($orgB), ['number' => 'INV-1']);

        $this->expectException(QueryException::class);
        $this->createDocument($orgA, $this->createEgsUnit($orgA), ['number' => 'INV-1']);
    }

    #[Test]
    public function external_order_cannot_produce_two_invoices(): void
    {
        $org = $this->createOrganization();
        $egs = $this->createEgsUnit($org);
        $this->createDocument($org, $egs, ['source' => 'woocommerce', 'external_ref' => 'woo:1001']);

        $this->expectException(QueryException::class);
        $this->createDocument($org, $egs, ['source' => 'woocommerce', 'external_ref' => 'woo:1001']);
    }

    #[Test]
    public function a_document_has_at_most_one_submission(): void
    {
        $org = $this->createOrganization();
        $doc = $this->createDocument($org, $this->createEgsUnit($org));
        $submission = fn () => DB::table('submissions')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $org,
            'document_id' => $doc,
            'channel' => 'reporting',
            'status' => 'PENDING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $submission();

        $this->expectException(QueryException::class);
        $submission();
    }

    #[Test]
    public function usage_is_never_counted_twice(): void
    {
        $org = $this->createOrganization();
        $record = fn () => DB::table('usage_records')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $org,
            'metric' => 'invoices_created',
            'dedupe_key' => 'invoice.created:abc',
            'period' => '2026-10-01',
            'occurred_at' => now(),
        ]);
        $record();

        $this->expectException(QueryException::class);
        $record();
    }

    #[Test]
    public function compliance_version_cannot_be_activated_while_unverified(): void
    {
        $this->seed();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('compliance_versions_active_verified_check');
        DB::table('compliance_versions')->update(['status' => 'active', 'effective_from' => '2026-11-01']);
    }

    #[Test]
    public function audit_logs_are_append_only_for_the_runtime_role(): void
    {
        $org = $this->createOrganization();
        $this->actAsRuntimeRole($org);

        $id = (string) Str::uuid7();
        DB::table('audit_logs')->insert([
            'id' => $id,
            'organization_id' => $org,
            'actor_type' => 'system',
            'action' => 'document.created',
            'result' => 'success',
        ]);
        $this->assertSame(1, DB::table('audit_logs')->count());

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('permission denied');
        DB::table('audit_logs')->where('id', $id)->update(['result' => 'failure']);
    }

    #[Test]
    public function runtime_role_cannot_delete_chain_hashes(): void
    {
        $org = $this->createOrganization();
        $egs = $this->createEgsUnit($org);
        $doc = $this->createDocument($org, $egs, ['icv' => 1]);
        DB::table('document_hashes')->insert([
            'document_id' => $doc,
            'organization_id' => $org,
            'egs_unit_id' => $egs,
            'icv' => 1,
            'invoice_hash' => 'hash',
            'previous_invoice_hash' => 'seed',
        ]);

        $this->actAsRuntimeRole($org);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('permission denied');
        DB::table('document_hashes')->where('document_id', $doc)->delete();
    }

    #[Test]
    public function agency_cannot_be_its_own_client(): void
    {
        $agency = $this->createOrganization('agency');

        $this->expectException(QueryException::class);
        DB::table('agency_clients')->insert([
            'id' => (string) Str::uuid7(),
            'agency_org_id' => $agency,
            'merchant_org_id' => $agency,
            'started_at' => now(),
        ]);
    }
}
