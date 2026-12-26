<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Benchmarks;

use Componenta\Image\Metadata\Dimensions;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes\{BeforeMethods, AfterMethods, Iterations, ParamProviders, Revs};
use Psr\Http\Message\StreamInterface;
use RuntimeException;

#[Revs(1000), Iterations(5)]
final class MetadataBench
{
    private NativeImageMetadataReader $reader;
    private string $bytes;
    private StreamInterface $stream;
    private string $path;

    public function __construct()
    {
        $this->reader = new NativeImageMetadataReader();
    }

    /** @return iterable<string, array{format: string, mime: string}> */
    public function provideRasters(): iterable
    {
        foreach (require __DIR__ . '/../tests/fixtures/raster-images.php' as $name => [, $mime]) {
            yield $name => ['format' => $name, 'mime' => $mime];
        }
        yield 'BMP' => ['format' => 'BMP', 'mime' => 'image/bmp'];
    }

    /** @param array{format: string, mime: string} $params */
    public function setUp(array $params): void
    {
        if ($params['format'] === 'BMP') {
            $this->bytes = require __DIR__ . '/../tests/fixtures/bmp.php';
        } else {
            $fixtures = require __DIR__ . '/../tests/fixtures/raster-images.php';
            $bytes = base64_decode($fixtures[$params['format']][0], true);
            if ($bytes === false) {
                throw new RuntimeException('Invalid benchmark fixture.');
            }
            $this->bytes = $bytes;
        }
        $metadata = $this->reader->read($this->bytes);
        if ($metadata === null || $metadata->mimeType->value !== $params['mime']
            || $metadata->dimensions->width !== 16 || $metadata->dimensions->height !== 9) {
            throw new RuntimeException('Benchmark fixture must produce correct metadata.');
        }
        $this->stream = Utils::streamFor($this->bytes);
        $this->stream->seek(5);
        $path = tempnam(sys_get_temp_dir(), 'image-metadata-bench-');
        if ($path === false) {
            throw new RuntimeException('Unable to create benchmark file.');
        }
        $this->path = $path;
        if (file_put_contents($this->path, $this->bytes) !== strlen($this->bytes)) {
            unlink($this->path);
            throw new RuntimeException('Unable to write benchmark file.');
        }
    }

    public function tearDown(): void
    {
        $this->stream->close();
        unlink($this->path);
    }

    public function verifyAspectRatio(): void
    {
        if (!(new Dimensions(1920, 1080))->hasSameAspectRatio(new Dimensions(16, 9))) {
            throw new RuntimeException('Expected 1920 × 1080 and 16 × 9 to have the same aspect ratio.');
        }
    }

    #[BeforeMethods('verifyAspectRatio')]
    public function benchAspectRatio(): void
    {
        (new Dimensions(1920, 1080))->hasSameAspectRatio(new Dimensions(16, 9));
    }

    #[ParamProviders('provideRasters'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchBytes(): void
    {
        $this->reader->read($this->bytes);
    }

    #[ParamProviders('provideRasters'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchStream(): void
    {
        $this->reader->read($this->stream);
    }

    #[ParamProviders('provideRasters'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchFile(): void
    {
        $this->reader->readFile($this->path);
    }

    #[ParamProviders('provideRasters'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchNativeHeader(): void
    {
        getimagesizefromstring($this->bytes);
    }
}
