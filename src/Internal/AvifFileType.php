<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use function in_array;
use function str_starts_with;
use function substr;

/** Leading ISO BMFF file type box inspection. @internal */
final class AvifFileType
{
    /** Return the declared extent of a structurally plausible leading ftyp. */
    public static function size(#[\SensitiveParameter] string $bytes): ?int
    {
        // Never allow a compressed SWF to reach PHP's broad image parser.
        if (strlen($bytes) < 8 || substr($bytes, 4, 4) !== 'ftyp'
            || str_starts_with($bytes, 'CWS') || str_starts_with($bytes, 'FWS')
            || str_starts_with($bytes, 'ZWS')) {
            return null;
        }

        $box = BmffBox::read($bytes, 0, PHP_INT_MAX);
        if ($box === null || $box->end - $box->payload < 8
            || ($box->end - $box->payload) % 4 !== 0) {
            return null;
        }

        return $box->end;
    }

    public static function matches(#[\SensitiveParameter] string $bytes): bool
    {
        $size = self::size($bytes);
        if ($size === null || $size > strlen($bytes)) {
            return false;
        }
        $header = substr($bytes, 0, 4) === "\0\0\0\x01" ? 16 : 8;

        if (in_array(substr($bytes, $header, 4), ['avif', 'avis'], true)) {
            return true;
        }
        // The minor version field is not a compatible brand.
        for ($offset = $header + 8; $offset < $size; $offset += 4) {
            if (in_array(substr($bytes, $offset, 4), ['avif', 'avis'], true)) {
                return true;
            }
        }

        return false;
    }
}
