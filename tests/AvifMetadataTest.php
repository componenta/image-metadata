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


test('AVIF rejects multiple spatial extent associations for the primary item, regardless of order or essential bit', function (array $properties): void {
    $fixture = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixture['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $association = strpos($bytes, 'ipma');
    Assert::assertIsInt($association);
    Assert::assertSame("\x01\x02\x03", substr($bytes, $association + 15, 3));
    $bytes = substr_replace($bytes, pack('C*', ...$properties), $association + 15, 3);
    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'avif-conflict-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertNull($reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([[[1, 2, 4]], [[4, 2, 1]], [[0x81, 2, 0x84]], [[1, 2, 1]]]);

test('AVIF primary spatial extents guard supports 32-bit item IDs and 15-bit property indexes', function (bool $conflict): void {
    $fixture = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixture['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $pitm = strpos($bytes, 'pitm') - 4;
    $iprp = strpos($bytes, 'iprp') - 4;
    $ipma = strpos($bytes, 'ipma') - 4;
    $oldLength = unpack('Nsize', $bytes, $ipma)['size'];
    $entries = pack('NCnnn', 1, 3, 0x8001, 2, $conflict ? 0x8004 : 3)
        . pack('NCnnnn', 2, 4, 4, 2, 0x8005, 3)
        . pack('NCnnnn', 3, 4, 4, 2, 0x8005, 3);
    $association = 'ipma' . "\x01\0\0\x01" . pack('N', 3) . $entries;
    $replacement = pack('N', strlen($association) + 4) . $association;
    $delta = strlen($replacement) - $oldLength;
    $bytes = substr_replace($bytes, $replacement, $ipma, $oldLength);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $iprp)['size'] + $delta), $iprp, 4);
    $bytes = substr_replace($bytes, pack('N', 16) . "pitm\x01\0\0\0" . pack('N', 1), $pitm, 14);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + $delta + 2), $meta, 4);

    $value = (new NativeImageMetadataReader())->read($bytes);
    if ($conflict) {
        Assert::assertNull($value);
    } else {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([128, 64], [$value->dimensions->width, $value->dimensions->height]);
    }
})->with([false, true]);

test('AVIF rejects a contradictory primary association in a later ipma even if the native parser stops earlier', function (): void {
    $fixture = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixture['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $iprp = strpos($bytes, 'iprp') - 4;
    $ipma = strpos($bytes, 'ipma') - 4;
    $end = $ipma + unpack('Nsize', $bytes, $ipma)['size'];
    $extra = 'ipma' . "\0\0\0\0" . pack('NnCC', 1, 1, 1, 4);
    $extra = pack('N', strlen($extra) + 4) . $extra;
    $bytes = substr_replace($bytes, $extra, $end, 0);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $iprp)['size'] + strlen($extra)), $iprp, 4);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + strlen($extra)), $meta, 4);
    $reader = new NativeImageMetadataReader();
    Assert::assertNull($reader->read($bytes));

    // The full declared meta is outside the available prefix, but the
    // contradictory ipma entries are already present and must not be ignored.
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + 1000), $meta, 4);
    Assert::assertNull($reader->read($bytes));
});


test('AVIF rejects ambiguous primary identifiers or property index containers present after the native result', function (bool $primary): void {
    $fixture = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixture['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $iprp = strpos($bytes, 'iprp') - 4;
    $end = $iprp + unpack('Nsize', $bytes, $iprp)['size'];
    if ($primary) {
        $extra = pack('N', 14) . "pitm\0\0\0\0" . pack('n', 2);
    } else {
        $extra = pack('N', 8) . 'ipco';
        $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $iprp)['size'] + strlen($extra)), $iprp, 4);
    }
    $bytes = substr_replace($bytes, $extra, $end, 0);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + strlen($extra)), $meta, 4);

    $reader = new NativeImageMetadataReader();
    Assert::assertNull($reader->read($bytes));
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(3, $stream->tell());
})->with([true, false]);


test('AVIF rejects multiple item-property containers even when only one associates a primary extent', function (bool $before): void {
    $fixture = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixture['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $iprp = strpos($bytes, 'iprp') - 4;
    $end = $iprp + unpack('Nsize', $bytes, $iprp)['size'];

    // The extra iprp contains only an unassociated 64x64 extent, at local
    // property index one. PHP's native parser can confuse it with index one
    // in the original iprp (the 128x64 primary grid).
    $ispe = pack('N', 20) . "ispe\0\0\0\0" . pack('NN', 64, 64);
    $extra = pack('N', strlen($ispe) + 16) . 'iprp'
        . pack('N', strlen($ispe) + 8) . 'ipco' . $ispe;
    $bytes = substr_replace($bytes, $extra, $before ? $iprp : $end, 0);
    $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + strlen($extra)), $meta, 4);

    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'avif-iprp-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertNull($reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([true, false]);


test('high-bit AVIF association record counts cannot conceal conflicting primary dimensions', function (int $high, int $low): void {
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $ipma = strpos($bytes, 'ipma');
    Assert::assertIsInt($ipma);
    Assert::assertSame("\x01\x02\x03", substr($bytes, $ipma + 15, 3));
    $bytes = substr_replace($bytes, "\x04\x02\x01", $ipma + 15, 3);
    $bytes = substr_replace($bytes, pack('n2', $high, $low), $ipma + 8, 4);
    $reader = new NativeImageMetadataReader();
    Assert::assertNull($reader->read($bytes));
    $stream = Utils::streamFor($bytes);
    $stream->seek(3);
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(3, $stream->tell());
})->with([[0x8000, 0], [0xffff, 0xffff]]);


test('AVIF rejects malformed child boundaries after the native parser has obtained dimensions', function (string $container, string $tail): void {
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $offset = strpos($bytes, $container) - 4;
    $length = unpack('Nsize', $bytes, $offset)['size'];
    $bytes = substr_replace($bytes, $tail, $offset + $length, 0);
    $bytes = substr_replace($bytes, pack('N', $length + strlen($tail)), $offset, 4);
    if ($container !== 'meta') {
        $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $meta)['size'] + strlen($tail)), $meta, 4);
    }

    $reader = new NativeImageMetadataReader();
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertNull($reader->read($bytes));
    Assert::assertNull($reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'avif-child-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertNull($reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with(['meta', 'iprp'])->with([
    'short tail' => ['xxx'],
    'invalid size' => [pack('N', 4) . 'free'],
    'child crosses container end' => [pack('N', 100) . 'free'],
    'nested size zero' => [pack('N', 0) . 'free'],
]);

test('AVIF keeps native header-only behavior when a valid trailing box is only partially acquired', function (): void {
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $length = unpack('Nsize', $bytes, $meta)['size'];
    $end = $meta + $length;
    $tail = pack('N', 24) . 'free' . str_repeat('x', 16);
    $bytes = substr_replace($bytes, $tail, $end, 0);
    $bytes = substr_replace($bytes, pack('N', $length + strlen($tail)), $meta, 4);
    foreach ([$end, $end + 4, $end + 8, $end + 24] as $limit) {
        $reader = new NativeImageMetadataReader($limit);
        $value = $reader->read($bytes);
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([128, 64], [$value->dimensions->width, $value->dimensions->height]);
        $stream = Utils::streamFor($bytes);
        $stream->seek(3);
        Assert::assertEquals($value, $reader->read($stream));
        Assert::assertSame(3, $stream->tell());
    }
});


test('AVIF rejects impossible ipma counts even when the native parser reaches its internal property limit', function (int $entriesHigh, int $entriesLow, int $count, bool $valid): void {
    $fixtures = require __DIR__ . '/fixtures/avif-metadata.php';
    $bytes = base64_decode($fixtures['independent two-tile grid'][0], true);
    Assert::assertIsString($bytes);
    $meta = strpos($bytes, 'meta') - 4;
    $iprp = strpos($bytes, 'iprp') - 4;
    $ipma = strpos($bytes, 'ipma') - 4;
    $oldLength = unpack('Nsize', $bytes, $ipma)['size'];

    // Native libavifinfo can stop storing associations after 32 properties,
    // before detecting that the declared remainder cannot fit.
    $indexes = "\x01\x02\x03" . str_repeat("\x02", 29);
    $payload = "ipma\0\0\0\0" . pack('n2nC', $entriesHigh, $entriesLow, 1, $count) . $indexes;
    $replacement = pack('N', strlen($payload) + 4) . $payload;
    $delta = strlen($replacement) - $oldLength;
    $bytes = substr_replace($bytes, $replacement, $ipma, $oldLength);
    foreach ([$meta, $iprp] as $position) {
        $bytes = substr_replace($bytes, pack('N', unpack('Nsize', $bytes, $position)['size'] + $delta), $position, 4);
    }

    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    if ($valid) {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([128, 64], [$value->dimensions->width, $value->dimensions->height]);
    } else {
        Assert::assertNull($value);
    }
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
})->with([
    'one record of 32 associations fits' => [0, 1, 32, true],
    'property list exceeds declared box' => [0, 1, 255, false],
    'unsigned record count exceeds declared box' => [0xffff, 0xffff, 32, false],
    'remaining record headers cannot fit' => [0, 2, 32, false],
]);


test('valid AVIF with high primary item IDs reports exact dimensions when the native backend supports them', function (int $id): void {
    // Independently encoded 37x19 AVIF. All four item ID fields were
    // changed consistently and the decoded pixels were checked against
    // the original image with Pillow 12.3. No AV1 payload was modified.
    $bytes = base64_decode('AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAABAAAAAB5pbG9jAAAAAEQAAAEBAAAAAAEAAAETAAAAKwAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAQAAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAJQAAABMAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAABdpcG1hAAAAAAAAAAEBAAQBAoMEAAAAM21kYXQSAAoJGBUkk0QENBoQMhwUx4eGZQIIIJ5QAAAAx5O05wWGIlnM6bC7MMwc', true);
    Assert::assertIsString($bytes);
    foreach ([89, 107, 147, 260] as $position) {
        Assert::assertSame("\x01\x00", substr($bytes, $position, 2));
        $bytes = substr_replace($bytes, pack('n', $id), $position, 2);
    }

    // The native AVIF backend in current PHP versions stores item IDs
    // in eight bits. Do not lock future PHP versions into this limitation.
    $diagnostic = false;
    set_error_handler(static function () use (&$diagnostic): bool {
        $diagnostic = true;
        return true;
    }, E_WARNING | E_NOTICE);
    try {
        $native = getimagesizefromstring(substr($bytes, 0, 267));
    } finally {
        restore_error_handler();
    }

    $reader = new NativeImageMetadataReader();
    $value = $reader->read($bytes);
    if ($id === 255 || (!$diagnostic && $native !== false)) {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame('image/avif', $value->mimeType->value);
        Assert::assertSame([37, 19], [$value->dimensions->width, $value->dimensions->height]);
    } else {
        Assert::assertNull($value);
    }
    $stream = Utils::streamFor($bytes);
    $stream->seek(4);
    Assert::assertEquals($value, $reader->read($stream));
    Assert::assertSame(4, $stream->tell());
    $path = tempnam(sys_get_temp_dir(), 'avif-high-id-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertEquals($value, $reader->readFile($path));
    } finally {
        unlink($path);
    }
})->with([255, 256, 257, 65535]);
