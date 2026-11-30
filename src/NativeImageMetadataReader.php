<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Detector\MimeType;
use Componenta\Detector\MimeTypes\Image;
use Componenta\Image\Metadata\Exception\ImageMetadataException;
use Componenta\Image\Metadata\Internal\ImageSignature;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

final readonly class NativeImageMetadataReader implements ImageMetadataReaderInterface, FileImageMetadataReaderInterface
{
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
        $prefix = $content instanceof StreamInterface
            ? StreamReader::readPrefix($content, $this->maxHeaderBytes, StreamReadMode::PreservePosition)
            : substr($content, 0, $this->maxHeaderBytes);

        return $this->inspect($prefix);
    }

    #[\Override]
    public function readFile(string $path): ?ImageMetadata
    {
        return $this->inspect(FileReader::readPrefix($path, $this->maxHeaderBytes));
    }

    private function inspect(#[\SensitiveParameter] string $bytes): ?ImageMetadata
    {
        $format = ImageSignature::detect($bytes);
        if ($format === null) {
            return null;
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
        } elseif ($format === Image::Png && strlen($bytes) >= 26
            && substr($bytes, 8, 8) === "\x00\x00\x00\x0dIHDR") {
            $colorType = ord($bytes[25]);
            $validDepths = match ($colorType) {
                0 => [1, 2, 4, 8, 16],
                2, 4, 6 => [8, 16],
                3 => [1, 2, 4, 8],
                default => [],
            };
            if (in_array($nativeBits, $validDepths, true)) {
                $bitDepth = $nativeBits;
                $channels = match ($colorType) {
                    0 => 1,
                    2 => 3,
                    4 => 2,
                    6 => 4,
                    default => null,
                };
            }
        } elseif ($format === Image::Bmp) {
            $bitsPerPixel = $nativeBits;
        }

        return new ImageMetadata(new MimeType($format->value), $info[0], $info[1], $bitDepth, $channels, $bitsPerPixel);
    }
}
