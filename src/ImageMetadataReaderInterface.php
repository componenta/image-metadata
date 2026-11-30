<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Image\Metadata\Exception\ImageMetadataExceptionInterface;
use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Psr\Http\Message\StreamInterface;

interface ImageMetadataReaderInterface
{
    /**
     * Inspect a bounded prefix. Strings always contain binary content, not paths.
     * Read seekable streams from the beginning and restore their original position,
     * including on failure. Reject non-seekable streams without consuming them.
     * Caller-owned streams are never closed.
     *
     * Null means no recognized metadata within the inspection budget, not proof
     * that the complete file is invalid. A result does not prove file integrity.
     *
     * @throws ImageMetadataExceptionInterface Expected inspection backend failure.
     * @throws StreamExceptionInterface Expected stream acquisition or restoration failure.
     */
    public function read(#[\SensitiveParameter] string|StreamInterface $content): ?ImageMetadata;
}
