<?php

declare(strict_types=1);

use Componenta\Image\Metadata\ImageMetadata;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;

test('AVIF dimensions describe the encoded primary item rather than its thumbnail or display transform', function (string $fixture, int $width, int $height): void {
    $bytes = base64_decode($fixture, true);
    Assert::assertIsString($bytes);
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame('image/avif', $value->mimeType->value);
    Assert::assertSame([$width, $height], [$value->dimensions->width, $value->dimensions->height]);

    $stream = Utils::streamFor($bytes);
    $stream->seek(7);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(7, $stream->tell());
    Assert::assertNull((new NativeImageMetadataReader(33))->read($bytes));
    $path = tempnam(sys_get_temp_dir(), 'avif-meta-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with(require __DIR__ . '/fixtures/avif-metadata.php');
