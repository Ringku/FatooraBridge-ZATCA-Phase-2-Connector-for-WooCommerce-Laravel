<?php

namespace App\Modules\ComplianceEngine\Contracts\Qr;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Security\CertificateInfo;
use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Security\SignedInvoice;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use App\Modules\ComplianceEngine\Qr\Tlv;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\CertificateSignature;
use App\Modules\ComplianceEngine\Security\HashService;
use App\Modules\ComplianceEngine\Xml\UblSerializer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/**
 * QR code (Security Features standard v1.2 §4.1), profile "zatca-qr-1.2".
 *
 * Built from the same canonical document as the XML plus the signing result, embedded in the
 * XML as the QR document reference (excluded from the hash), and checked back against the
 * final XML so QR and XML can never disagree.
 *
 * Tag layout follows the standard's table: 1 seller name, 2 seller VAT number, 3 timestamp,
 * 4 total with VAT, 5 VAT total, 6 invoice hash, 7 ECDSA signature, 8 public key,
 * 9 certificate signature (simplified documents only). Encodings of 6-9 and the timestamp
 * format are open in the verification register (Z-QR-01, Z-QR-03): tags 6 and 7 carry the
 * base64 text (as the SDK does for tag 6), 8 and 9 the DER bytes.
 */
final class QrCodeService
{
    public const PROFILE = 'zatca-qr-1.2';

    /** §4.1: "encoded in Base64 format with up to 700 characters". */
    public const MAX_LENGTH = 700;

    /** Limit enforced by the SDK 3.0.8 schematron (BR-CL-KSA-14), older than the standard. */
    public const SDK_3_0_8_MAX_LENGTH = 500;

    public function __construct(
        private readonly HashService $hashes,
        private readonly CertificateService $certificates,
    ) {}

    public function build(CanonicalDocument $document, SignedInvoice $signed): string
    {
        $fields = [
            1 => $document->seller->name,
            2 => (string) $document->seller->vatNumber,
            3 => $this->timestamp($document->issueDate, $document->issueTime),
            4 => (string) $document->totals->taxInclusive->toScale(2),
            5 => (string) $document->totals->tax->toScale(2),
            6 => $signed->invoiceHash,
            7 => $signed->signatureValue,
            8 => $this->publicKeyDer($signed->certificate),
        ];
        if ($document->kind === InvoiceKind::Simplified) {
            $fields[9] = CertificateSignature::split(base64_decode($signed->certificate->base64))['signature'];
        }

        return base64_encode(Tlv::encode($fields));
    }

    /** Inserts the QR document reference just before cac:Signature, without changing anything else. */
    public function embed(string $signedXml, string $qr): string
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        $dom->loadXML($signedXml, LIBXML_NONET);
        $xpath = $this->xpath($dom);
        if ($xpath->query("/inv:Invoice/cac:AdditionalDocumentReference[normalize-space(cbc:ID)='QR']")->length > 0) {
            throw new InvalidArgumentException('The invoice already has a QR code.');
        }
        $signature = $xpath->query('/inv:Invoice/cac:Signature')->item(0)
            ?? throw new InvalidArgumentException('Sign the invoice before adding the QR code.');

        $reference = $this->element($dom, UblSerializer::NS_CAC, 'cac:AdditionalDocumentReference', [
            $this->element($dom, UblSerializer::NS_CBC, 'cbc:ID', [], 'QR'),
            $this->element($dom, UblSerializer::NS_CAC, 'cac:Attachment', [
                $this->element($dom, UblSerializer::NS_CBC, 'cbc:EmbeddedDocumentBinaryObject', [], $qr, ['mimeCode' => 'text/plain']),
            ]),
        ]);
        $signature->parentNode->insertBefore($reference, $signature);

        return InvoiceSigner::withoutRedundantNamespaces($dom);
    }

    /** QR validation layer: structure, size and every tag against the final signed XML. */
    public function validate(string $xml): LayerResult
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        $dom->loadXML($xml, LIBXML_NONET);
        $x = $this->xpath($dom);
        $value = fn (string $query) => trim((string) $x->evaluate("string({$query})"));

        $qr = $value("/inv:Invoice/cac:AdditionalDocumentReference[normalize-space(cbc:ID)='QR']/cac:Attachment/cbc:EmbeddedDocumentBinaryObject");
        if ($qr === '') {
            return LayerResult::fromIssues(ValidationLayer::Qr, [$this->issue('QR_MISSING', null, 'The document has no QR code.', 'XML Std v1.2 BR-KSA-27')], self::PROFILE);
        }
        if (strlen($qr) > self::MAX_LENGTH) {
            return LayerResult::fromIssues(ValidationLayer::Qr, [$this->issue('QR_TOO_LONG', null, 'The QR code is longer than 700 characters.', 'Security Features standard §4.1')], self::PROFILE);
        }

        $raw = base64_decode($qr, true);
        try {
            $tags = $raw === false ? null : Tlv::decode($raw);
        } catch (InvalidArgumentException) {
            $tags = null;
        }
        if ($tags === null) {
            return LayerResult::fromIssues(ValidationLayer::Qr, [$this->issue('QR_MALFORMED', null, 'The QR code is not base64-encoded TLV.', 'Security Features standard §4.1')], self::PROFILE);
        }

        $simplified = str_starts_with($value('/inv:Invoice/cbc:InvoiceTypeCode/@name'), '02');
        $certificate = $this->certificates->parse($value('//ds:X509Certificate'));
        $expected = [
            1 => $value('/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyLegalEntity/cbc:RegistrationName'),
            2 => $value('/inv:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme/cbc:CompanyID'),
            3 => $this->timestamp($value('/inv:Invoice/cbc:IssueDate'), $value('/inv:Invoice/cbc:IssueTime')),
            4 => $value('/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'),
            5 => $value('/inv:Invoice/cac:TaxTotal[cac:TaxSubtotal]/cbc:TaxAmount'),
            6 => $this->hashes->hash($xml),
            7 => $value('//ds:SignatureValue'),
            8 => $this->publicKeyDer($certificate),
        ];
        if ($simplified) {
            $expected[9] = CertificateSignature::split(base64_decode($certificate->base64))['signature'];
        }

        $labels = [1 => 'seller name', 2 => 'seller VAT number', 3 => 'timestamp', 4 => 'total with VAT', 5 => 'VAT total', 6 => 'invoice hash', 7 => 'signature', 8 => 'public key', 9 => 'certificate signature'];
        $issues = [];
        foreach ($expected as $tag => $want) {
            if (! array_key_exists($tag, $tags)) {
                $issues[] = $this->issue('QR_TAG_MISSING', "qr.tag{$tag}", "QR tag {$tag} ({$labels[$tag]}) is missing.", 'Security Features standard §4.1');
            } elseif (! hash_equals($want, $tags[$tag])) {
                $issues[] = $this->issue('QR_TAG_MISMATCH', "qr.tag{$tag}", "QR tag {$tag} ({$labels[$tag]}) does not match the invoice.", 'Security Features standard §4.1');
            }
        }

        if (strlen($qr) > self::SDK_3_0_8_MAX_LENGTH) {
            $issues[] = new ValidationIssue('SDK_QR_LENGTH', 'The QR code is longer than the 500 characters the official ZATCA SDK 3.0.8 allows (BR-CL-KSA-14); the standard allows 700.', ValidationLayer::Qr, ValidationIssue::WARNING, 'qr', 'A shorter seller name shortens the QR code.', 'internal', 'Register Z-SDK-08');
        }

        return LayerResult::fromIssues(ValidationLayer::Qr, $issues, self::PROFILE);
    }

    public function svg(string $qr, int $size = 300): string
    {
        return (new Writer(new ImageRenderer(new RendererStyle($size), new SvgImageBackEnd)))->writeString($qr);
    }

    /** Tag 3, written like the SDK 3.0.8: issue date and time with a "Z" suffix (Z-QR-03). */
    private function timestamp(string $issueDate, string $issueTime): string
    {
        return $issueDate.'T'.rtrim($issueTime, 'Z').'Z';
    }

    /** DER SubjectPublicKeyInfo of the signing certificate (tag 8). */
    private function publicKeyDer(CertificateInfo $certificate): string
    {
        return (string) base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $certificate->publicKeyPem) ?? '');
    }

    /**
     * @param  list<DOMElement>  $children
     * @param  array<string, string>  $attributes
     */
    private function element(DOMDocument $dom, string $namespace, string $name, array $children = [], ?string $text = null, array $attributes = []): DOMElement
    {
        $element = $dom->createElementNS($namespace, $name);
        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }
        if ($text !== null) {
            $element->appendChild($dom->createTextNode($text));
        }
        foreach ($children as $child) {
            $element->appendChild($child);
        }

        return $element;
    }

    private function xpath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('inv', UblSerializer::NS_INVOICE);
        $xpath->registerNamespace('cac', UblSerializer::NS_CAC);
        $xpath->registerNamespace('cbc', UblSerializer::NS_CBC);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        return $xpath;
    }

    private function issue(string $code, ?string $field, string $message, string $reference): ValidationIssue
    {
        return new ValidationIssue($code, $message, ValidationLayer::Qr, field: $field, solution: 'The QR code must be generated from the signed invoice; do not edit it separately.', reference: $reference);
    }
}
