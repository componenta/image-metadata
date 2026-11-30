<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use Componenta\Image\Metadata\Exception\ImageMetadataExceptionInterface;
use Componenta\Stdlib\Exception\FileExceptionInterface;

interface FileImageMetadataReaderInterface
{
    /**
     * Inspect a bounded prefix of a caller-authorized local regular file.
     * The reader owns and closes its file handle. URLs and wrappers are unsupported.
     * A result establishes header metadata only.
     *
     * @throws FileExceptionInterface Expected file acquisition or I/O failure.
     * @throws ImageMetadataExceptionInterface Expected inspection backend failure.
     */
    public function readFile(string $path): ?ImageMetadata;
}
