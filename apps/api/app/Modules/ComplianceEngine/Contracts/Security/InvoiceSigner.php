<?php

namespace App\Modules\ComplianceEngine\Contracts\Security;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\HashService;
use App\Modules\ComplianceEngine\Security\XadesStamp;
use App\Modules\ComplianceEngine\Xml\UblSerializer;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/**
 * Applies and verifies the XAdES cryptographic stamp (Security Features standard v1.2).
 *
 * The stamp is built with DOM and inserted without adding whitespace, so removing it again
 * (as the hash transform does) gives back the unsigned document byte for byte. Signing and
 * verification share the digest rules in XadesStamp.
 */
final class InvoiceSigner
{
    public function __construct(
        private readonly HashService $hashes,
        private readonly CertificateService $certificates,
        private readonly KeyOperator $keys,
    ) {}

    public function sign(string $unsignedXml, SigningCredential $credential, CarbonInterface $signingTime): SignedInvoice
    {
        $dom = $this->load($unsignedXml);
        $xpath = $this->xpath($dom);
        if ($xpath->query('/inv:Invoice/ext:UBLExtensions | /inv:Invoice/cac:Signature')->length > 0) {
            throw new InvalidArgumentException('The invoice is already signed.');
        }

        $certificate = $this->certificates->parse($credential->certificate);
        $digest = $this->hashes->digest($unsignedXml);
        $signatureValue = base64_encode($this->keys->sign($credential->keyReference, $credential->environment, $digest));

        $root = $dom->documentElement;
        $extensions = $this->stamp($dom, base64_encode($digest), $signatureValue, $certificate, $signingTime);
        $this->indent($dom, $extensions, 0, 4);
        $root->insertBefore($extensions, $root->firstChild);

        $supplier = $xpath->query('/inv:Invoice/cac:AccountingSupplierParty')->item(0)
            ?? throw new InvalidArgumentException('The invoice has no AccountingSupplierParty.');
        $reference = $this->signatureReference($dom);
        $this->indent($dom, $reference, 0, 6);
        $root->insertBefore($reference, $supplier);

        // SignedProperties are digested in place, after insertion, exactly as a verifier sees them.
        $signedProperties = $this->xpath($dom)->query('//xades:SignedProperties')->item(0);
        $this->xpath($dom)->query("//ds:Reference[@URI='#xadesSignedProperties']/ds:DigestValue")->item(0)
            ->textContent = XadesStamp::signedPropertiesDigest($signedProperties);

        return new SignedInvoice(self::withoutRedundantNamespaces($dom), base64_encode($digest), $signatureValue, $certificate);
    }

    /**
     * Serializes without the namespace declarations DOM repeats on inserted elements. Only
     * redundant declarations go, so canonical forms (and therefore hashes) are unchanged.
     */
    public static function withoutRedundantNamespaces(DOMDocument $dom): string
    {
        $clean = new DOMDocument;
        $clean->preserveWhiteSpace = true;
        $clean->loadXML((string) $dom->saveXML(), LIBXML_NONET | LIBXML_NSCLEAN);

        return (string) $clean->saveXML();
    }

    /** Security validation layer: hash, signed properties, certificate binding, signature. */
    public function verify(string $signedXml): LayerResult
    {
        $dom = $this->load($signedXml);
        $xpath = $this->xpath($dom);
        $value = fn (string $query) => trim((string) $xpath->evaluate("string({$query})"));

        if ($xpath->query('//ds:Signature')->length === 0) {
            return LayerResult::fromIssues(ValidationLayer::Security, [$this->issue('SIGNATURE_MISSING', 'The document carries no cryptographic stamp.')], 'xades');
        }

        $issues = [];
        $digest = $this->hashes->digest($signedXml);
        if ($value("//ds:Reference[@URI='']/ds:DigestValue") !== base64_encode($digest)) {
            $issues[] = $this->issue('INVOICE_HASH_MISMATCH', 'The invoice content does not match the signed hash; it was changed after signing.');
        }

        $signedProperties = $xpath->query('//xades:SignedProperties')->item(0);
        if (! $signedProperties instanceof DOMElement || $value("//ds:Reference[@URI='#xadesSignedProperties']/ds:DigestValue") !== XadesStamp::signedPropertiesDigest($signedProperties)) {
            $issues[] = $this->issue('SIGNED_PROPERTIES_MISMATCH', 'The signed properties do not match their digest.');
        }

        try {
            $certificate = $this->certificates->parse($value('//ds:X509Certificate'));
        } catch (InvalidArgumentException) {
            return LayerResult::fromIssues(ValidationLayer::Security, [...$issues, $this->issue('CERTIFICATE_INVALID', 'The signing certificate cannot be read.')], 'xades');
        }

        if ($value('//xades:CertDigest/ds:DigestValue') !== XadesStamp::certificateDigest($certificate->base64)
            || $value('//xades:IssuerSerial/ds:X509SerialNumber') !== $certificate->serialNumber
            || $value('//xades:IssuerSerial/ds:X509IssuerName') !== $certificate->issuerName) {
            $issues[] = $this->issue('SIGNING_CERTIFICATE_MISMATCH', 'The signing certificate reference does not match the embedded certificate.');
        }

        $signature = base64_decode($value('//ds:SignatureValue'), true);
        if ($signature === false || openssl_verify($digest, $signature, $certificate->publicKeyPem, OPENSSL_ALGO_SHA256) !== 1) {
            $issues[] = $this->issue('SIGNATURE_INVALID', 'The signature value does not verify with the embedded certificate.');
        }

        return LayerResult::fromIssues(ValidationLayer::Security, $issues, 'xades');
    }

    private function stamp(DOMDocument $dom, string $invoiceDigest, string $signatureValue, CertificateInfo $certificate, CarbonInterface $signingTime): DOMElement
    {
        $ext = fn (string $name, array $children = [], ?string $text = null) => $this->element($dom, UblSerializer::NS_EXT, "ext:{$name}", $children, $text);
        $ds = fn (string $name, array $children = [], ?string $text = null, array $attributes = []) => $this->element($dom, XadesStamp::NS_DS, "ds:{$name}", $children, $text, $attributes);
        $xades = fn (string $name, array $children = [], ?string $text = null, array $attributes = []) => $this->element($dom, XadesStamp::NS_XADES, "xades:{$name}", $children, $text, $attributes);

        $transforms = array_map(
            fn (string $xpath) => $ds('Transform', [$ds('XPath', text: $xpath)], attributes: ['Algorithm' => XadesStamp::XPATH_TRANSFORM]),
            XadesStamp::EXCLUDED_XPATHS,
        );
        $transforms[] = $ds('Transform', attributes: ['Algorithm' => XadesStamp::C14N11]);

        $signature = $ds('Signature', [
            $ds('SignedInfo', [
                $ds('CanonicalizationMethod', attributes: ['Algorithm' => XadesStamp::C14N11]),
                $ds('SignatureMethod', attributes: ['Algorithm' => XadesStamp::ECDSA_SHA256]),
                $ds('Reference', [
                    $ds('Transforms', $transforms),
                    $ds('DigestMethod', attributes: ['Algorithm' => XadesStamp::SHA256]),
                    $ds('DigestValue', text: $invoiceDigest),
                ], attributes: ['Id' => 'invoiceSignedData', 'URI' => '']),
                $ds('Reference', [
                    $ds('DigestMethod', attributes: ['Algorithm' => XadesStamp::SHA256]),
                    $ds('DigestValue', text: ''), // filled after insertion
                ], attributes: ['Type' => XadesStamp::SIGNED_PROPERTIES_REFERENCE_TYPE, 'URI' => '#xadesSignedProperties']),
            ]),
            $ds('SignatureValue', text: $signatureValue),
            $ds('KeyInfo', [$ds('X509Data', [$ds('X509Certificate', text: $certificate->base64)])]),
            $ds('Object', [
                $xades('QualifyingProperties', [
                    $xades('SignedProperties', [
                        $xades('SignedSignatureProperties', [
                            $xades('SigningTime', text: $signingTime->clone()->utc()->format('Y-m-d\TH:i:s\Z')),
                            $xades('SigningCertificate', [
                                $xades('Cert', [
                                    $xades('CertDigest', [
                                        $ds('DigestMethod', attributes: ['Algorithm' => XadesStamp::SHA256]),
                                        $ds('DigestValue', text: XadesStamp::certificateDigest($certificate->base64)),
                                    ]),
                                    $xades('IssuerSerial', [
                                        $ds('X509IssuerName', text: $certificate->issuerName),
                                        $ds('X509SerialNumber', text: $certificate->serialNumber),
                                    ]),
                                ]),
                            ]),
                        ]),
                    ], attributes: ['Id' => 'xadesSignedProperties']),
                ], attributes: ['Target' => 'signature']),
            ]),
        ], attributes: ['Id' => 'signature']);

        $documentSignatures = $this->element($dom, XadesStamp::NS_SIG, 'sig:UBLDocumentSignatures', attributes: [], children: [
            $this->element($dom, XadesStamp::NS_SAC, 'sac:SignatureInformation', [
                $this->element($dom, UblSerializer::NS_CBC, 'cbc:ID', text: XadesStamp::SIGNATURE_INFORMATION_ID),
                $this->element($dom, XadesStamp::NS_SBC, 'sbc:ReferencedSignatureID', text: XadesStamp::REFERENCED_SIGNATURE_ID),
                $signature,
            ]),
        ]);
        // Declare the signature namespaces once on the container, as the SDK does.
        $documentSignatures->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sac', XadesStamp::NS_SAC);
        $documentSignatures->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sbc', XadesStamp::NS_SBC);

        return $ext('UBLExtensions', [
            $ext('UBLExtension', [
                $ext('ExtensionURI', text: XadesStamp::EXTENSION_URI),
                $ext('ExtensionContent', [$documentSignatures]),
            ]),
        ]);
    }

    /** cac:Signature: links the document to the stamp (BR-KSA-28/29/30). */
    private function signatureReference(DOMDocument $dom): DOMElement
    {
        return $this->element($dom, UblSerializer::NS_CAC, 'cac:Signature', [
            $this->element($dom, UblSerializer::NS_CBC, 'cbc:ID', text: XadesStamp::REFERENCED_SIGNATURE_ID),
            $this->element($dom, UblSerializer::NS_CBC, 'cbc:SignatureMethod', text: XadesStamp::EXTENSION_URI),
        ]);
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

    /**
     * Pretty-prints a detached element tree with whitespace text nodes (children indented by
     * $step per level, the closing tag at the element's own level), matching the SDK's layout.
     * Elements with text content are left untouched.
     */
    private function indent(DOMDocument $dom, DOMElement $element, int $level, int $step): void
    {
        $children = array_filter(iterator_to_array($element->childNodes), fn ($node) => $node instanceof DOMElement);
        if ($children === []) {
            return;
        }

        foreach ($children as $child) {
            $element->insertBefore($dom->createTextNode("\n".str_repeat(' ', ($level + 1) * $step)), $child);
            $this->indent($dom, $child, $level + 1, $step);
        }
        $element->appendChild($dom->createTextNode("\n".str_repeat(' ', $level * $step)));
    }

    private function load(string $xml): DOMDocument
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        if (! $dom->loadXML($xml, LIBXML_NONET)) {
            throw new InvalidArgumentException('The invoice is not well-formed XML.');
        }

        return $dom;
    }

    private function xpath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('inv', UblSerializer::NS_INVOICE);
        $xpath->registerNamespace('ext', UblSerializer::NS_EXT);
        $xpath->registerNamespace('cac', UblSerializer::NS_CAC);
        $xpath->registerNamespace('cbc', UblSerializer::NS_CBC);
        $xpath->registerNamespace('ds', XadesStamp::NS_DS);
        $xpath->registerNamespace('xades', XadesStamp::NS_XADES);

        return $xpath;
    }

    private function issue(string $code, string $message): ValidationIssue
    {
        return new ValidationIssue($code, $message, ValidationLayer::Security, solution: 'Do not modify signed documents; issue a credit or debit note instead.', reference: 'Security Features standard v1.2 §2.3.3');
    }
}
