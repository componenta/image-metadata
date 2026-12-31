<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use function substr;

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

            if (substr($prefix, $offset, 4) === "\0\0\0\x01") {
                if ($limit - $offset < 16) {
                    return true;
                }
                if ($available - $offset < 16) {
                    return $offset + 16;
                }
            }

            // Zero-sized boxes extend to EOF; malformed or oversized boxes
            // are left to the native parser on the same bounded prefix.
            $box = BmffBox::read($prefix, $offset, $limit);
            if ($box === null) {
                return true;
            }
            if ($box->end > $available) {
                return $box->end;
            }

            // libavifinfo skips unsupported meta versions and ends its
            // top-level scan at the first supported meta.
            if ($box->type === 'meta' && $box->end - $box->payload >= 4
                && $prefix[$box->payload] === "\0") {
                return false;
            }

            $offset = $box->end;
            ++$skippedBoxes;
        }

        return true;
    }
}
