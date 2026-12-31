<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Mime\MimeType;
use Componenta\Mime\MimeTypes\Image;
use Componenta\Image\Metadata\Exception\ImageMetadataException;
use Componenta\Image\Metadata\Internal\FixedRasterHeaders;
use Componenta\Image\Metadata\Internal\AvifFileType;
use Componenta\Image\Metadata\Internal\AvifMetadataPrefix;
use Componenta\Image\Metadata\Internal\AvifPrimaryExtentGuard;
use Componenta\Image\Metadata\Internal\JpegFrameHeader;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

use function in_array;
use function min;
use function substr;

final readonly class NativeImageMetadataReader implements ImageMetadataReaderInterface, FileImageMetadataReaderInterface
{
    private const int FIXED_HEADER_BYTES = 33;

    /** @throws InvalidArgumentException When the inspection budget is not positive. */
    public function __construct(private int $maxHeaderBytes = 1048576)
    {
        if ($maxHeaderBytes < 1) {
            throw new InvalidArgumentException('The header byte limit must be positive.');
        }
    }

    #[\Override]
    public function read(#[\SensitiveParameter] string|StreamInterface $content): ?ImageMetadata
    {
        if ($content instanceof StreamInterface) {
            return $this->inspect(StreamReader::readAdaptivePrefix(
                $content,
                min(self::FIXED_HEADER_BYTES, $this->maxHeaderBytes),
                $this->maxHeaderBytes,
                $this->prefixDecision(),
                StreamReadMode::PreservePosition,
            ));
        }

        $limit = min(strlen($content), $this->maxHeaderBytes);
        $prefix = substr($content, 0, min(self::FIXED_HEADER_BYTES, $limit));
        if (ImageSignature::detect($prefix) === Image::Jpeg) {
            // The JPEG parser accepts an absolute bound; do not copy a large
            // string or inspect any byte beyond the budget.
            return self::inspectJpeg($content, $limit);
        }

        // Fixed headers stop at the probe. An ISO BMFF ftyp may require a
        // second, exact extent before deciding whether native AVIF is needed.
        $decide = $this->prefixDecision();
        while (strlen($prefix) < $limit) {
            $next = $decide($prefix);
            if ($next === false) {
                break;
            }
            $prefix = substr($content, 0, $next === true ? $limit : min($limit, $next));
        }

        return $this->inspect($prefix);
    }

    #[\Override]
    public function readFile(string $path): ?ImageMetadata
    {
        return $this->inspect(FileReader::readAdaptivePrefix(
            $path,
            min(self::FIXED_HEADER_BYTES, $this->maxHeaderBytes),
            $this->maxHeaderBytes,
            $this->prefixDecision(),
        ));
    }

    /** @return \Closure(string): (bool|int) */
    private function prefixDecision(): \Closure
    {
        $jpegOffset = 2;
        $avifOffset = 0;
        $avifBoxes = 0;
        /** @var Image|null $format */
        $format = null;

        return function (#[\SensitiveParameter] string $prefix) use (&$jpegOffset, &$avifOffset, &$avifBoxes, &$format): bool|int {
            $format ??= ImageSignature::detect($prefix);
            if ($format === Image::Jpeg) {
                $result = JpegFrameHeader::probe($prefix, $jpegOffset, $this->maxHeaderBytes);

                return is_int($result) ? $result : false;
            }
            if ($format === Image::Bmp && strlen($prefix) < 34 && $this->maxHeaderBytes >= 34) {
                $header = unpack('Vheader', $prefix, 14)['header'] ?? null;
                if (is_int($header) && $header >= 20 && FixedRasterHeaders::bmp($prefix) !== null) {
                    // One additional byte completes the compression field.
                    return 34;
                }
            }
            if ($format === Image::Avif) {
                return AvifMetadataPrefix::next($prefix, $avifOffset, $avifBoxes, $this->maxHeaderBytes);
            }
            if ($format === null) {
                $size = AvifFileType::size($prefix);
                if ($size !== null && $size > strlen($prefix) && $size <= $this->maxHeaderBytes) {
                    return $size;
                }
            }

            return false;
        };
    }

    private function inspect(#[\SensitiveParameter] string $bytes): ?ImageMetadata
    {
        $format = ImageSignature::detect($bytes);
        if ($format === null) {
            return null;
        }

        if ($format === Image::Png) {
            return self::inspectPng($bytes);
        }

        if ($format === Image::Gif || $format === Image::Bmp || $format === Image::Webp) {
            $header = match ($format) {
                Image::Gif => FixedRasterHeaders::gif($bytes),
                Image::Bmp => FixedRasterHeaders::bmp($bytes),
                Image::Webp => FixedRasterHeaders::webp($bytes),
            };

            return $header === null ? null : new ImageMetadata(
                self::mimeType($format),
                $header[0],
                bitsPerPixel: $header[1],
            );
        }

        if ($format === Image::Jpeg) {
            return self::inspectJpeg($bytes);
        }

        if (!function_exists('getimagesizefromstring')
            || !function_exists('set_error_handler') || !function_exists('restore_error_handler')) {
            throw new ImageMetadataException('Native image header inspection is unavailable.');
        }

        // Parse only the allowlisted raster signatures, never SVG/SWF/TIFF or
        // other native parser formats. Malformed input diagnostics are negative
        // results, not application-level warnings or leaked content.
        $diagnostic = false;
        set_error_handler(static function () use (&$diagnostic): bool {
            $diagnostic = true;
            return true;
        }, E_WARNING | E_NOTICE);
        try {
            $info = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }

        if ($diagnostic || $info === false || $info[0] < 1 || $info[1] < 1
            || $info['mime'] !== $format->value || AvifPrimaryExtentGuard::rejects($bytes)) {
            return null;
        }

        return new ImageMetadata(self::mimeType($format), new Dimensions($info[0], $info[1]));
    }

    private static function inspectJpeg(#[\SensitiveParameter] string $bytes, int $limit = PHP_INT_MAX): ?ImageMetadata
    {
        $header = JpegFrameHeader::read($bytes, $limit);

        return $header === null ? null : new ImageMetadata(
            self::mimeType(Image::Jpeg),
            $header[0],
            $header[1],
            $header[2],
        );
    }

    /** Parse the fixed-size PNG IHDR; do not read or decompress image data. */
    private static function inspectPng(#[\SensitiveParameter] string $bytes): ?ImageMetadata
    {
        if (strlen($bytes) < self::FIXED_HEADER_BYTES || substr($bytes, 8, 8) !== "\x00\x00\x00\x0dIHDR") {
            return null;
        }
        $width = unpack('Nwidth', $bytes, 16)['width'] ?? null;
        $height = unpack('Nheight', $bytes, 20)['height'] ?? null;
        if (!is_int($width) || !is_int($height) || $width < 1 || $height < 1
            || $width > 0x7fffffff || $height > 0x7fffffff) {
            return null;
        }

        $depth = ord($bytes[24]);
        $color = ord($bytes[25]);
        $allowed = match ($color) {
            0 => [1, 2, 4, 8, 16],
            2, 4, 6 => [8, 16],
            3 => [1, 2, 4, 8],
            default => [],
        };
        if (!in_array($depth, $allowed, true)
            || $bytes[26] !== "\0" || $bytes[27] !== "\0"
            || ($bytes[28] !== "\0" && $bytes[28] !== "\x01")
            || pack('N', crc32(substr($bytes, 12, 17))) !== substr($bytes, 29, 4)) {
            return null;
        }
        $channels = match ($color) {
            0 => 1,
            2 => 3,
            4 => 2,
            6 => 4,
            default => null,
        };

        return new ImageMetadata(self::mimeType(Image::Png), new Dimensions($width, $height), $depth, $channels);
    }

    /** Reuse only canonical immutable MIME values, never source bytes or metadata. */
    private static function mimeType(Image $format): MimeType
    {
        /** @var array<string, MimeType> $types */
        static $types = [];

        return $types[$format->value] ??= new MimeType($format->value);
    }

}
