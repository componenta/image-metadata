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
    'lossy unknown profile' => [webpHeaderFixture('VP8 ', "\x18\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 100)],
    'lossy invisible frame' => [webpHeaderFixture('VP8 ', "\0\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 100)],
    'lossy first partition exceeds chunk' => [webpHeaderFixture('VP8 ', "\x50\x0b\0\x9d\x01\x2a" . pack('v2', 16, 9), 99)],
    'lossy zero width' => [webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 0, 9))],
    'lossy short declared chunk' => [webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 9)],
    'RIFF too small' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, 16)],
    'RIFF missing padding' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, 17)],
    // pack('V', -8) writes 0xfffffff8 on both 32-bit and 64-bit PHP.
    'RIFF maximum exceeded' => [webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 5, -8)],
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
        . pack('VVVvv', $header, $width, $height, 1, $depth)
        . ($header >= 20 ? pack('V', 0) : '');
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

test('fixed raster readers never emit diagnostics for any truncated header', function (): void {
    $headers = [
        "GIF89a" . pack('vvCCC', 16, 9, 0, 0, 0),
        'BM' . pack('VvvV', 26, 0, 0, 26) . pack('Vvvvv', 12, 16, 9, 1, 24),
        'BM' . pack('VvvV', 54, 0, 0, 54) . pack('VVVvv', 40, 16, 9, 1, 24),
        webpHeaderFixture('VP8L', "\x2f" . pack('V', 0), 100),
        webpHeaderFixture('VP8 ', "\x10\0\0\x9d\x01\x2a" . pack('v2', 16, 9), 100),
        webpHeaderFixture('VP8X', "\0\0\0\0\x0f\0\0\x08\0\0"),
    ];
    $reader = new NativeImageMetadataReader();
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        foreach ($headers as $header) {
            for ($length = 0; $length < strlen($header); ++$length) {
                Assert::assertNull($reader->read(substr($header, 0, $length)), bin2hex($header) . ':' . $length);
            }
            Assert::assertInstanceOf(ImageMetadata::class, $reader->read($header));
        }
    } finally {
        restore_error_handler();
    }
});

test('WebP extended canvas area is checked exactly at the unsigned 32-bit boundary', function (): void {
    $u24 = static fn (int $value): string => substr(pack('V', $value), 0, 3);
    $header = static fn (int $width, int $height): string => webpHeaderFixture(
        'VP8X', "\0\0\0\0" . $u24($width - 1) . $u24($height - 1),
    );
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($header(65535, 65537));
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([65535, 65537], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertNull($reader->read($header(65536, 65536)));
});

test('fixed formats stop reading after the probe rather than touching unrelated payload', function (string $header, string $mime, int $width, int $height): void {
    $bytes = str_pad($header, 33, 'x');
    $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(14);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(14);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(33)->willReturn($bytes);
    $stream->expects($this->never())->method('close');
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame($mime, $value->mimeType->value);
    Assert::assertSame([$width, $height], [$value->dimensions->width, $value->dimensions->height]);

    $path = tempnam(sys_get_temp_dir(), 'fixed-meta-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(1033, file_put_contents($path, $bytes . str_repeat('x', 1000)));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([
    ["GIF89a" . pack('vvCCC', 16, 9, 0, 0, 0), 'image/gif', 16, 9],
    ['BM' . pack('VvvV', 26, 0, 0, 26) . pack('Vvvvv', 12, 16, 9, 1, 24), 'image/bmp', 16, 9],
    [webpHeaderFixture('VP8L', "\x2f" . pack('V', 15 | (8 << 14)), 100), 'image/webp', 16, 9],
]);


test('VP8 first partition is bounded by the declared payload, not the available probe', function (): void {
    // A profile-3 visible key frame declaring a 90-byte first partition.
    $tag = substr(pack('V', (90 << 5) | 0x16), 0, 3);
    $payload = $tag . "\x9d\x01\x2a" . pack('v2', 16, 9);
    $reader = new NativeImageMetadataReader();

    $valid = $reader->read(webpHeaderFixture('VP8 ', $payload, 100));
    Assert::assertInstanceOf(ImageMetadata::class, $valid);
    Assert::assertSame([16, 9], [$valid->dimensions->width, $valid->dimensions->height]);
    Assert::assertNull($reader->read(webpHeaderFixture('VP8 ', $payload, 99)));
});


test('BMP rejects contradictory plane counts and pixel offsets across all sources', function (int $header, int $planes, int $pixelOffset): void {
    $fileHeader = 'BM' . pack('VvvV', 100, 0, 0, $pixelOffset);
    $dib = $header === 12
        ? pack('Vvvvv', $header, 16, 9, $planes, 24)
        : pack('VVVvv', $header, 16, 9, $planes, 24);
    $bytes = $fileHeader . $dib;
    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(3, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'bmp-structure-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertNull($reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([
    'core zero planes' => [12, 0, 26],
    'core two planes' => [12, 2, 26],
    'Windows zero planes' => [40, 0, 54],
    'Windows two planes' => [40, 2, 54],
    'OS/2 two planes' => [64, 2, 78],
    'core pixel data overlaps header' => [12, 1, 25],
    'Windows pixel data overlaps header' => [40, 1, 53],
    'OS/2 pixel data overlaps header' => [64, 1, 77],
    'pixel data starts in file header' => [40, 1, 10],
]);

test('BMP core bit count is not interpreted as a Windows info-header depth', function (int $depth, ?int $expected): void {
    $bytes = 'BM' . pack('VvvV', 100, 0, 0, 26)
        . pack('Vvvvv', 12, 16, 9, 1, $depth);
    $value = (new NativeImageMetadataReader())->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9, $expected], [$value->dimensions->width, $value->dimensions->height, $value->bitsPerPixel]);
})->with([[1, 1], [2, 2], [4, 4], [8, 8], [16, null], [24, 24], [32, null]]);


test('BMP bit count is reported only when supported by the compression field', function (int $header, int $depth, int $compression, ?int $expected): void {
    $maskBytes = $header === 40 ? match ($compression) {
        3 => 12,
        6 => 16,
        default => 0,
    } : 0;
    $bytes = 'BM' . pack('VvvV', 100, 0, 0, 14 + $header + $maskBytes)
        . pack('VVVvvV', $header, 16, 9, 1, $depth, $compression);
    Assert::assertSame(34, strlen($bytes));
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9, $expected], [$value->dimensions->width, $value->dimensions->height, $value->bitsPerPixel]);
    $stream = Utils::streamFor($bytes . str_repeat('x', 64));
    $stream->seek(6);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(6, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'bmp-bitcount-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
    // A header budget may contain the dimensions but not the complete
    // compression field. This must not invent a bit count.
    $partial = (new NativeImageMetadataReader(33))->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $partial);
    Assert::assertEquals($value->dimensions, $partial->dimensions);
    Assert::assertNull($partial->bitsPerPixel);
})->with([
    'uncompressed' => [40, 24, 0, 24],
    'RLE8' => [40, 8, 1, 8],
    'contradictory RLE8' => [40, 4, 1, null],
    'RLE4' => [40, 4, 2, 4],
    'contradictory RLE4' => [40, 8, 2, null],
    'bitfields' => [40, 16, 3, 16],
    'invalid bitfields' => [40, 24, 3, null],
    'embedded JPEG' => [40, 24, 4, null],
    'embedded PNG' => [40, 24, 5, null],
    'alpha bitfields' => [56, 32, 6, 32],
    'unknown compression' => [40, 24, 0x12345678, null],
    'OS/2 Huffman' => [64, 1, 3, 1],
    'OS/2 RLE24' => [64, 24, 4, 24],
]);

test('BMP completes the compression field without reading the pixel payload', function (): void {
    $bytes = 'BM' . pack('VvvV', 100, 0, 0, 54) . pack('VVVvvV', 40, 16, 9, 1, 24, 0);
    $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(6);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(6);
    $stream->method('eof')->willReturn(false);
    $position = 0;
    $requests = [];
    $stream->expects($this->exactly(2))->method('read')->willReturnCallback(static function (int $length) use ($bytes, &$position, &$requests): string {
        $requests[] = $length;
        $chunk = substr($bytes, $position, $length);
        $position += strlen($chunk);
        return $chunk;
    });
    $value = (new NativeImageMetadataReader())->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame(24, $value->bitsPerPixel);
    Assert::assertSame([33, 1], $requests);
});


test('Windows BMP rejects a negative height with known bottom-up-only compression', function (int $depth, int $compression): void {
    $bytes = 'BM' . pack('VvvV', 100, 0, 0, 54)
        . pack('VVVvvV', 40, 16, -9, 1, $depth, $compression);
    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    // If the budget excludes the compression field, the dimensions alone
    // are available, but a bit count cannot be asserted.
    $partial = (new NativeImageMetadataReader(33))->read($bytes);
    Assert::assertSame(9, $partial?->dimensions->height);
    Assert::assertNull($partial?->bitsPerPixel);
})->with([[8, 1], [4, 2], [0, 4], [0, 5]]);


test('WebP treats RIFF and chunk extents as unsigned without requiring the payload', function (
    int $riffLow,
    int $riffHigh,
    int $chunkLow,
    int $chunkHigh,
    bool $valid,
): void {
    // Pack halves rather than overflowing a native signed integer; the
    // declared lengths are intentionally larger than the available header.
    $bytes = 'RIFF' . pack('v2', $riffLow, $riffHigh) . 'WEBPVP8L'
        . pack('v2', $chunkLow, $chunkHigh) . "\x2f" . pack('V', 15 | (8 << 14));
    $reader = new NativeImageMetadataReader(25);
    $value = $reader->read($bytes);
    if ($valid) {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    } else {
        Assert::assertNull($value);
    }
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
})->with([
    'last even signed extent' => [0xfffe, 0x7fff, 0xfff2, 0x7fff, true],
    'first unsigned high-bit extent' => [0, 0x8000, 0xfff4, 0x7fff, true],
    'unsigned chunk' => [12, 0x8000, 0, 0x8000, true],
    'odd unsigned chunk and padding' => [14, 0x8000, 1, 0x8000, true],
    'odd unsigned chunk without space' => [12, 0x8000, 1, 0x8000, false],
    'unsigned chunk exceeds envelope' => [12, 0x8000, 2, 0x8000, false],
    'maximum RIFF extent' => [0xfff6, 0xffff, 0xffea, 0xffff, true],
    'above maximum RIFF extent' => [0xfff8, 0xffff, 0xffea, 0xffff, false],
    'odd RIFF extent' => [0xfff5, 0xffff, 5, 0, false],
]);

test('BMP does not interpret a high-bit unsigned pixel offset as negative', function (): void {
    // Header data only: dimensions are known even when the pixel data is
    // declared to be far beyond the bounded inspection prefix.
    $bytes = 'BM' . pack('v2vvv2', 64, 0x8000, 0, 0, 0, 0x8000)
        . pack('VVVvvV', 40, 16, 9, 1, 24, 0);
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9, 24], [$value->dimensions->width, $value->dimensions->height, $value->bitsPerPixel]);
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
});


test('Windows BMP rejects offsets overlapping mandatory external color masks without reading them', function (int $compression, int $depth, int $minimum): void {
    $make = static fn (int $offset): string => 'BM' . pack('VvvV', 100, 0, 0, $offset)
        . pack('VVVvvV', 40, 16, 9, 1, $depth, $compression);
    foreach ([$minimum - 1, $minimum, $minimum + 1] as $offset) {
        $bytes = $make($offset);
        $reader = new NativeImageMetadataReader(34);
        $value = $reader->read($bytes);
        if ($offset < $minimum) {
            Assert::assertNull($value);
        } else {
            Assert::assertInstanceOf(ImageMetadata::class, $value);
            Assert::assertSame($depth, $value->bitsPerPixel);
        }
        $stream = Utils::streamFor($bytes);
        $stream->seek(3);
        Assert::assertEquals($value, $reader->read($stream));
        Assert::assertSame(3, $stream->tell());
        $path = tempnam(sys_get_temp_dir(), 'bmp-masks-');
        Assert::assertIsString($path);
        try {
            Assert::assertSame(34, file_put_contents($path, $bytes));
            Assert::assertEquals($value, $reader->readFile($path));
        } finally {
            unlink($path);
        }
        $partial = (new NativeImageMetadataReader(33))->read($bytes);
        Assert::assertInstanceOf(ImageMetadata::class, $partial);
        Assert::assertNull($partial->bitsPerPixel);
    }
})->with([[3, 16, 66], [3, 32, 66], [6, 32, 70]]);

test('WebP rejects a declared remainder too short for another RIFF chunk', function (int $payloadSize, int $remainder, bool $valid): void {
    $payload = "\x2f" . pack('V', 15 | (8 << 14));
    $size = 12 + $payloadSize + ($payloadSize & 1) + $remainder;
    $bytes = webpHeaderFixture('VP8L', $payload, $payloadSize, $size);
    $reader = new NativeImageMetadataReader(25);
    $value = $reader->read($bytes);
    if ($valid) {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    } else {
        Assert::assertNull($value);
    }
    $stream = Utils::streamFor($bytes . 'unrelated bytes');
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
})->with([
    [5, 0, true], [5, 2, false], [5, 4, false], [5, 6, false], [5, 8, true],
    [6, 0, true], [6, 2, false], [6, 4, false], [6, 6, false], [6, 8, true],
]);
