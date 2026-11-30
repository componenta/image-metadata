<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

/**
 * Bound acquisition of the top-level AVIF metadata box without interpreting
 * its properties. PHP's libavifinfo remains the sole metadata parser.
 *
 * @internal
 */
final class AvifMetadataPrefix
{
    // Do not turn a file filled with tiny boxes into an unbounded sequence
    // of small I/O operations. Fall back to the original bounded read.
    private const int MAX_SKIPPED_BOXES = 128;

    /**
     * false: a complete version-zero meta box is available;
     * true: retain the original full-budget behavior for other layouts;
     * int: request a strictly larger absolute prefix length.
     */
    public static function next(
        #[\SensitiveParameter] string $prefix,
        int &$offset,
        int &$skippedBoxes,
        int $limit,
    ): bool|int {
        $available = strlen($prefix);
        if ($offset === 0) {
            $ftyp = AvifFileType::size($prefix);
            if ($ftyp === null || $ftyp > $available) {
                return true;
            }
            $offset = $ftyp;
        }

        while ($skippedBoxes < self::MAX_SKIPPED_BOXES) {
            if ($limit - $offset < 8) {
                return true;
            }
            if ($available - $offset < 8) {
                return $offset + 8;
            }

            $size = unpack('Nsize', $prefix, $offset)['size'] ?? null;
            $header = 8;
            if ($size === 1) {
                $header = 16;
                if ($limit - $offset < $header) {
                    return true;
                }
                if ($available - $offset < $header) {
                    return $offset + $header;
                }
                if (substr($prefix, $offset + 8, 4) !== "\0\0\0\0") {
                    return true;
                }
                $size = unpack('Nsize', $prefix, $offset + 12)['size'] ?? null;
            }
            // Zero-sized boxes extend to EOF; malformed or oversized boxes
            // are left to the native parser on the same bounded prefix.
            if (!is_int($size) || $size < $header || $size > $limit - $offset) {
                return true;
            }

            $end = $offset + $size;
            if ($end > $available) {
                return $end;
            }

            // libavifinfo skips unsupported meta versions and ends its
            // top-level scan at the first supported meta. It never needs
            // the following mdat or moov to describe the primary item.
            if (substr($prefix, $offset + 4, 4) === 'meta'
                && $size >= $header + 4 && $prefix[$offset + $header] === "\0") {
                return false;
            }

            $offset = $end;
            ++$skippedBoxes;
        }

        return true;
    }
}
