<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Mime\MimeType;
use Componenta\Mime\MimeTypes\Image;
use Componenta\Image\Metadata\Exception\ImageMetadataException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

final readonly class NativeImageMetadataReader implements ImageMetadataReaderInterface, FileImageMetadataReaderInterface
{
    private const int PNG_HEADER_BYTES = 33;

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
                min(self::PNG_HEADER_BYTES, $this->maxHeaderBytes),
                $this->maxHeaderBytes,
                self::requiresMore(...),
                StreamReadMode::PreservePosition,
            ));
        }

        // The PNG path validates exactly the signature and the complete IHDR
        // chunk. When a large string would otherwise require copying the full
        // inspection budget, use only that fixed-size header. Other formats
        // still use the entire bounded prefix and the same native parser.
        if ($this->maxHeaderBytes > self::PNG_HEADER_BYTES
            && strlen($content) > $this->maxHeaderBytes) {
            $header = substr($content, 0, self::PNG_HEADER_BYTES);
            if (ImageSignature::detect($header) === Image::Png) {
                return self::inspectPng($header);
            }
        }

        return $this->inspect(substr($content, 0, $this->maxHeaderBytes));
    }

    #[\Override]
    public function readFile(string $path): ?ImageMetadata
    {
        return $this->inspect(FileReader::readAdaptivePrefix(
            $path,
            min(self::PNG_HEADER_BYTES, $this->maxHeaderBytes),
            $this->maxHeaderBytes,
            self::requiresMore(...),
        ));
    }

    /** Only PNG has a fully checked, fixed-size header in this implementation. */
    private static function requiresMore(#[\SensitiveParameter] string $prefix): bool
    {
        return ImageSignature::detect($prefix) !== Image::Png;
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

        if (!function_exists('getimagesizefromstring')) {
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
            || $info['mime'] !== $format->value) {
            return null;
        }

        $nativeBits = isset($info['bits']) && $info['bits'] > 0 ? $info['bits'] : null;
        $bitDepth = null;
        $channels = null;
        $bitsPerPixel = null;
        if ($format === Image::Jpeg) {
            $bitDepth = $nativeBits;
            $channels = isset($info['channels']) && $info['channels'] > 0 ? $info['channels'] : null;
        } elseif ($format === Image::Bmp) {
            // Windows DIB width is signed. PHP's header parser exposes a
            // negative width as a large unsigned integer on 64-bit builds.
            $dibSize = unpack('Vsize', $bytes, 14)['size'] ?? null;
            if (in_array($dibSize, [40, 52, 56, 108, 124], true) && $info[0] > 0x7fffffff) {
                return null;
            }
            $bitsPerPixel = in_array($nativeBits, [1, 2, 4, 8, 16, 24, 32], true) ? $nativeBits : null;
        }

        return new ImageMetadata(self::mimeType($format), new Dimensions($info[0], $info[1]), $bitDepth, $channels, $bitsPerPixel);
    }

    /** Parse the fixed-size PNG IHDR; do not read or decompress image data. */
    private static function inspectPng(#[\SensitiveParameter] string $bytes): ?ImageMetadata
    {
        if (strlen($bytes) < self::PNG_HEADER_BYTES || substr($bytes, 8, 8) !== "\x00\x00\x00\x0dIHDR") {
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
