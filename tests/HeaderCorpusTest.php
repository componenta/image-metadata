<?php

declare(strict_types=1);

use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;

test('deterministic header mutations preserve source and budget semantics without diagnostics', function (): void {
    $fixtures = [];
    foreach (require __DIR__ . '/fixtures/raster-images.php' as $format => [$base64]) {
        $bytes = base64_decode($base64, true);
        Assert::assertIsString($bytes);
        $fixtures[$format] = $bytes;
    }
    $fixtures['BMP'] = require __DIR__ . '/fixtures/bmp.php';

    $path = tempnam(sys_get_temp_dir(), 'metadata-corpus-');
    Assert::assertIsString($path);
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        foreach ($fixtures as $format => $original) {
            $cases = [];
            foreach ([1, 3, 12, 25, 30, 32, 33, 34, 64, 256, 1024] as $budget) {
                $cases[] = [$original, $budget];
            }
            for ($i = 0; $i < 16; ++$i) {
                $seed = hash('sha256', $format . ':' . $i, true);
                $offset = ord($seed[0]) % min(strlen($original), 64);
                $mutated = $original;
                $mutated[$offset] = chr(ord($original[$offset]) ^ (1 + ord($seed[1]) % 255));
                $cases[] = [$mutated, 64 + 64 * ($i % 4)];
            }

            foreach ($cases as $index => [$bytes, $budget]) {
                $label = $format . ':' . $index . ':' . $budget;
                $reader = new NativeImageMetadataReader($budget);
                $expected = $reader->read($bytes);
                if ($expected !== null) {
                    Assert::assertTrue($expected->mimeType->isImage(), $label);
                    Assert::assertGreaterThan(0, $expected->dimensions->width, $label);
                    Assert::assertGreaterThan(0, $expected->dimensions->height, $label);
                }

                $stream = Utils::streamFor($bytes);
                $stream->seek(2);
                Assert::assertEquals($expected, $reader->read($stream), $label);
                Assert::assertSame(2, $stream->tell(), $label);
                Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes), $label);
                Assert::assertEquals($expected, $reader->readFile($path), $label);
            }
        }
    } finally {
        restore_error_handler();
        unlink($path);
    }
});
