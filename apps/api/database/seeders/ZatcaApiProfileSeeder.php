<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ZATCA API profiles. The developer-portal (sandbox) profile is transcribed from the
 * official Sandbox Release 2.1.0 OpenAPI files (docs/zatca-sources/zatca-api-sandbox-2.1.0.md).
 * Simulation and production base URLs are not in those files: they stay empty and inactive
 * until verified, so nothing can be sent to them by accident.
 */
class ZatcaApiProfileSeeder extends Seeder
{
    public function run(): void
    {
        $endpoints = [
            'compliance_csid' => ['method' => 'POST', 'path' => '/compliance'],
            'compliance_invoice' => ['method' => 'POST', 'path' => '/compliance/invoices'],
            'production_csid' => ['method' => 'POST', 'path' => '/production/csids'],
            'renew_production_csid' => ['method' => 'PATCH', 'path' => '/production/csids'],
            'reporting' => ['method' => 'POST', 'path' => '/invoices/reporting/single'],
            'clearance' => ['method' => 'POST', 'path' => '/invoices/clearance/single'],
        ];
        $headers = ['Accept-Version' => 'V2'];

        $profiles = [
            ['code' => 'zatca-developer-portal', 'environment' => 'sandbox', 'base_url' => 'https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal', 'verification_status' => 'verified', 'status' => 'active'],
            ['code' => 'zatca-simulation', 'environment' => 'simulation', 'base_url' => null, 'verification_status' => 'unverified', 'status' => 'draft'],
            ['code' => 'zatca-core', 'environment' => 'production', 'base_url' => null, 'verification_status' => 'unverified', 'status' => 'draft'],
        ];

        foreach ($profiles as $profile) {
            $existing = DB::table('zatca_api_profiles')->where('code', $profile['code'])->value('id');
            DB::table('zatca_api_profiles')->updateOrInsert(['code' => $profile['code']], [
                ...$profile,
                'id' => $existing ?? (string) Str::uuid7(),
                'endpoints' => json_encode($endpoints),
                'headers' => json_encode($headers),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
