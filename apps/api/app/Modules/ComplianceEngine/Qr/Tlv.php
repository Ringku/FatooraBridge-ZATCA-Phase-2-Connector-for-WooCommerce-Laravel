<?php

namespace App\Modules\ComplianceEngine\Qr;

use InvalidArgumentException;

/**
 * Tag-Length-Value encoding of the QR payload (Security Features standard v1.2 §4.1):
 * one byte tag, one byte length, then the value bytes.
 */
final class Tlv
{
    /** @param  array<int, string>  $fields  tag => value bytes, encoded in ascending tag order */
    public static function encode(array $fields): string
    {
        ksort($fields);
        $out = '';
        foreach ($fields as $tag => $value) {
            if ($tag < 1 || $tag > 255) {
                throw new InvalidArgumentException("Invalid TLV tag {$tag}.");
            }
            if (strlen($value) > 255) {
                throw new InvalidArgumentException("TLV value for tag {$tag} is ".strlen($value).' bytes; at most 255 fit in a one-byte length.');
            }
            $out .= chr($tag).chr(strlen($value)).$value;
        }

        return $out;
    }

    /** @return array<int, string> tag => value bytes */
    public static function decode(string $bytes): array
    {
        $fields = [];
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            if ($offset + 2 > $length) {
                throw new InvalidArgumentException('Truncated TLV header.');
            }
            $tag = ord($bytes[$offset]);
            $size = ord($bytes[$offset + 1]);
            if ($offset + 2 + $size > $length) {
                throw new InvalidArgumentException("Truncated TLV value for tag {$tag}.");
            }
            $fields[$tag] = substr($bytes, $offset + 2, $size);
            $offset += 2 + $size;
        }

        return $fields;
    }
}
