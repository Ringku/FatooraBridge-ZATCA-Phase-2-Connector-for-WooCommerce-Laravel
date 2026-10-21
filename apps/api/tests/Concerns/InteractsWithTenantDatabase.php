<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds raw tenant rows as the table owner and switches the current transaction to the
 * restricted runtime role, so tests observe exactly what request handling would see.
 */
trait InteractsWithTenantDatabase
{
    /** Switches to the runtime role for the rest of the test transaction. */
    protected function actAsRuntimeRole(?string $organizationId): void
    {
        DB::statement('SET LOCAL ROLE '.config('database.app_role'));
        DB::select("SELECT set_config('app.org_id', ?, true)", [$organizationId ?? '']);
    }

    protected function createOrganization(string $type = 'merchant'): string
    {
        $id = (string) Str::uuid7();
        DB::table('organizations')->insert([
            'id' => $id,
            'type' => $type,
            'legal_name' => "Org {$id}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    protected function createEgsUnit(string $organizationId): string
    {
        $profileId = DB::table('zatca_api_profiles')->where('code', 'test-sandbox')->value('id');
        if ($profileId === null) {
            $profileId = (string) Str::uuid7();
            DB::table('zatca_api_profiles')->insert([
                'id' => $profileId,
                'code' => 'test-sandbox',
                'environment' => 'sandbox',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $id = (string) Str::uuid7();
        DB::table('egs_units')->insert([
            'id' => $id,
            'organization_id' => $organizationId,
            'zatca_api_profile_id' => $profileId,
            'name' => "EGS {$id}",
            'environment' => 'sandbox',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param  array<string, mixed>  $overrides */
    protected function createDocument(string $organizationId, string $egsUnitId, array $overrides = []): string
    {
        $id = (string) Str::uuid7();
        DB::table('documents')->insert(array_merge([
            'id' => $id,
            'organization_id' => $organizationId,
            'egs_unit_id' => $egsUnitId,
            'document_type' => 'invoice',
            'invoice_kind' => 'simplified',
            'number' => 'INV-'.Str::random(8),
            'zatca_uuid' => (string) Str::uuid(),
            'issue_date' => '2026-10-21',
            'issue_time' => '10:00:00',
            'currency' => 'SAR',
            'total_line_extension' => '100.00',
            'total_excl_vat' => '100.00',
            'total_vat' => '15.00',
            'total_incl_vat' => '115.00',
            'payable_amount' => '115.00',
            'seller_snapshot' => json_encode(['name' => 'Seller']),
            'status' => 'QUEUED',
            'source' => 'api',
            'environment' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return $id;
    }

    protected function createDocumentLine(string $organizationId, string $documentId, int $lineNo = 1): string
    {
        $id = (string) Str::uuid7();
        DB::table('document_lines')->insert([
            'id' => $id,
            'organization_id' => $organizationId,
            'document_id' => $documentId,
            'line_no' => $lineNo,
            'name' => 'Item',
            'quantity' => '1',
            'unit_price' => '100',
            'line_extension' => '100.00',
            'vat_category' => 'S',
            'vat_rate' => '15',
            'vat_amount' => '15.00',
            'line_total_incl_vat' => '115.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    protected function createCustomer(string $organizationId, string $name = 'Customer'): string
    {
        $id = (string) Str::uuid7();
        DB::table('customers')->insert([
            'id' => $id,
            'organization_id' => $organizationId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
