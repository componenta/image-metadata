<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Benchmarks;

use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes\{BeforeMethods, AfterMethods, Iterations, ParamProviders, Revs};
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Complete 2048 x 1536 raster files with deliberately uncompressed RGB data.
 * Both the 64-byte and 1 MiB budgets contain all required header metadata.
 */
#[Revs(50), Iterations(5)]
final class LargeMetadataBench
{
    private const int WIDTH = 2048;
    private const int HEIGHT = 1536;

    private NativeImageMetadataReader $reader;
    private string $bytes;
    private StreamInterface $stream;
    private string $path;

    /** @return iterable<string, array{format: string, budget: int}> */
    public function provideCases(): iterable
    {
        foreach (['png', 'bmp'] as $format) {
            foreach ([64, 1048576] as $budget) {
                yield strtoupper($format) . '-' . $budget => ['format' => $format, 'budget' => $budget];
            }
        }
    }

    /** @param array{format: string, budget: int} $params */
    public function setUp(array $params): void
    {
        $this->reader = new NativeImageMetadataReader($params['budget']);
        $this->bytes = $params['format'] === 'png' ? self::png() : self::bmp();
        $native = getimagesizefromstring($this->bytes);
        $metadata = $this->reader->read($this->bytes);
        if (strlen($this->bytes) < 9 * 1024 * 1024 || $native === false
            || $native[0] !== self::WIDTH || $native[1] !== self::HEIGHT
            || $metadata === null || $metadata->mimeType->value !== 'image/' . $params['format']
            || $metadata->dimensions->width !== self::WIDTH
            || $metadata->dimensions->height !== self::HEIGHT) {
            throw new RuntimeException('Large fixture has incorrect metadata.');
        }

        $resource = fopen('php://memory', 'w+b');
        if ($resource === false) {
            throw new RuntimeException('Unable to create memory stream.');
        }
        if (fwrite($resource, $this->bytes) !== strlen($this->bytes)) {
            fclose($resource);
            throw new RuntimeException('Unable to write memory stream.');
        }
        $this->stream = Utils::streamFor($resource);
        $this->stream->seek(17);

        $path = tempnam(sys_get_temp_dir(), 'image-metadata-large-');
        if ($path === false) {
            $this->stream->close();
            throw new RuntimeException('Unable to create large fixture file.');
        }
        $this->path = $path;
        try {
            if (file_put_contents($path, $this->bytes) !== strlen($this->bytes)
                || $this->reader->read($this->stream) != $metadata
                || $this->stream->tell() !== 17
                || $this->reader->readFile($path) != $metadata) {
                throw new RuntimeException('Large fixture source contracts differ.');
            }
        } catch (\Throwable $error) {
            $this->tearDown();
            throw $error;
        }
    }

    public function tearDown(): void
    {
        $this->stream->close();
        unlink($this->path);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchLargeBytes(): void
    {
        $this->reader->read($this->bytes);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchLargeMemoryStream(): void
    {
        $this->reader->read($this->stream);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchLargeFile(): void
    {
        $this->reader->readFile($this->path);
    }

    private static function png(): string
    {
        $chunk = static function (string $type, string $payload): string {
            return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
        };
        $row = "\0" . str_repeat("\x12\x34\x56", self::WIDTH);
        $data = gzcompress(str_repeat($row, self::HEIGHT), 0);
        if ($data === false) {
            throw new RuntimeException('Unable to encode PNG fixture.');
        }

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', self::WIDTH, self::HEIGHT, 8, 2, 0, 0, 0))
            . $chunk('IDAT', $data)
            . $chunk('IEND', '');
    }

    private static function bmp(): string
    {
        // WIDTH * 3 is a multiple of 4, so 24-bit rows need no padding.
        $pixels = str_repeat("\x56\x34\x12", self::WIDTH * self::HEIGHT);

        return 'BM' . pack('VvvV', 54 + strlen($pixels), 0, 0, 54)
            . pack('VVVvvVVVVVV', 40, self::WIDTH, self::HEIGHT, 1, 24, 0, strlen($pixels), 0, 0, 0, 0)
            . $pixels;
    }
}
