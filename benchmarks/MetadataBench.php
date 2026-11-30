<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Benchmarks;

use Componenta\Image\Metadata\Dimensions;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes\{Iterations, Revs};

#[Revs(1000), Iterations(5)]
final class MetadataBench
{
    private NativeImageMetadataReader $reader;
    private string $bytes;

    public function __construct()
    {
        $this->reader = new NativeImageMetadataReader();
        $this->bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAJCAIAAAC0SDtlAAAAF0lEQVR4nGMUiapgIAUwkaR6VAOtNAAAm08A+NaOeXAAAAAASUVORK5CYII=', true);
    }

    public function benchAspectRatio(): void
    {
        (new Dimensions(1920, 1080))->hasSameAspectRatio(new Dimensions(16, 9));
    }

    public function benchBytes(): void
    {
        $this->reader->read($this->bytes);
    }

    public function benchStream(): void
    {
        $this->reader->read(Utils::streamFor($this->bytes));
    }
}
