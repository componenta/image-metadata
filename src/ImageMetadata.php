<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Mime\MimeType;
use InvalidArgumentException;

/** Encoded raster header metadata, before orientation or pixel decoding. */
final readonly class ImageMetadata
{
    public function __construct(
        public MimeType $mimeType,
        public Dimensions $dimensions,
        /** Bits per encoded sample or palette index, when known. */
        public ?int $bitDepth = null,
        /** Encoded color/alpha component count, when known; not palette indices. */
        public ?int $channels = null,
        /** Nominal raster bits per pixel when unambiguously known (currently BMP; not compressed byte occupancy). */
        public ?int $bitsPerPixel = null,
    ) {
        if (!$mimeType->isImage() || !$mimeType->parameters->isEmpty()) {
            throw new InvalidArgumentException('Metadata requires a concrete image MIME type without parameters.');
        }
        foreach ([$bitDepth, $channels, $bitsPerPixel] as $value) {
            if ($value !== null && $value < 1) {
                throw new InvalidArgumentException('Image metadata quantities must be positive.');
            }
        }
    }
}
