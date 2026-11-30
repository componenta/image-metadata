<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Detector\MimeType;
use InvalidArgumentException;

/** Encoded raster header metadata, before orientation or pixel decoding. */
final readonly class ImageMetadata
{
    public function __construct(
        public MimeType $mimeType,
        public int $width,
        public int $height,
        /** Bits per encoded sample or palette index, when known. */
        public ?int $bitDepth = null,
        /** Encoded color/alpha component count, when known; not palette indices. */
        public ?int $channels = null,
        /** Encoded bits per pixel when unambiguously known (currently BMP). */
        public ?int $bitsPerPixel = null,
    ) {
        if (!$mimeType->isImage() || !$mimeType->parameters->isEmpty()) {
            throw new InvalidArgumentException('Metadata requires a concrete image MIME type without parameters.');
        }
        foreach ([$width, $height, $bitDepth, $channels, $bitsPerPixel] as $value) {
            if ($value !== null && $value < 1) {
                throw new InvalidArgumentException('Image metadata quantities must be positive.');
            }
        }
    }
}
