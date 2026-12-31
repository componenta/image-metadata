<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use Componenta\Image\Metadata\Dimensions;

use function in_array;
use function max;
use function min;

/** Non-hierarchical JPEG frame header inspection (ITU-T T.81, B.2.2). @internal */
final class JpegFrameHeader
{
    private const int READ_AHEAD = 256;

    /** @return array{Dimensions, int, int}|null */
    public static function read(#[\SensitiveParameter] string $bytes, int $limit = PHP_INT_MAX): ?array
    {
        $offset = 2;
        $result = self::probe($bytes, $offset, $limit);

        return is_array($result) ? $result : null;
    }

    /**
     * Inspect from the last completed segment boundary. An integer requests
     * more bytes, an array is terminal metadata, null is a terminal rejection.
     * The caller bounds every request by its inspection budget.
     *
     * @return array{Dimensions, int, int}|int|null
     */
    public static function probe(#[\SensitiveParameter] string $bytes, int &$offset, int $limit = PHP_INT_MAX): array|int|null
    {
        $size = min(strlen($bytes), $limit);

        while ($offset < $size && $bytes[$offset] === "\xff") {
            $markerOffset = $offset + strspn($bytes, "\xff", $offset, $size - $offset);
            if ($markerOffset >= $size) {
                // Keep one marker-prefix byte and never scan a long fill run
                // again. Small bounded read-ahead avoids one I/O call per FF.
                $offset = $size - 1;
                return self::nextExtent($size, $limit);
            }

            $marker = ord($bytes[$markerOffset]);
            $afterMarker = $markerOffset + 1;
            // Keep the last FF when a marker's header is incomplete.
            $offset = $markerOffset - 1;
            if ($marker === 0x01) {
                $offset = $afterMarker;
                continue;
            }
            if ($marker < 0xc0 || ($marker >= 0xd0 && $marker <= 0xda)
                || $marker === 0xde
                || in_array($marker, [0xc5, 0xc6, 0xc7, 0xcd, 0xce, 0xcf], true)) {
                return null;
            }
            $isFrame = in_array($marker, [0xc0, 0xc1, 0xc2, 0xc3, 0xc9, 0xca, 0xcb], true);
            if ($limit - $afterMarker < 2) {
                return null;
            }
            if ($size - $afterMarker < 2) {
                return $isFrame ? $afterMarker + 2 : self::nextExtent($size, $limit);
            }

            $length = self::uint16($bytes, $afterMarker);
            if ($length < 2 || $length > $limit - $afterMarker) {
                return null;
            }
            if ($isFrame) {
                // SOF length is 8 + 3*Nf. Nf is an unsigned byte and
                // progressive frames allow no more than four components.
                // Reject impossible lengths before acquiring the segment.
                $maximum = $marker === 0xc2 || $marker === 0xca ? 20 : 773;
                if ($length < 11 || $length > $maximum || ($length - 8) % 3 !== 0) {
                    return null;
                }
            }

            $end = $afterMarker + $length;
            if ($end > $size) {
                // Coalesce short non-frame segments, but read a known SOF
                // exactly. At most READ_AHEAD bytes are requested beyond
                // the available prefix when the next segment is short.
                return $isFrame ? $end : max($end, $size + min(self::READ_AHEAD, $limit - $size));
            }
            if ($isFrame) {
                return self::frame($bytes, $afterMarker, $length, $marker);
            }
            $offset = $end;
        }

        // At a segment boundary the next marker may require a modest read-ahead.
        return $offset === $size ? self::nextExtent($size, $limit) : null;
    }

    private static function nextExtent(int $size, int $limit): ?int
    {
        return $size < $limit ? $size + min(self::READ_AHEAD, $limit - $size) : null;
    }

    /** @return array{Dimensions, int, int}|null */
    private static function frame(string $bytes, int $offset, int $length, int $marker): ?array
    {
        $depth = ord($bytes[$offset + 2]);
        $height = self::uint16($bytes, $offset + 3);
        $width = self::uint16($bytes, $offset + 5);
        $channels = ord($bytes[$offset + 7]);
        $lossless = $marker === 0xc3 || $marker === 0xcb;
        if ($width === 0 || $height === 0 || $channels === 0
            || $length !== 8 + 3 * $channels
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
