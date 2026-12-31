<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Mime\MimeTypes\Image;
use Componenta\Image\Metadata\Internal\AvifFileType;

use function str_starts_with;
use function substr;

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
            AvifFileType::matches($bytes) => Image::Avif,
            default => null,
        };
    }

}
