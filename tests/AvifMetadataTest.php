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


test('AVIF reads through a complete primary metadata box without acquiring its pixel payload', function (bool $extended, bool $precedingFree): void {
    $fixture = require __DIR__ . '/fixtures/raster-images.php';
    $bytes = base64_decode($fixture['AVIF'][0], true);
    Assert::assertIsString($bytes);
    $ftypSize = unpack('Nsize', $bytes)['size'];
    $metaSize = unpack('Nsize', $bytes, $ftypSize)['size'];
    Assert::assertSame('meta', substr($bytes, $ftypSize + 4, 4));

    // The following tests concern only header acquisition: item data offsets
    // are not used by the native metadata parser.
    $meta = substr($bytes, $ftypSize, $metaSize);
    if ($extended) {
        $meta = pack('N', 1) . 'meta' . pack('NN', 0, $metaSize + 8) . substr($meta, 8);
    }
    $free = $precedingFree ? pack('N', 61) . 'free' . str_repeat('x', 53) : '';
    $prefix = substr($bytes, 0, $ftypSize) . $free . $meta;
    $position = 0;
    $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(7);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(7);
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willReturnCallback(static function (int $length) use ($prefix, &$position): string {
        Assert::assertLessThanOrEqual(strlen($prefix), $position + $length, 'Unnecessary payload read.');
        $chunk = substr($prefix, $position, min($length, 11));
        $position += strlen($chunk);
        return $chunk;
    });

    $reader = new NativeImageMetadataReader();
    $value = $reader->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertSame(strlen($prefix), $position);
    Assert::assertEquals($value, $reader->read($prefix . str_repeat('x', 1048576)));

    $path = tempnam(sys_get_temp_dir(), 'avif-prefix-');
    Assert::assertIsString($path);
    try {
        $file = $prefix . pack('N', 108) . 'free' . str_repeat('x', 100);
        Assert::assertSame(strlen($file), file_put_contents($path, $file));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([false, true])->with([false, true]);

test('AVIF retains the native bounded-prefix result for ambiguous or incomplete top-level boxes', function (string $layout): void {
    $fixture = require __DIR__ . '/fixtures/raster-images.php';
    $bytes = base64_decode($fixture['AVIF'][0], true);
    Assert::assertIsString($bytes);
    $ftypSize = unpack('Nsize', $bytes)['size'];
    $metaSize = unpack('Nsize', $bytes, $ftypSize)['size'];
    $ftyp = substr($bytes, 0, $ftypSize);
    $meta = substr($bytes, $ftypSize, $metaSize);
    $bytes = match ($layout) {
        'zero-size meta' => $ftyp . pack('N', 0) . substr($meta, 4),
        'unsupported meta version' => $ftyp . pack('N', 12) . "meta\x01\0\0\0" . $meta,
        'oversized meta' => $ftyp . pack('N', 0x7fffffff) . substr($meta, 4),
        'oversized extended box' => $ftyp . pack('N', 1) . 'free' . pack('NN', 1, 0) . $meta,
        'invalid box size' => $ftyp . pack('N', 4) . 'free' . $meta,
        'many boxes' => $ftyp . str_repeat(pack('N', 8) . 'free', 129) . $meta,
    };
    foreach ([33, 40, 48, 256, 4096] as $limit) {
        $diagnostic = false;
        set_error_handler(static function () use (&$diagnostic): bool {
            $diagnostic = true;
            return true;
        }, E_WARNING | E_NOTICE);
        try {
            $native = getimagesizefromstring(substr($bytes, 0, $limit));
        } finally {
            restore_error_handler();
        }
        $expected = $diagnostic || $native === false || $native[0] < 1 || $native[1] < 1
            || $native['mime'] !== 'image/avif' ? null : [$native[0], $native[1]];
        $reader = new NativeImageMetadataReader($limit);
        $value = $reader->read($bytes);
        Assert::assertSame($expected, $value === null ? null : [$value->dimensions->width, $value->dimensions->height], $layout . ':' . $limit);
        $stream = Utils::streamFor($bytes);
        $stream->seek(3);
        Assert::assertEquals($value, $reader->read($stream));
        Assert::assertSame(3, $stream->tell());
    }
})->with(['zero-size meta', 'unsupported meta version', 'oversized meta', 'oversized extended box', 'invalid box size', 'many boxes']);


test('AVIF dimensions can be read from the complete metadata prefix of independent complex images', function (string $fixture, int $width, int $height): void {
    $bytes = base64_decode($fixture, true);
    Assert::assertIsString($bytes);
    $ftyp = unpack('Nsize', $bytes)['size'];
    // Extended leading file-type fixtures are checked elsewhere.
    if ($ftyp === 1) {
        $ftyp = unpack('Nsize', $bytes, 12)['size'];
    }
    Assert::assertSame('meta', substr($bytes, $ftyp + 4, 4));
    $meta = unpack('Nsize', $bytes, $ftyp)['size'];
    $length = $ftyp + $meta;
    $reader = new NativeImageMetadataReader($length);
    $value = $reader->read(substr($bytes, 0, $length));
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([$width, $height], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertEquals($value, $reader->read($bytes));
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(3, $stream->tell());
})->with(require __DIR__ . '/fixtures/avif-metadata.php');
