<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Benchmarks;

use Componenta\Image\Metadata\NativeImageMetadataReader;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes\{BeforeMethods, AfterMethods, Iterations, ParamProviders, Revs};
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Full raster fixtures with legal metadata/padding blocks, not decompressed
 * pixel workloads. Compare staged header I/O with acquisition of a full prefix.
 */
#[Revs(20), Iterations(3)]
final class VariableMetadataBench
{
    private const int BUDGET = 1048576;

    private NativeImageMetadataReader $reader;
    private string $bytes;
    private StreamInterface $stream;
    private string $path;

    /** @return iterable<string, array{case: string}> */
    public function provideCases(): iterable
    {
        foreach (['jpeg-early', 'jpeg-late', 'avif'] as $case) {
            yield $case => ['case' => $case];
        }
    }

    /** @param array{case: string} $params */
    public function setUp(array $params): void
    {
        $case = $params['case'];
        $format = $case === 'avif' ? 'AVIF' : 'JPEG';
        $fixtures = require __DIR__ . '/../tests/fixtures/raster-images.php';
        $original = base64_decode($fixtures[$format][0], true);
        if ($original === false) {
            throw new RuntimeException('Invalid encoded fixture.');
        }
        if ($case === 'avif') {
            // A trailing free box does not relocate the existing item data.
            $padding = str_repeat("\0", 2 * self::BUDGET);
            $this->bytes = $original . pack('N', strlen($padding) + 8) . 'free' . $padding;
        } else {
            // Insert legal COM marker segments before/after SOF, before SOS.
            $start = strpos($original, "\xff\xc0");
            if ($start === false) {
                throw new RuntimeException('Missing baseline SOF in JPEG fixture.');
            }
            $length = unpack('nlength', $original, $start + 2)['length'];
            $end = $start + 2 + $length;
            $segment = "\xff\xfe" . pack('n', 65535) . str_repeat('x', 65533);
            $before = $case === 'jpeg-late' ? 12 : 0;
            $this->bytes = substr($original, 0, $start)
                . str_repeat($segment, $before)
                . substr($original, $start, $end - $start)
                . str_repeat($segment, 32 - $before)
                . substr($original, $end);
        }

        $this->reader = new NativeImageMetadataReader(self::BUDGET);
        $metadata = $this->reader->read($this->bytes);
        $native = getimagesizefromstring($this->bytes);
        if (strlen($this->bytes) <= 2 * self::BUDGET || $metadata === null || $native === false
            || [$native[0], $native[1], $native['mime']] !== [16, 9, $fixtures[$format][1]]
            || [$metadata->dimensions->width, $metadata->dimensions->height, $metadata->mimeType->value] !== [16, 9, $fixtures[$format][1]]) {
            throw new RuntimeException('Variable-header fixture is incorrect.');
        }

        $this->stream = Utils::streamFor($this->bytes);
        $this->stream->seek(17);
        $path = tempnam(sys_get_temp_dir(), 'variable-metadata-bench-');
        if ($path === false) {
            $this->stream->close();
            throw new RuntimeException('Unable to create benchmark fixture.');
        }
        $this->path = $path;
        try {
            if (file_put_contents($path, $this->bytes) !== strlen($this->bytes)
                || $this->reader->read($this->stream) != $metadata
                || $this->stream->tell() !== 17
                || $this->reader->readFile($path) != $metadata
                || $this->reader->read(substr($this->bytes, 0, self::BUDGET)) != $metadata) {
                throw new RuntimeException('Variable-header fixture source contracts differ.');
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
    public function benchBytes(): void
    {
        $this->reader->read($this->bytes);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchStream(): void
    {
        $this->reader->read($this->stream);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchFile(): void
    {
        $this->reader->readFile($this->path);
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchFullPrefixBytes(): void
    {
        $this->reader->read(substr($this->bytes, 0, self::BUDGET));
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchFullPrefixStream(): void
    {
        $this->reader->read(StreamReader::readPrefix($this->stream, self::BUDGET, StreamReadMode::PreservePosition));
    }

    #[ParamProviders('provideCases'), BeforeMethods('setUp'), AfterMethods('tearDown')]
    public function benchFullPrefixFile(): void
    {
        $this->reader->read(FileReader::readPrefix($this->path, self::BUDGET));
    }
}
