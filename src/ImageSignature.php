<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Detector\MimeTypes\Image;

/** Recognize a supported raster signature before invoking a native parser. Not proof of file integrity. */
final class ImageSignature
{
    private function __construct() {}

    /** Returns a known raster format, or null; does not inspect dimensions or decode pixels. */
    public static function detect(#[\SensitiveParameter] string $bytes): ?Image
    {
        return match (true) {
            str_starts_with($bytes, "\xff\xd8\xff") => Image::Jpeg,
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => Image::Png,
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => Image::Gif,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => Image::Webp,
            str_starts_with($bytes, 'BM') => Image::Bmp,
            self::hasAvifFileType($bytes) => Image::Avif,
            default => null,
        };
    }

    private static function hasAvifFileType(#[\SensitiveParameter] string $bytes): bool
    {
        // Never route SWF (including compressed SWF) into PHP's broad image parser.
        if (strlen($bytes) < 16 || substr($bytes, 4, 4) !== 'ftyp'
            || str_starts_with($bytes, 'CWS') || str_starts_with($bytes, 'FWS')
            || str_starts_with($bytes, 'ZWS')) {
            return false;
        }

        $size = unpack('Nsize', $bytes, 0)['size'] ?? null;
        $header = 8;
        if ($size === 1) {
            if (strlen($bytes) < 24 || (unpack('Nhigh', $bytes, 8)['high'] ?? null) !== 0) {
                return false;
            }
            $size = unpack('Nsize', $bytes, 12)['size'] ?? null;
            $header = 16;
        }
        if (!is_int($size) || $size < $header + 8 || $size > strlen($bytes)
            || ($size - $header) % 4 !== 0) {
            return false;
        }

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
