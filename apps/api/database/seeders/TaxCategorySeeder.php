<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * VAT categories and ZATCA exemption reason codes from the Electronic Invoice XML
 * Implementation Standard v1.2 (2023-05-19), §8.2 and §11.2.4 (archived in
 * docs/zatca-sources). Arabic reason texts could not be extracted from the PDF and are
 * still to be transcribed (register item Z-XML-03).
 */
class TaxCategorySeeder extends Seeder
{
    private const SOURCE = 'ZATCA XML Implementation Standard v1.2 §11.2.4';

    public function run(): void
    {
        $categories = [
            ['code' => 'S', 'name' => 'Standard rate', 'rate_rule' => 'positive', 'requires_exemption_reason' => false],
            ['code' => 'Z', 'name' => 'Zero rated goods', 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
            ['code' => 'E', 'name' => 'Exempt from tax', 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
            ['code' => 'O', 'name' => 'Services outside scope of tax / Not subject to VAT', 'rate_rule' => 'zero', 'requires_exemption_reason' => true],
        ];

        foreach ($categories as $category) {
            DB::table('tax_categories')->updateOrInsert(
                ['code' => $category['code']],
                [...$category, 'name_ar' => null, 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $reasons = [
            ['VATEX-SA-29', 'E', 'Financial services mentioned in Article 29 of the VAT Regulations'],
            ['VATEX-SA-29-7', 'E', 'Life insurance services mentioned in Article 29 of the VAT Regulations'],
            ['VATEX-SA-30', 'E', 'Real estate transactions mentioned in Article 30 of the VAT Regulations'],
            ['VATEX-SA-32', 'Z', 'Export of goods'],
            ['VATEX-SA-33', 'Z', 'Export of services'],
            ['VATEX-SA-34-1', 'Z', 'The international transport of Goods'],
            ['VATEX-SA-34-2', 'Z', 'international transport of passengers'],
            ['VATEX-SA-34-3', 'Z', 'services directly connected and incidental to a Supply of international passenger transport'],
            ['VATEX-SA-34-4', 'Z', 'Supply of a qualifying means of transport'],
            ['VATEX-SA-34-5', 'Z', 'Any services relating to Goods or passenger transportation, as defined in article twenty five of these Regulations'],
            ['VATEX-SA-35', 'Z', 'Medicines and medical equipment'],
            ['VATEX-SA-36', 'Z', 'Qualifying metals'],
            ['VATEX-SA-EDU', 'Z', 'Private education to citizen'],
            ['VATEX-SA-HEA', 'Z', 'Private healthcare to citizen'],
            ['VATEX-SA-MLTRY', 'Z', 'supply of qualified military goods'],
            ['VATEX-SA-OOS', 'O', 'Reason is free text, to be provided by the taxpayer on case to case basis.', true],
        ];

        foreach ($reasons as $reason) {
            DB::table('tax_exemption_reasons')->updateOrInsert(
                ['code' => $reason[0]],
                [
                    'tax_category_code' => $reason[1],
                    'text_en' => $reason[2],
                    'text_ar' => null,
                    'free_text' => $reason[3] ?? false,
                    'source' => self::SOURCE,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }
}
