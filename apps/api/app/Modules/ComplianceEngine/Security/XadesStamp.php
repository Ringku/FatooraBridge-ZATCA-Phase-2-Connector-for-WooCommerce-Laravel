<?php

namespace App\Modules\ComplianceEngine\Security;

/**
 * Names and the ZATCA-specific digest rules of the XAdES cryptographic stamp.
 *
 * Structure from the Security Features Implementation Standards v1.2 §2.3.3; exact element
 * values and the three digest encodings below were confirmed byte-for-byte against output
 * of the official ZATCA SDK 3.0.8 (tests/Fixtures/zatca-sdk):
 * - invoice digest: base64 of the raw SHA-256 bytes;
 * - certificate digest: base64 of the hex SHA-256 of the certificate's base64 text;
 * - SignedProperties digest: base64 of the hex SHA-256 of its exclusive canonical form with
 *   the empty ds:DigestMethod written as a self-closing tag;
 * - SignatureValue: ECDSA-SHA256 over the raw invoice digest bytes (not over SignedInfo).
 */
final class XadesStamp
{
    public const NS_DS = 'http://www.w3.org/2000/09/xmldsig#';

    public const NS_XADES = 'http://uri.etsi.org/01903/v1.3.2#';

    public const NS_SIG = 'urn:oasis:names:specification:ubl:schema:xsd:CommonSignatureComponents-2';

    public const NS_SAC = 'urn:oasis:names:specification:ubl:schema:xsd:SignatureAggregateComponents-2';

    public const NS_SBC = 'urn:oasis:names:specification:ubl:schema:xsd:SignatureBasicComponents-2';

    public const EXTENSION_URI = 'urn:oasis:names:specification:ubl:dsig:enveloped:xades';

    public const SIGNATURE_INFORMATION_ID = 'urn:oasis:names:specification:ubl:signature:1';

    public const REFERENCED_SIGNATURE_ID = 'urn:oasis:names:specification:ubl:signature:Invoice';

    public const C14N11 = 'http://www.w3.org/2006/12/xml-c14n11';

    public const ECDSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#ecdsa-sha256';

    public const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';

    public const XPATH_TRANSFORM = 'http://www.w3.org/TR/1999/REC-xpath-19991116';

    /** As emitted by the SDK; the standard's text names the ETSI SignedProperties URI. */
    public const SIGNED_PROPERTIES_REFERENCE_TYPE = 'http://www.w3.org/2000/09/xmldsig#SignatureProperties';

    /** @var list<string> */
    public const EXCLUDED_XPATHS = [
        'not(//ancestor-or-self::ext:UBLExtensions)',
        'not(//ancestor-or-self::cac:Signature)',
        "not(//ancestor-or-self::cac:AdditionalDocumentReference[cbc:ID='QR'])",
    ];

    public static function certificateDigest(string $certificateBase64): string
    {
        return base64_encode(hash('sha256', $certificateBase64));
    }

    public static function signedPropertiesDigest(\DOMElement $signedProperties): string
    {
        $canonical = str_replace('></ds:DigestMethod>', '/>', (string) $signedProperties->C14N(true, false));

        return base64_encode(hash('sha256', $canonical));
    }
}
