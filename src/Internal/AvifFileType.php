<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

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

        $size = unpack('Nsize', $bytes, 0)['size'] ?? null;
        $header = 8;
        if ($size === 1) {
            if (strlen($bytes) < 16 || (unpack('Nhigh', $bytes, 8)['high'] ?? null) !== 0) {
                return null;
            }
            $size = unpack('Nsize', $bytes, 12)['size'] ?? null;
            $header = 16;
        }
        if (!is_int($size) || $size < $header + 8 || ($size - $header) % 4 !== 0) {
            return null;
        }

        return $size;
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
