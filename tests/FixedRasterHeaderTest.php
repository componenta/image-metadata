<?php

declare(strict_types=1);

use Componenta\Image\Metadata\NativeImageMetadataReader;
use Componenta\Image\Metadata\ImageMetadata;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;

function webpHeaderFixture(string $type, string $payload, ?int $chunkSize = null, ?int $riffSize = null): string
{
    $size = $chunkSize ?? strlen($payload);

    return 'RIFF' . pack('V', $riffSize ?? (12 + $size + ($size & 1))) . 'WEBP'
        . $type . pack('V', $size) . $payload;
}

test('WebP header dimensions are independent of pixel payload and reserved VP8X fields', function (string $header, int $width, int $height): void {
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($header);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame('image/webp', $value->mimeType->value);
    Assert::assertSame([$width, $height, null, null, null], [
        $value->dimensions->width, $value->dimensions->height, $value->bitDepth, $value->channels, $value->bitsPerPixel,
    ]);
    $stream = Utils::streamFor($header . str_repeat('x', 1000));
    $stream->seek(3);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(3, $stream->tell());
})->with([
    'lossy key frame' => [webpHeaderFixture('VP8 ', "\x10\x00\x00\x9d\x01\x2a" . pack('v2', 16, 9), 100), 16, 9],
    'lossless 1x1' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 100), 1, 1],
    'lossless maximum' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0x1fffffff), 100), 16384, 16384],
    'extended canvas' => [webpHeaderFixture('VP8X', "\xff\xff\xff\xff\x0f\0\0\x08\0\0"), 16, 9],
    'extended future fields' => [webpHeaderFixture('VP8X', "\x02\0\0\0\x0f\0\0\x08\0\0", 12), 16, 9],
]);

test('WebP rejects false dimensions from malformed first-chunk headers', function (string $header): void {
    $reader = new NativeImageMetadataReader();
    Assert::assertNull($reader->read($header . str_repeat("\0", 64)));
})->with([
    'lossless invalid magic' => [webpHeaderFixture('VP8L', "\0" . pack('V', 0))],
    'lossless invalid version' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0x20000000))],
    'lossless short declared chunk' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 4)],
    'lossy invalid start code' => [webpHeaderFixture('VP8 ', str_repeat("\0", 6) . pack('v2', 16, 9))],
    'lossy inter frame' => [webpHeaderFixture('VP8 ', "\x11\0\0\x9d\x01\x2a" . pack('v2', 16, 9))],
    'lossy zero width' => [webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 0, 9))],
    'lossy short declared chunk' => [webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 9)],
    'RIFF too small' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, 16)],
    'RIFF missing padding' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, 17)],
    'RIFF maximum exceeded' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, 0xfffffff8)],
    'VP8X excessive area' => [webpHeaderFixture('VP8X', "\0\0\0\0\xff\xff\x00\xff\xff\x00")],
    'VP8X short declared chunk' => [webpHeaderFixture('VP8X', "\0\0\0\0\x0f\0\0\x08\0\0", 9)],
    'wrong first chunk' => [webpHeaderFixture('JUNK', str_repeat("\0", 10))],
]);

test('fixed raster parsers enforce actual header byte boundaries', function (string $header, int $required): void {
    Assert::assertNull((new NativeImageMetadataReader($required - 1))->read($header));
    Assert::assertInstanceOf(ImageMetadata::class, (new NativeImageMetadataReader($required))->read($header));
})->with([
    'GIF screen' => ["GIF89a" . pack('vvCCC', 16, 9, 0, 0, 0), 13],
    'BMP core' => ['BM' . pack('VvvV', 26, 0, 0, 26) . pack('Vvvvv', 12, 16, 9, 1, 24), 26],
    'BMP info' => ['BM' . pack('VvvV', 54, 0, 0, 54) . pack('VVVvv', 40, 16, 9, 1, 24), 30],
    'VP8L' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 15 | (8 << 14)), 100), 25],
    'VP8' => [webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 100), 30],
    'VP8X' => [webpHeaderFixture('VP8X', "\0\0\0\0\x0f\0\0\x08\0\0"), 30],
]);

test('BMP dimension and depth interpretation is exact for Windows and OS/2', function (): void {
    $reader = new NativeImageMetadataReader();
    $bmp = static fn (int $header, int $width, int $height, int $depth): string => 'BM'
        . pack('VvvV', 14 + $header, 0, 0, 14 + $header)
        . pack('VVVvv', $header, $width, $height, 1, $depth);
    Assert::assertNull($reader->read($bmp(40, -1, 9, 24)));
    Assert::assertNull($reader->read($bmp(15, 16, 9, 24)));
    Assert::assertNull($reader->read($bmp(40, 16, 0, 24)));
    Assert::assertSame(9, $reader->read($bmp(40, 16, -9, 24))?->dimensions->height);
    Assert::assertSame(24, $reader->read($bmp(64, 16, 9, 24))?->bitsPerPixel);
    Assert::assertNull($reader->read('BM' . pack('VvvV', 26, 0, 0, 26) . pack('Vvvvv', 12, 16, 9, 1, 280))?->bitsPerPixel);

    if (PHP_INT_SIZE >= 8) {
        Assert::assertSame(2147483648, $reader->read($bmp(40, 16, -2147483648, 24))?->dimensions->height);
        Assert::assertSame(4294967295, $reader->read($bmp(64, 16, 4294967295, 24))?->dimensions->height);
        Assert::assertSame(4294967295, $reader->read($bmp(16, 4294967295, 9, 24))?->dimensions->width);
    }
});
