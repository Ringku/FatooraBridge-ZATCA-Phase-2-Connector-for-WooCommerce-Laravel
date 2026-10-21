<?php

namespace App\Modules\ComplianceEngine\Security;

use App\Modules\ComplianceEngine\Xml\UblSerializer;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

/**
 * Invoice hash (XML Std v1.2 BR-KSA-26; Security Features standard §2.3.3, §3):
 * remove ext:UBLExtensions, cac:Signature and the QR document reference, canonicalize,
 * SHA-256, base64. Matches the official SDK 3.0.8 output (see HashServiceTest).
 *
 * The standard names C14N 1.1; PHP exposes C14N 1.0, which is identical for whole UBL
 * documents (the versions differ only for xml:id/xml:base inheritance in subsets).
 */
final class HashService
{
    /** Raw 32-byte SHA-256 of the canonical invoice. */
    public function digest(string $xml): string
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        if (! $dom->loadXML($xml, LIBXML_NONET)) {
            throw new InvalidArgumentException('The invoice is not well-formed XML.');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ext', UblSerializer::NS_EXT);
        $xpath->registerNamespace('cac', UblSerializer::NS_CAC);
        $xpath->registerNamespace('cbc', UblSerializer::NS_CBC);
        $xpath->registerNamespace('inv', UblSerializer::NS_INVOICE);

        // Same selection as the SDK's removeElements.xsl and the ds:Transforms XPaths.
        foreach (['//ext:UBLExtensions', '/inv:Invoice/cac:Signature', "//cac:AdditionalDocumentReference[normalize-space(cbc:ID)='QR']"] as $query) {
            foreach (iterator_to_array($xpath->query($query)) as $node) {
                $node->parentNode->removeChild($node);
            }
        }

        return hash('sha256', (string) $dom->C14N(false, false), true);
    }

    /** Base64 invoice hash, as used for DigestValue, PIH, QR tag 6 and the ZATCA API. */
    public function hash(string $xml): string
    {
        return base64_encode($this->digest($xml));
    }
}
