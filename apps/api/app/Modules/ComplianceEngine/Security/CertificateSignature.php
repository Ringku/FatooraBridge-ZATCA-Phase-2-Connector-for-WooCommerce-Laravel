<?php

namespace App\Modules\ComplianceEngine\Security;

use InvalidArgumentException;

/**
 * Extracts the issuer's signature from a DER certificate (QR tag 9). Reads only the outer
 * ASN.1 structure: Certificate ::= SEQUENCE { tbsCertificate, signatureAlgorithm,
 * signatureValue BIT STRING }. No cryptography is performed here.
 */
final class CertificateSignature
{
    /** @return array{tbs: string, signature: string} DER of tbsCertificate and the signature bytes */
    public static function split(string $der): array
    {
        [$tag, $content] = self::read($der, 0);
        if ($tag !== 0x30) {
            throw new InvalidArgumentException('Not a DER certificate.');
        }

        $offset = 0;
        [, , $tbsEnd, $tbsStart] = self::readAt($content, $offset);
        $tbs = substr($content, $tbsStart, $tbsEnd - $tbsStart);
        $offset = $tbsEnd;
        [, , $algorithmEnd] = self::readAt($content, $offset);
        $offset = $algorithmEnd;
        [$bitStringTag, $bitString] = self::readAt($content, $offset);
        if ($bitStringTag !== 0x03 || $bitString === '' || $bitString[0] !== "\x00") {
            throw new InvalidArgumentException('Unexpected certificate signature encoding.');
        }

        return ['tbs' => $tbs, 'signature' => substr($bitString, 1)];
    }

    /** @return array{0: int, 1: string} */
    private static function read(string $der, int $offset): array
    {
        [$tag, $content] = self::readAt($der, $offset);

        return [$tag, $content];
    }

    /**
     * @return array{0: int, 1: string, 2: int, 3: int} tag, content, end offset, start offset of the whole TLV
     */
    private static function readAt(string $der, int $offset): array
    {
        $start = $offset;
        $tag = ord($der[$offset++] ?? "\0");
        $length = ord($der[$offset++] ?? "\0");
        if ($length & 0x80) {
            $bytes = $length & 0x7F;
            if ($bytes < 1 || $bytes > 4) {
                throw new InvalidArgumentException('Unsupported DER length.');
            }
            $length = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($der[$offset++] ?? "\0");
            }
        }
        if ($offset + $length > strlen($der)) {
            throw new InvalidArgumentException('Truncated DER value.');
        }

        return [$tag, substr($der, $offset, $length), $offset + $length, $start];
    }
}
