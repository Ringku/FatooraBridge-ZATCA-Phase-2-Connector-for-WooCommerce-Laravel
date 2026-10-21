<?php

namespace App\Modules\ComplianceEngine\Contracts\Xml;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Xml\Mappers\ZatcaUblMapperV1_2;
use App\Modules\ComplianceEngine\Xml\UblSerializer;
use InvalidArgumentException;

/**
 * Entry point of the UBL/XML engine: canonical document + chain position -> unsigned XML.
 *
 * The mapper is chosen by key (stored per document via its compliance version), so a
 * document is always regenerated with the mapper that first produced it.
 */
final class XmlEngine
{
    public function __construct(private readonly UblSerializer $serializer) {}

    public function generate(CanonicalDocument $document, ChainContext $chain, ?string $mapperKey = null): GeneratedXml
    {
        $mapper = $this->mapper($mapperKey ?? (string) config('fatoora.xml.default_mapper'));

        return new GeneratedXml(
            xml: $this->serializer->serialize($mapper->map($document, $chain)),
            mapperKey: $mapper->key(),
            fileName: self::fileName($document),
        );
    }

    /** @return list<string> */
    public static function mapperKeys(): array
    {
        return [ZatcaUblMapperV1_2::KEY];
    }

    /**
     * §14 file naming: SellerVAT_YYYYMMDDTHHMMSS_Number.xml, with non-alphanumeric
     * characters of the invoice number replaced by dashes.
     */
    public static function fileName(CanonicalDocument $document): string
    {
        return sprintf(
            '%s_%sT%s_%s.xml',
            $document->seller->vatNumber ?? 'UNKNOWN',
            str_replace('-', '', $document->issueDate),
            str_replace(':', '', substr($document->issueTime, 0, 8)),
            preg_replace('/[^A-Za-z0-9]/', '-', $document->number),
        );
    }

    private function mapper(string $key): UblMapper
    {
        return match ($key) {
            ZatcaUblMapperV1_2::KEY => new ZatcaUblMapperV1_2((string) config('fatoora.xml.default_unit_code')),
            default => throw new InvalidArgumentException("Unknown XML mapper '{$key}'."),
        };
    }
}
