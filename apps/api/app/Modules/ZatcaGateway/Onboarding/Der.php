<?php

namespace App\Modules\ZatcaGateway\Onboarding;

use InvalidArgumentException;

/**
 * Minimal DER encoder for the certificate signing request. Only the types the ZATCA CSR uses
 * are supported, so every byte of the request is under our control and reviewable.
 */
final class Der
{
    public static function sequence(string ...$items): string
    {
        return self::tlv("\x30", implode('', $items));
    }

    public static function set(string ...$items): string
    {
        return self::tlv("\x31", implode('', $items));
    }

    public static function integer(int $value): string
    {
        if ($value < 0 || $value > 127) {
            throw new InvalidArgumentException('Only small non-negative integers are supported.');
        }

        return self::tlv("\x02", chr($value));
    }

    public static function oid(string $dotted): string
    {
        $parts = array_map('intval', explode('.', $dotted));
        $bytes = chr(40 * $parts[0] + $parts[1]);
        foreach (array_slice($parts, 2) as $part) {
            $chunk = chr($part & 0x7F);
            while (($part >>= 7) > 0) {
                $chunk = chr(0x80 | ($part & 0x7F)).$chunk;
            }
            $bytes .= $chunk;
        }

        return self::tlv("\x06", $bytes);
    }

    public static function utf8(string $value): string
    {
        return self::tlv("\x0C", $value);
    }

    public static function printable(string $value): string
    {
        if (preg_match("~^[A-Za-z0-9 '()+,\-./:=?]*$~", $value) !== 1) {
            throw new InvalidArgumentException('Not a PrintableString.');
        }

        return self::tlv("\x13", $value);
    }

    public static function octetString(string $bytes): string
    {
        return self::tlv("\x04", $bytes);
    }

    /** BIT STRING without unused bits. */
    public static function bitString(string $bytes): string
    {
        return self::tlv("\x03", "\x00".$bytes);
    }

    /** Context-specific constructed tag [n]. */
    public static function context(int $tag, string $contents): string
    {
        return self::tlv(chr(0xA0 | $tag), $contents);
    }

    private static function tlv(string $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            return $tag.chr($length).$value;
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return $tag.chr(0x80 | strlen($bytes)).$bytes.$value;
    }
}
