<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use Componenta\Image\Metadata\Dimensions;

/** Non-hierarchical JPEG frame header inspection (ITU-T T.81, B.2.2). @internal */
final class JpegFrameHeader
{
    /** @return array{Dimensions, int, int}|null */
    public static function read(#[\SensitiveParameter] string $bytes): ?array
    {
        $size = strlen($bytes);
        $offset = 2; // The caller already checked the SOI signature.

        while ($offset < $size && $bytes[$offset] === "\xff") {
            $offset += strspn($bytes, "\xff", $offset);
            if ($offset >= $size) {
                return null;
            }

            $marker = ord($bytes[$offset++]);
            // TEM is standalone. Restart markers and stuffed FF bytes are
            // only meaningful inside entropy-coded data. No SOF after SOS
            // or EOI is used to infer the dimensions of this image.
            if ($marker === 0x01) {
                continue;
            }
            if ($marker < 0xc0 || ($marker >= 0xd0 && $marker <= 0xda)
                || $marker === 0xde || $size - $offset < 2) {
                return null;
            }

            $length = self::uint16($bytes, $offset);
            if ($length < 2 || $length > $size - $offset) {
                return null;
            }
            if (in_array($marker, [0xc5, 0xc6, 0xc7, 0xcd, 0xce, 0xcf], true)) {
                // A differential frame's size is not the final hierarchical
                // image size; do not report its dimensions as that image.
                return null;
            }
            if (in_array($marker, [0xc0, 0xc1, 0xc2, 0xc3, 0xc9, 0xca, 0xcb], true)) {
                return self::frame($bytes, $offset, $length, $marker);
            }
            $offset += $length;
        }

        return null;
    }

    /** @return array{Dimensions, int, int}|null */
    private static function frame(string $bytes, int $offset, int $length, int $marker): ?array
    {
        if ($length < 11) {
            return null;
        }
        $depth = ord($bytes[$offset + 2]);
        $height = self::uint16($bytes, $offset + 3);
        $width = self::uint16($bytes, $offset + 5);
        $channels = ord($bytes[$offset + 7]);
        $lossless = $marker === 0xc3 || $marker === 0xcb;
        if ($width === 0 || $height === 0 || $channels === 0
            || $length !== 8 + 3 * $channels
            || (($marker === 0xc2 || $marker === 0xca) && $channels > 4)
            || !match (true) {
                $marker === 0xc0 => $depth === 8,
                $lossless => $depth >= 2 && $depth <= 16,
                default => $depth === 8 || $depth === 12,
            }) {
            return null;
        }

        $ids = [];
        for ($component = $offset + 8, $end = $offset + $length; $component < $end; $component += 3) {
            $id = ord($bytes[$component]);
            $sampling = ord($bytes[$component + 1]);
            $horizontal = $sampling >> 4;
            $vertical = $sampling & 0x0f;
            $table = ord($bytes[$component + 2]);
            if (isset($ids[$id]) || $horizontal < 1 || $horizontal > 4
                || $vertical < 1 || $vertical > 4 || $table > ($lossless ? 0 : 3)) {
                return null;
            }
            $ids[$id] = true;
        }

        return [new Dimensions($width, $height), $depth, $channels];
    }

    private static function uint16(string $bytes, int $offset): int
    {
        return (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);
    }
}
