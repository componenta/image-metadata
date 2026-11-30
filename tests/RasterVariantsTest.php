<?php

declare(strict_types=1);

use Componenta\Image\Metadata\ImageMetadata;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;

test('independently encoded raster variants have exact metadata across every source', function (
    string $encoded,
    string $mime,
    int $width,
    int $height,
    ?int $depth,
    ?int $channels,
    ?int $bpp,
): void {
    $bytes = base64_decode($encoded, true);
    Assert::assertIsString($bytes);
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame($mime, $value->mimeType->value);
    Assert::assertSame([$width, $height], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertSame([$depth, $channels, $bpp], [$value->bitDepth, $value->channels, $value->bitsPerPixel]);
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(3, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'raster-variant-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with(require __DIR__ . '/fixtures/varied-raster-images.php');
