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


test('AVIF rejects unusable primary item properties and malformed metadata box boundaries', function (string $box, int $offset, string $replacement): void {
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['rotated thumbnail'][0], true);
    Assert::assertIsString($bytes);
    $position = strpos($bytes, $box);
    Assert::assertIsInt($position);
    $bytes = substr_replace($bytes, $replacement, $position + $offset, strlen($replacement));

    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'avif-invalid-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertNull($reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([
    'zero primary width' => ['ispe', 8, pack('N', 0)],
    'missing primary item' => ['pitm', 8, pack('n', 100)],
    'invalid meta extent' => ['meta', -4, pack('N', 4)],
    'invalid spatial extent' => ['ispe', -4, pack('N', 8)],
    'invalid property association extent' => ['ipma', -4, pack('N', 8)],
    'missing metadata box' => ['meta', 0, 'free'],
]);

test('AVIF primary dimensions retain the exact unsigned 32-bit field on 64-bit PHP', function (): void {
    if (PHP_INT_SIZE < 8) {
        $this->markTestSkipped('Unsigned 32-bit dimension cannot fit a native integer.');
    }
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['rotated thumbnail'][0], true);
    Assert::assertIsString($bytes);
    $position = strpos($bytes, 'ispe');
    Assert::assertIsInt($position);
    $bytes = substr_replace($bytes, pack('N', 0xffffffff), $position + 8, 4);
    $value = (new NativeImageMetadataReader())->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([4294967295, 16], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertTrue($value->dimensions->exceedsPixelCount(1000000000));
});
