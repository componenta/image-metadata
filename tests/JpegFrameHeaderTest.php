<?php

declare(strict_types=1);

use Componenta\Image\Metadata\ImageMetadata;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;

function jpegMetadataFrame(int $marker = 0xc0, int $depth = 8, int $width = 16, int $height = 9, string $components = "\x01\x11\x00\x02\x11\x01\x03\x11\x01", ?int $count = null, ?int $length = null): string
{
    return "\xff" . chr($marker)
        . pack('nCnnC', $length ?? (8 + strlen($components)), $depth, $height, $width, $count ?? intdiv(strlen($components), 3))
        . $components;
}

test('complete JPEG frame headers provide exact encoded metadata without a pixel payload', function (int $marker, int $depth, string $components): void {
    // SOI + APP/COM payloads containing marker-like bytes + marker fill + SOF.
    $comment = "\xff\xc0\xff\xd9\xff\xda";
    $header = "\xff\xd8\xff\xfe" . pack('n', strlen($comment) + 2) . $comment
        . "\xff" . jpegMetadataFrame($marker, $depth, 321, 123, $components);
    $reader = new NativeImageMetadataReader(strlen($header));
    $metadata = $reader->read($header);
    Assert::assertInstanceOf(ImageMetadata::class, $metadata);
    Assert::assertSame('image/jpeg', $metadata->mimeType->value);
    Assert::assertSame([321, 123, $depth, intdiv(strlen($components), 3)], [
        $metadata->dimensions->width, $metadata->dimensions->height, $metadata->bitDepth, $metadata->channels,
    ]);
    Assert::assertNull((new NativeImageMetadataReader(strlen($header) - 1))->read($header));
    $stream = Utils::streamFor($header . 'unrelated bytes');
    $stream->seek(3);
    Assert::assertEquals($metadata, $reader->read($stream));
    Assert::assertSame(3, $stream->tell());
})->with([
    'baseline grayscale' => [0xc0, 8, "\x01\x11\x00"],
    'extended 12-bit' => [0xc1, 12, "\x01\x21\x03"],
    'progressive' => [0xc2, 8, "\x01\x22\x00\x02\x11\x01\x03\x11\x01"],
    'lossless 2-bit' => [0xc3, 2, "\x01\x11\x00"],
    'lossless 16-bit arithmetic' => [0xcb, 16, "\x01\x11\x00"],
    'extended arithmetic' => [0xc9, 8, "\x01\x11\x00"],
    'progressive arithmetic' => [0xca, 12, "\x01\x11\x00"],
]);

test('malformed JPEG frame metadata is rejected rather than recovered from incomplete or contradictory fields', function (string $frame): void {
    $reader = new NativeImageMetadataReader();
    $bytes = "\xff\xd8" . $frame;
    Assert::assertNull($reader->read($bytes));
    $stream = Utils::streamFor($bytes);
    $stream->seek(1);
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(1, $stream->tell());
})->with([
    'short segment length' => [jpegMetadataFrame(length: 2)],
    'overlong segment length' => [jpegMetadataFrame(length: 18)],
    'truncated component list' => [substr(jpegMetadataFrame(), 0, -1)],
    'zero components' => [jpegMetadataFrame(components: '', count: 0)],
    'incorrect component count' => [jpegMetadataFrame(count: 2)],
    'baseline wrong precision' => [jpegMetadataFrame(depth: 12)],
    'zero precision' => [jpegMetadataFrame(depth: 0)],
    'extended wrong precision' => [jpegMetadataFrame(0xc1, 16)],
    'lossless wrong precision' => [jpegMetadataFrame(0xc3, 17)],
    'lossless precision below minimum' => [jpegMetadataFrame(0xc3, 1)],
    'zero width' => [jpegMetadataFrame(width: 0)],
    'DNL-only height' => [jpegMetadataFrame(height: 0)],
    'duplicate component ids' => [jpegMetadataFrame(components: "\x01\x11\x00\x01\x11\x01")],
    'zero horizontal sampling' => [jpegMetadataFrame(components: "\x01\x01\x00")],
    'zero vertical sampling' => [jpegMetadataFrame(components: "\x01\x10\x00")],
    'horizontal sampling above maximum' => [jpegMetadataFrame(components: "\x01\x51\x00")],
    'vertical sampling above maximum' => [jpegMetadataFrame(components: "\x01\x15\x00")],
    'invalid quantization selector' => [jpegMetadataFrame(components: "\x01\x11\x04")],
    'lossless quantization selector must be zero' => [jpegMetadataFrame(0xc3, 8, components: "\x01\x11\x01")],
    'too many progressive components' => [jpegMetadataFrame(0xc2, 8, components: "\x01\x11\x00\x02\x11\x00\x03\x11\x00\x04\x11\x00\x05\x11\x00")],
    'differential frame' => [jpegMetadataFrame(0xc5)],
    'hierarchical marker' => ["\xff\xde\x00\x02" . jpegMetadataFrame()],
    'restart before scan' => ["\xff\xd0" . jpegMetadataFrame()],
    'stuffed byte outside scan' => ["\xff\x00" . jpegMetadataFrame()],
    'SOF after EOI' => ["\xff\xd9" . jpegMetadataFrame()],
    'SOF after SOS' => ["\xff\xda\x00\x02" . jpegMetadataFrame()],
    'incomplete APP marker' => ["\xff\xe1\xff\xff" . jpegMetadataFrame()],
    'no frame' => ["\xff\xfe\x00\x02"],
]);

test('every truncation of the complete JPEG frame header is a negative result without warnings', function (): void {
    $header = "\xff\xd8\xff\xe0\x00\x02" . jpegMetadataFrame();
    $reader = new NativeImageMetadataReader();
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        for ($length = 0; $length < strlen($header); ++$length) {
            Assert::assertNull($reader->read(substr($header, 0, $length)), (string) $length);
        }
        Assert::assertSame(16, $reader->read($header)?->dimensions->width);
    } finally {
        restore_error_handler();
    }
});


test('JPEG marker fill can cross inspection stages without being mistaken for segment data', function (): void {
    $bytes = "\xff\xd8" . str_repeat("\xff", 1200) . "\x01" . jpegMetadataFrame();
    $reader = new NativeImageMetadataReader(strlen($bytes));
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    $stream = Utils::streamFor($bytes . 'tail');
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    Assert::assertNull((new NativeImageMetadataReader(strlen($bytes) - 1))->read($bytes));
});


test('maximum legal frame component counts are accepted and exact budget boundaries are maintained', function (int $marker, int $count): void {
    $components = '';
    for ($i = 0; $i < $count; ++$i) {
        $components .= chr($i) . "\x11\x00";
    }
    $bytes = "\xff\xd8" . jpegMetadataFrame($marker, components: $components);
    $reader = new NativeImageMetadataReader(strlen($bytes));
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame($count, $value->channels);
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(3, $stream->tell());
    Assert::assertNull((new NativeImageMetadataReader(strlen($bytes) - 1))->read($bytes));
})->with([[0xc1, 255], [0xc2, 4], [0xca, 4]]);
