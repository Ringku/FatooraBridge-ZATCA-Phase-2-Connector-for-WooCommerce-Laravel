<?php

namespace Tests\Unit\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Xml\Mappers\ZatcaUblMapperV1_2;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CanonicalFixtures;
use Tests\TestCase;

/**
 * Golden corpus: any change to the generated XML for these documents fails the build
 * unless the expected files are deliberately regenerated (UPDATE_GOLDEN=1) and reviewed.
 * A change in output for an existing mapper version means historical documents would no
 * longer reproduce, so it normally calls for a new mapper version instead.
 */
class GoldenXmlCorpusTest extends TestCase
{
    /** @return iterable<string, array{string, CanonicalDocument}> */
    public static function corpus(): iterable
    {
        foreach (CanonicalFixtures::all() as $name => $document) {
            yield $name => [$name, $document];
        }
    }

    #[Test]
    #[DataProvider('corpus')]
    public function generated_xml_matches_the_golden_file(string $name, CanonicalDocument $document): void
    {
        $xml = app(XmlEngine::class)->generate($document, new ChainContext(7, ChainContext::FIRST_PREVIOUS_INVOICE_HASH), ZatcaUblMapperV1_2::KEY)->xml;
        $path = base_path('tests/Fixtures/golden/'.ZatcaUblMapperV1_2::KEY."/{$name}.xml");

        if (getenv('UPDATE_GOLDEN') === '1') {
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $xml);
            $this->markTestSkipped("Golden file written: {$name}");
        }

        $this->assertFileExists($path, 'Run with UPDATE_GOLDEN=1 to create the golden file, then review it.');
        $this->assertSame(file_get_contents($path), $xml);
    }
}
