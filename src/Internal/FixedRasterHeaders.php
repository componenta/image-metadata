<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use Componenta\Image\Metadata\Dimensions;

use function in_array;
use function substr;

/** Fixed-size header fields after the reader's signature gate; not a decoder. @internal */
final class FixedRasterHeaders
{
    /** @return array{Dimensions, null}|null */
    public static function gif(#[\SensitiveParameter] string $bytes): ?array
    {
        // GIF logical screen descriptor (not the size of an individual frame).
        if (strlen($bytes) < 13) {
            return null;
        }
        $width = ord($bytes[6]) | (ord($bytes[7]) << 8);
        $height = ord($bytes[8]) | (ord($bytes[9]) << 8);

        return $width > 0 && $height > 0 ? [new Dimensions($width, $height), null] : null;
    }

    /** @return array{Dimensions, ?int}|null */
    public static function bmp(#[\SensitiveParameter] string $bytes): ?array
    {
        if (strlen($bytes) < 26) {
            return null;
        }
        $header = self::uint32($bytes, 14);
        $pixelOffset = self::uint32Magnitude($bytes, 10);
        if ($header === null || $header < 12 || $pixelOffset < 14 || $pixelOffset - 14 < $header) {
            return null;
        }
        $windows = in_array($header, [40, 52, 56, 108, 124], true);
        $topDown = false;
        if ($header === 12) {
            $width = ord($bytes[18]) | (ord($bytes[19]) << 8);
            $height = ord($bytes[20]) | (ord($bytes[21]) << 8);
            $planes = ord($bytes[22]) | (ord($bytes[23]) << 8);
            $depth = ord($bytes[24]) | (ord($bytes[25]) << 8);
        } else {
            // Complete field boundaries of OS/2 2.x and known Windows DIB
            // layouts. Ambiguous 40/52/56-byte layouts use Windows semantics.
            if (strlen($bytes) < 30 || !in_array($header, [
                16, 20, 24, 28, 32, 36, 40, 42, 44, 46, 48, 52, 56, 60, 64, 108, 124,
            ], true)) {
                return null;
            }
            $width = self::uint32($bytes, 18);
            $height = self::uint32($bytes, 22);
            $planes = ord($bytes[26]) | (ord($bytes[27]) << 8);
            $depth = ord($bytes[28]) | (ord($bytes[29]) << 8);
            if ($width === null || $height === null) {
                return null;
            }
            if ($windows) {
                // Signed Windows LONG dimensions; only height may be negative.
                // Avoid native abs(INT32_MIN) and retain exact magnitudes on
                // platforms where the resulting positive integer fits.
                if ($width > 0x7fffffff) {
                    return null;
                }
                if ($height > 0x7fffffff) {
                    $topDown = true;
                    $height = (int) (0x100000000 - $height);
                } elseif ($height < 0) {
                    $topDown = true;
                    if ($height === PHP_INT_MIN) {
                        return null;
                    }
                    $height = -$height;
                }
            }
        }

        if ($width < 1 || $height < 1 || $planes !== 1) {
            return null;
        }

        // The 12-byte core layout does not define 16- or 32-bit pixels.
        // 2-bit core bitmaps are defined by Windows CE.
        $depths = $header === 12 ? [1, 2, 4, 8, 24] : [1, 2, 4, 8, 16, 24, 32];

        if ($header >= 20) {
            // The declared layout includes a compression field. Do not
            // claim a bit count when that field is outside the budget, when
            // the compression is unknown, or when it contradicts the depth.
            $compression = strlen($bytes) >= 34 ? self::uint32($bytes, 30) : null;
            // In the 40-byte Windows layout, color masks follow the DIB
            // rather than being included in it. The declared pixel offset
            // must leave room for all mandatory masks (RGB or RGBA).
            if ($header === 40 && (($compression === 3 && $pixelOffset < 66)
                || ($compression === 6 && $pixelOffset < 70))) {
                return null;
            }
            if ($topDown && in_array($compression, [1, 2, 4, 5], true)) {
                // Windows RLE and embedded JPEG/PNG require bottom-up DIBs.
                return null;
            }
            $depths = match ($compression) {
                0 => $depths,
                1 => [8], // RLE8
                2 => [4], // RLE4
                3 => $windows ? [16, 32] : [1], // BITFIELDS or OS/2 Huffman 1D
                4 => $windows ? [] : [24], // embedded JPEG or OS/2 RLE24
                6 => $windows ? [16, 32] : [], // ALPHABITFIELDS (Windows CE)
                default => [], // embedded PNG and unsupported compression
            };
        }

        return [new Dimensions($width, $height), in_array($depth, $depths, true) ? $depth : null];
    }

    /** @return array{Dimensions, null}|null */
    public static function webp(#[\SensitiveParameter] string $bytes): ?array
    {
        // RFC 9649: RIFF size counts from offset 8. The first chunk must
        // fit the declared envelope, including its padding byte.
        if (strlen($bytes) < 20) {
            return null;
        }
        $riffSize = self::uint32Magnitude($bytes, 4);
        $chunkSize = self::uint32Magnitude($bytes, 16);
        // Test the low byte directly; bitwise operators on a promoted float
        // would convert it back to a potentially overflowing signed integer.
        $remaining = $riffSize - 12 - $chunkSize - (ord($bytes[16]) & 1);
        // Any following RIFF chunk needs at least its eight-byte header.
        // A declared remainder of two, four or six bytes is impossible.
        if ($riffSize < 12 || $riffSize > 0xfffffff6 || (ord($bytes[4]) & 1) !== 0
            || $remaining < 0 || ($remaining > 0 && $remaining < 8)) {
            return null;
        }

        $type = substr($bytes, 12, 4);
        if ($type === 'VP8L') {
            if ($chunkSize < 5 || strlen($bytes) < 25 || $bytes[20] !== "\x2f"
                || (ord($bytes[24]) & 0xe0) !== 0) {
                return null;
            }
            $width = 1 + ord($bytes[21]) + ((ord($bytes[22]) & 0x3f) << 8);
            $height = 1 + (ord($bytes[22]) >> 6) + (ord($bytes[23]) << 2) + ((ord($bytes[24]) & 0x0f) << 10);
        } elseif ($type === 'VP8 ') {
            if ($chunkSize < 10 || strlen($bytes) < 30
                || substr($bytes, 23, 3) !== "\x9d\x01\x2a") {
                return null;
            }
            $tag = self::uint24($bytes, 20);
            // RFC 6386 section 9.1: key-frame type, supported profile,
            // displayable frame and first partition bounded by the payload.
            if (($tag & 1) !== 0 || (($tag >> 1) & 7) > 3
                || ($tag & 0x10) === 0 || ($tag >> 5) > $chunkSize - 10) {
                return null;
            }
            $width = ord($bytes[26]) | ((ord($bytes[27]) & 0x3f) << 8);
            $height = ord($bytes[28]) | ((ord($bytes[29]) & 0x3f) << 8);
        } elseif ($type === 'VP8X') {
            if ($chunkSize < 10 || strlen($bytes) < 30) {
                return null;
            }
            // Readers must ignore reserved/unknown fields. The area product
            // is at most 2^48, exactly representable even with 32-bit PHP's
            // floating-point promotion.
            $width = 1 + self::uint24($bytes, 24);
            $height = 1 + self::uint24($bytes, 27);
            if ($width * $height > 4294967295) {
                return null;
            }
        } else {
            return null;
        }

        return $width > 0 && $height > 0 ? [new Dimensions($width, $height), null] : null;
    }

    private static function uint24(string $bytes, int $offset): int
    {
        return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8) | (ord($bytes[$offset + 2]) << 16);
    }

    /**
     * Exact unsigned container extent, including on 32-bit PHP. The sum
     * is at most 2^32-1, below the exact integer range of binary64. These
     * values are only compared or subtracted, never exposed as dimensions.
     */
    private static function uint32Magnitude(string $bytes, int $offset): float
    {
        return self::uint24($bytes, $offset) + ord($bytes[$offset + 3]) * 16777216.0;
    }

    private static function uint32(string $bytes, int $offset): ?int
    {
        $value = unpack('Vvalue', $bytes, $offset)['value'] ?? null;

        return is_int($value) ? $value : null;
    }
}
