<?php

declare(strict_types=1);

use Componenta\Mime\MimeType;
use Componenta\Image\Metadata\Dimensions;
use Componenta\Image\Metadata\ImageMetadata;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamPositionRestoreException;
use Componenta\Stdlib\Exception\StreamReadException;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\StreamInterface;

dataset('raster images', require __DIR__ . '/fixtures/raster-images.php');

test('bytes, files and positioned streams yield identical encoded metadata', function (string $base64, string $mime, ?int $depth, ?int $channels): void {
    $bytes = base64_decode($base64, true);
    Assert::assertIsString($bytes);
    $reader = new NativeImageMetadataReader();
    $metadata = $reader->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $metadata);
    Assert::assertTrue($metadata->mimeType->equals($mime));
    Assert::assertSame(16, $metadata->dimensions->width);
    Assert::assertSame(9, $metadata->dimensions->height);
    Assert::assertSame($depth, $metadata->bitDepth);
    Assert::assertSame($channels, $metadata->channels);
    Assert::assertNull($metadata->bitsPerPixel);

    $stream = Utils::streamFor($bytes);
    $stream->seek(5);
    Assert::assertEquals($metadata, $reader->read($stream));
    Assert::assertSame(5, $stream->tell());
    Assert::assertTrue($stream->isReadable());

    $path = tempnam(sys_get_temp_dir(), 'image-meta-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        Assert::assertEquals($metadata, $reader->readFile($path));
        Assert::assertNull($reader->read($path), 'A content string is never a path.');
    } finally {
        unlink($path);
    }
})->with('raster images');

test('BMP uses bits per pixel, not bits per color sample', function (): void {
    // 16x9 24-bit Windows BMP. The 48-byte rows need no padding.
    $bytes = require __DIR__ . '/fixtures/bmp.php';
    $metadata = (new NativeImageMetadataReader())->read($bytes);
    Assert::assertInstanceOf(ImageMetadata::class, $metadata);
    Assert::assertTrue($metadata->mimeType->equals('image/bmp'));
    Assert::assertSame([16, 9, 24, null, null], [
        $metadata->dimensions->width, $metadata->dimensions->height, $metadata->bitsPerPixel, $metadata->bitDepth, $metadata->channels,
    ]);
});

function pngHeader(int $width = 16, int $height = 9, int $bits = 8, int $colorType = 2): string
{
    $ihdr = 'IHDR' . pack('NNCCCCC', $width, $height, $bits, $colorType, 0, 0, 0);
    return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
}

test('PNG header sample depth and component semantics are explicit', function (): void {
    $reader = new NativeImageMetadataReader();
    foreach ([[1, 0, 1], [16, 2, 3], [4, 3, null], [8, 4, 2], [16, 6, 4]] as [$depth, $color, $channels]) {
        $metadata = $reader->read(pngHeader(bits: $depth, colorType: $color));
        Assert::assertInstanceOf(ImageMetadata::class, $metadata);
        Assert::assertSame($depth, $metadata->bitDepth);
        Assert::assertSame($channels, $metadata->channels);
    }
});

test('empty, unknown, unsupported and unusable headers are negative results', function (): void {
    $reader = new NativeImageMetadataReader();
    foreach (['', 'a.jpg', '<svg/>', "II*\x00", "CWS\x09ftypavif", 'GIF89a',
        "\x89PNG\r\n\x1a\n", pngHeader(0, 9), pngHeader(16, 0),
        pack('N', 1000) . 'ftypavif' . str_repeat("\0", 20),
        pack('N', 16) . 'ftypmif1avif', // avif is the minor version, not a brand.
    ] as $bytes) {
        $stream = Utils::streamFor($bytes);
        $stream->seek(min(2, strlen($bytes)));
        $position = $stream->tell();
        Assert::assertNull($reader->read($bytes));
        Assert::assertNull($reader->read($stream));
        Assert::assertSame($position, $stream->tell());
    }
});

test('header inspection never reads more than the budget', function (): void {
    $reader = new NativeImageMetadataReader(64);
    $bytes = pngHeader() . str_repeat('x', 1000);
    $position = 7;
    $read = 0;
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturnCallback(static function () use (&$position): int { return $position; });
    $stream->method('rewind')->willReturnCallback(static function () use (&$position): void { $position = 0; });
    $stream->method('seek')->willReturnCallback(static function (int $offset) use (&$position): void { $position = $offset; });
    $stream->method('eof')->willReturnCallback(static function () use (&$position, $bytes): bool { return $position >= strlen($bytes); });
    $stream->method('read')->willReturnCallback(static function (int $length) use ($bytes, &$position, &$read): string {
        $chunk = substr($bytes, $position, min($length, 3));
        $position += strlen($chunk);
        $read += strlen($chunk);
        return $chunk;
    });
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');

    Assert::assertEquals($reader->read($bytes), $reader->read($stream));
    // A PNG result needs exactly the complete IHDR, not the entire budget.
    Assert::assertSame(33, $read);
    Assert::assertSame(7, $position);
    Assert::assertNull((new NativeImageMetadataReader(8))->read($bytes));

    $path = tempnam(sys_get_temp_dir(), 'image-meta-');
    Assert::assertIsString($path);
    try {
        file_put_contents($path, $bytes);
        Assert::assertEquals($reader->read($bytes), $reader->readFile($path));
        Assert::assertNull((new NativeImageMetadataReader(8))->readFile($path));
    } finally {
        unlink($path);
    }
});

test('non-seekable streams are rejected without consuming caller content', function (): void {
    $underlying = Utils::streamFor(pngHeader());
    $stream = new NoSeekStream($underlying);
    try {
        (new NativeImageMetadataReader())->read($stream);
        Assert::fail('Expected stream positioning failure.');
    } catch (StreamExceptionInterface) {
        Assert::assertSame(0, $underlying->tell());
    }
});

test('a stream read failure propagates and restores the caller position', function (): void {
    $position = 9;
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturnCallback(static function () use (&$position): int { return $position; });
    $stream->method('rewind')->willReturnCallback(static function () use (&$position): void { $position = 0; });
    $stream->method('seek')->willReturnCallback(static function (int $offset) use (&$position): void { $position = $offset; });
    $stream->method('eof')->willReturn(false);
    $error = new RuntimeException('read failed');
    $stream->method('read')->willThrowException($error);
    try {
        (new NativeImageMetadataReader())->read($stream);
        Assert::fail('Expected stream failure.');
    } catch (StreamExceptionInterface $failure) {
        Assert::assertSame($error, $failure->getPrevious());
        Assert::assertSame(9, $position);
    }
});

test('file I/O failures are not reported as absent metadata', function (): void {
    $this->expectException(FileExceptionInterface::class);
    (new NativeImageMetadataReader())->readFile(sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(16)));
});

test('native AVIF success and rejection restore the caller error handler', function (): void {
    $fixtures = require __DIR__ . '/fixtures/raster-images.php';
    $avif = base64_decode($fixtures['AVIF'][0], true);
    Assert::assertIsString($avif);
    $invalid = pack('N', 16) . 'ftypavif' . pack('N', 0);
    $calls = 0;
    $caller = static function () use (&$calls): bool {
        ++$calls;
        return true;
    };
    set_error_handler($caller);
    try {
        $reader = new NativeImageMetadataReader();
        Assert::assertNull($reader->read($invalid));
        Assert::assertSame(16, $reader->read($avif)?->dimensions->width);
        Assert::assertSame(0, $calls);
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        Assert::assertSame($caller, $installed);
        trigger_error('test caller handler', E_USER_NOTICE);
        Assert::assertSame(1, $calls);
    } finally {
        restore_error_handler();
    }
});

test('native AVIF diagnostic or unexpected backend failure does not leak or corrupt the caller handler', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support unavailable.');
    }
    $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/avif-native-failure.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    Assert::assertIsResource($process);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    Assert::assertSame(0, proc_close($process), (string) $stderr);
    Assert::assertSame('', $stderr);
    Assert::assertSame("Native AVIF failure contract verified.\n", $stdout);
});

test('header budget must be positive', function (int $limit): void {
    $this->expectException(InvalidArgumentException::class);
    new NativeImageMetadataReader($limit);
})->with([0, -1]);

test('metadata rejects invalid value combinations', function (string $type, int $width, int $height, ?int $depth, ?int $channels, ?int $bpp): void {
    $this->expectException(InvalidArgumentException::class);
    new ImageMetadata(new MimeType($type), new Dimensions($width, $height), $depth, $channels, $bpp);
})->with([
    ['text/plain', 1, 1, null, null, null],
    ['image/png; x=1', 1, 1, null, null, null],
    ['image/png', 1, 1, 0, null, null],
    ['image/png', 1, 1, null, -1, null],
    ['image/bmp', 1, 1, null, null, 0],
]);


test('PNG rejects malformed IHDR fields rather than reporting misleading dimensions', function (): void {
    $reader = new NativeImageMetadataReader();
    $valid = pngHeader();
    $header = static function (int $width, int $height, int $depth, int $color, int $compression, int $filter, int $interlace): string {
        $chunk = 'IHDR' . pack('NNCCCCC', $width, $height, $depth, $color, $compression, $filter, $interlace);
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $chunk . pack('N', crc32($chunk));
    };
    foreach ([
        substr($valid, 0, 32),
        substr_replace($valid, pack('N', 12), 8, 4),
        substr_replace($valid, 'IDAT', 12, 4),
        substr_replace($valid, chr(ord($valid[32]) ^ 1), 32, 1),
        // Set the high bit for pack('N') without a float literal on 32-bit PHP.
        $header(1 << 31, 9, 8, 2, 0, 0, 0),
        $header(16, 1 << 31, 8, 2, 0, 0, 0),
        $header(16, 9, 3, 2, 0, 0, 0),
        $header(16, 9, 8, 5, 0, 0, 0),
        $header(16, 9, 8, 2, 1, 0, 0),
        $header(16, 9, 8, 2, 0, 1, 0),
        $header(16, 9, 8, 2, 0, 0, 2),
    ] as $invalid) {
        expect($reader->read($invalid))->toBeNull();
    }

    // Header recognition is deliberately independent of IDAT/full image validity.
    $largest = $reader->read($header(0x7fffffff, 1, 16, 6, 0, 0, 1));
    expect($largest?->dimensions->width)->toBe(0x7fffffff)
        ->and($largest?->dimensions->height)->toBe(1)
        ->and($largest?->bitDepth)->toBe(16)
        ->and($largest?->channels)->toBe(4);
    expect((new NativeImageMetadataReader(32))->read($valid))->toBeNull();
    expect((new NativeImageMetadataReader(33))->read($valid)?->dimensions->width)->toBe(16);
});

test('Windows BMP negative width is not interpreted as an unsigned raster size', function (): void {
    $reader = new NativeImageMetadataReader();
    $bmp = static fn (int $width, int $height, int $depth): string => 'BM'
        . pack('VvvV', 54, 0, 0, 54)
        . pack('VVVvvVVVVVV', 40, $width, $height, 1, $depth, 0, 0, 0, 0, 0, 0);

    expect($reader->read($bmp(-16, 9, 24)))->toBeNull();
    $topDown = $reader->read($bmp(16, -9, 24));
    expect($topDown?->dimensions->width)->toBe(16)
        ->and($topDown?->dimensions->height)->toBe(9)
        ->and($topDown?->bitsPerPixel)->toBe(24);
    expect($reader->read($bmp(16, 9, 65535))?->bitsPerPixel)->toBeNull();
});

test('repeated reads of different dimensions and formats do not reuse source metadata', function (): void {
    $reader = new NativeImageMetadataReader();
    $first = $reader->read(pngHeader(16, 9, 8, 2));
    $second = $reader->read(pngHeader(3, 4, 16, 6));
    expect($first?->dimensions->width)->toBe(16)
        ->and($first?->dimensions->height)->toBe(9)
        ->and($first?->channels)->toBe(3)
        ->and($second?->dimensions->width)->toBe(3)
        ->and($second?->dimensions->height)->toBe(4)
        ->and($second?->bitDepth)->toBe(16)
        ->and($second?->channels)->toBe(4);
    expect($reader->read(pngHeader(0, 1)))->toBeNull();
    expect($reader->read(pngHeader(16, 9, 8, 2)))->toEqual($first);
});

test('JPEG with unexpected marker bytes is rejected even when the native parser recovers', function (): void {
    // A legal SOF0 describes a 16x9 three-component raster; four unexpected
    // bytes between APP0 and SOF0 produce a recoverable native JPEG warning.
    $sof = "\xff\xc0\x00\x11\x08\x00\x09\x00\x10\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
    $valid = "\xff\xd8\xff\xe0\x00\x02" . $sof;
    $invalid = "\xff\xd8\xff\xe0\x00\x02junk" . $sof;
    $reader = new NativeImageMetadataReader();

    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];
        return true;
    }, E_WARNING | E_NOTICE);
    try {
        $native = getimagesizefromstring($invalid);
        Assert::assertIsArray($native);
        Assert::assertSame([16, 9], [$native[0], $native[1]]);
        Assert::assertNotEmpty($warnings);
    } finally {
        restore_error_handler();
    }

    // A handler returning false delegates to PHP's default diagnostic output.
    // Capture that output too, not just calls to the application's handler.
    $display = ini_set('display_errors', '1');
    $log = ini_set('log_errors', '0');
    $reporting = error_reporting(E_ALL);
    $caller = static function (): never {
        throw new LogicException('Native image diagnostics escaped the reader.');
    };
    set_error_handler($caller);
    ob_start();
    try {
        Assert::assertSame(16, $reader->read($valid)?->dimensions->width);
        Assert::assertNull($reader->read($invalid));
        Assert::assertSame('', ob_get_contents());
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        Assert::assertSame($caller, $installed);
        Assert::assertSame(9, $reader->read($valid)?->dimensions->height);
    } finally {
        ob_end_clean();
        restore_error_handler();
        error_reporting($reporting);
        if ($display !== false) {
            ini_set('display_errors', $display);
        }
        if ($log !== false) {
            ini_set('log_errors', $log);
        }
    }
});

test('unavailable native backend is distinct from unsupported input', function (string $disabled): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support unavailable.');
    }

    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=' . $disabled, __DIR__ . '/fixtures/disabled-native.php', $disabled],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    Assert::assertSame(0, proc_close($process), (string) $stderr);
    Assert::assertSame('', $stderr);
    Assert::assertSame("Native failure distinguished from unavailable metadata.\n", $stdout);
})->with(['getimagesizefromstring', 'set_error_handler', 'restore_error_handler']);

test('large PNG strings preserve header validation and exact inspection-budget boundaries', function (): void {
    $header = pngHeader(2048, 1536, 16, 6);
    // Content following IHDR is irrelevant to this header-only contract.
    $tail = str_repeat('payload', 160000);
    $damaged = substr_replace($header, chr(ord($header[32]) ^ 1), 32, 1);
    $unsupported = substr_replace($header, 'IDAT', 12, 4);

    foreach ([32, 33, 64, 4096, 1048576] as $budget) {
        $reader = new NativeImageMetadataReader($budget);
        $metadata = $reader->read($header . $tail);
        if ($budget === 32) {
            Assert::assertNull($metadata);
        } else {
            Assert::assertInstanceOf(ImageMetadata::class, $metadata);
            Assert::assertSame('image/png', $metadata->mimeType->value);
            Assert::assertSame([2048, 1536, 16, 4], [
                $metadata->dimensions->width, $metadata->dimensions->height,
                $metadata->bitDepth, $metadata->channels,
            ]);
        }
        Assert::assertEquals($reader->read($header), $metadata);
        Assert::assertNull($reader->read($damaged . $tail));
        Assert::assertNull($reader->read($unsupported . $tail));
    }
});

test('large non-PNG strings retain the complete bounded prefix for late metadata', function (): void {
    $fixtures = require __DIR__ . '/fixtures/raster-images.php';
    $jpeg = base64_decode($fixtures['JPEG'][0], true);
    Assert::assertIsString($jpeg);
    $segment = "\xff\xef" . pack('n', 65535) . str_repeat('x', 65533);
    $source = substr($jpeg, 0, 2) . str_repeat($segment, 17) . substr($jpeg, 2);
    Assert::assertNull((new NativeImageMetadataReader())->read($source));

    $reader = new NativeImageMetadataReader(2 * 1048576);
    $large = $source . str_repeat('x', 1048576);
    $metadata = $reader->read($large);
    Assert::assertInstanceOf(ImageMetadata::class, $metadata);
    Assert::assertSame('image/jpeg', $metadata->mimeType->value);
    Assert::assertSame([16, 9], [$metadata->dimensions->width, $metadata->dimensions->height]);
    Assert::assertEquals($reader->read($source), $metadata);
});


test('fixed-size PNG headers use only necessary stream bytes and never read unrelated payload', function (bool $valid): void {
    $header = pngHeader(2048, 1536, 8, 2);
    if (!$valid) {
        $header = substr_replace($header, chr(ord($header[32]) ^ 1), 32, 1);
    }
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(123);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(123);
    $stream->method('eof')->willReturn(false);
    // A later read would fail. No unrelated payload may be touched.
    $stream->expects($this->once())->method('read')->with(33)->willReturn($header);
    $stream->expects($this->never())->method('close');
    $metadata = (new NativeImageMetadataReader())->read($stream);
    if ($valid) {
        Assert::assertInstanceOf(ImageMetadata::class, $metadata);
        Assert::assertSame('image/png', $metadata->mimeType->value);
        Assert::assertSame([2048, 1536, 8, 3], [
            $metadata->dimensions->width, $metadata->dimensions->height,
            $metadata->bitDepth, $metadata->channels,
        ]);
    } else {
        Assert::assertNull($metadata);
    }
})->with([true, false]);

test('JPEG continues reading the original stream within the shared budget', function (): void {
    $fixtures = require __DIR__ . '/fixtures/raster-images.php';
    $bytes = base64_decode($fixtures['JPEG'][0], true);
    Assert::assertIsString($bytes);
    $stream = Utils::streamFor($bytes);
    $stream->seek(13);
    $reader = new NativeImageMetadataReader();
    $metadata = $reader->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $metadata);
    Assert::assertSame([16, 9], [$metadata->dimensions->width, $metadata->dimensions->height]);
    Assert::assertEquals($reader->read($bytes), $metadata);
    Assert::assertSame(13, $stream->tell());
});

test('failure after the initial non-PNG probe is not mistaken for absent metadata', function (): void {
    $cause = new RuntimeException('Source failed after probe.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(4);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(4);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->exactly(2))->method('read')->willReturnCallback(static function (int $length) use ($cause): string {
        if ($length === 33) {
            return "\xff\xd8\xff\xe1" . pack('n', 100) . str_repeat("\0", 27);
        }
        throw $cause;
    });
    try {
        (new NativeImageMetadataReader())->read($stream);
        Assert::fail('An I/O error was swallowed.');
    } catch (StreamExceptionInterface $error) {
        Assert::assertSame($cause, $error->getPrevious());
    }
});


test('unsupported signatures do not acquire an unrelated large payload', function (string $probe): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(9);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(9);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(33)->willReturn(str_pad($probe, 33, 'x'));
    $stream->expects($this->never())->method('close');

    $reader = new NativeImageMetadataReader();
    Assert::assertNull($reader->read($stream));
    Assert::assertNull($reader->read(str_pad($probe, 1048577, 'x')));
})->with([
    ['unsupported text'],
    ["II*\0"], // TIFF is not in the reader's supported signature set.
    ["CWS\x09" . str_repeat("\0", 8)],
    ['RIFF' . pack('V', 1000) . 'WAVE'],
]);


test('complete or definitively rejected JPEG in the probe does not read the payload', function (bool $valid): void {
    $sof = "\xff\xc0\x00\x11\x08\x00\x09\x00\x10\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
    $probe = str_pad($valid ? "\xff\xd8" . $sof : "\xff\xd8\xff\x00", 33, 'x');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(7);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(7);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(33)->willReturn($probe);
    $value = (new NativeImageMetadataReader())->read($stream);
    if ($valid) {
        Assert::assertInstanceOf(ImageMetadata::class, $value);
        Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    } else {
        Assert::assertNull($value);
    }
})->with([true, false]);

test('JPEG reads a known late SOF extent without acquiring its pixel payload', function (): void {
    $sof = "\xff\xc0\x00\x11\x08\x00\x09\x00\x10\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
    // SOF begins at offset 30, so the initial probe contains the marker
    // and only the first length byte. Its complete length is then known.
    $bytes = "\xff\xd8\xff\xe1" . pack('n', 26) . str_repeat('x', 24) . $sof;
    Assert::assertSame(49, strlen($bytes));
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(5);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(5);
    $stream->method('eof')->willReturn(false);
    $requests = [];
    $position = 0;
    $stream->expects($this->exactly(3))->method('read')->willReturnCallback(static function (int $length) use (&$position, &$requests, $bytes): string {
        $requests[] = $length;
        Assert::assertLessThanOrEqual(strlen($bytes), $position + $length);
        $chunk = substr($bytes, $position, $length);
        $position += strlen($chunk);
        return $chunk;
    });
    $reader = new NativeImageMetadataReader();
    $value = $reader->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertEquals($reader->read($bytes), $value);
    Assert::assertSame([33, 1, 15], $requests);
});

test('unsupported or impossible ftyp stops without reading an unrelated container payload', function (string $bytes, int $budget, array $requests): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(6);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(6);
    $stream->method('eof')->willReturn(false);
    $position = 0;
    $actual = [];
    $stream->expects($this->exactly(count($requests)))->method('read')->willReturnCallback(static function (int $length) use ($bytes, &$actual, &$position): string {
        $actual[] = $length;
        $chunk = substr($bytes, $position, $length);
        $position += strlen($chunk);
        return $chunk;
    });
    $reader = new NativeImageMetadataReader($budget);
    Assert::assertNull($reader->read($stream));
    Assert::assertNull($reader->read($bytes));
    Assert::assertSame($requests, $actual);
})->with([
    'complete MP4 ftyp' => [pack('N', 20) . 'ftypisom' . pack('N', 0) . 'mp42' . str_repeat('x', 100), 1024, [33]],
    'long MP4 ftyp' => [pack('N', 48) . 'ftypisom' . pack('N', 0) . str_repeat('mp42', 8) . str_repeat('x', 100), 1024, [33, 15]],
    'declared box exceeds budget' => [pack('N', 2048) . 'ftypavif' . str_repeat('x', 100), 1024, [33]],
    'invalid size' => [pack('N', 18) . 'ftypavif' . str_repeat('x', 100), 1024, [33]],
    'SWF masquerade' => ["CWS\x09ftypavif" . str_repeat('x', 100), 1024, [33]],
]);


test('JPEG refuses impossible segment extents and frame lengths without another source read', function (int $marker, int $length, int $budget): void {
    $probe = str_pad("\xff\xd8\xff" . chr($marker) . pack('n', $length), 33, 'x');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(7);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(7);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(33)->willReturn($probe);
    $stream->expects($this->never())->method('close');

    $reader = new NativeImageMetadataReader($budget);
    Assert::assertNull($reader->read($stream));
    Assert::assertNull($reader->read($probe . str_repeat('x', $budget)));
})->with([
    'APP exceeds total budget' => [0xe1, 65535, 1024],
    'COM exceeds total budget' => [0xfe, 1021, 1024],
    'SOF exceeds budget' => [0xc0, 68, 64],
    'SOF exceeds possible component count' => [0xc0, 776, 1048576],
    'SOF length is not 8 plus 3*Nf' => [0xc1, 777, 1048576],
    'SOF length within maximum but incongruent' => [0xc1, 36, 1048576],
    'progressive SOF exceeds four components' => [0xc2, 23, 1048576],
    'arithmetic progressive SOF exceeds four components' => [0xca, 23, 1048576],
]);

test('many short JPEG segments are acquired in bounded read-ahead steps without losing the SOF', function (): void {
    $sof = "\xff\xc0\x00\x11\x08\x00\x09\x00\x10\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00";
    $header = "\xff\xd8" . str_repeat("\xff\xfe\x00\x03x", 2000) . $sof;
    $bytes = $header . str_repeat('x', 1024);
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(7);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(7);
    $position = 0;
    $calls = 0;
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willReturnCallback(static function (int $length) use ($bytes, &$position, &$calls): string {
        ++$calls;
        $chunk = substr($bytes, $position, $length);
        $position += strlen($chunk);
        return $chunk;
    });
    $reader = new NativeImageMetadataReader(strlen($bytes));
    $value = $reader->read($stream);
    Assert::assertInstanceOf(ImageMetadata::class, $value);
    Assert::assertSame([16, 9], [$value->dimensions->width, $value->dimensions->height]);
    Assert::assertEquals($reader->read($bytes), $value);
    Assert::assertGreaterThanOrEqual(strlen($header), $position);
    Assert::assertLessThanOrEqual(strlen($header) + 256, $position);
    Assert::assertLessThanOrEqual(43, $calls);
});


test('metadata inspection preserves both read and restoration failures without closing the caller stream', function (bool $readFails): void {
    $header = pngHeader();
    $readError = new RuntimeException('Source read failed.');
    $restoreError = new RuntimeException('Source position could not be restored.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(9);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(9)->willThrowException($restoreError);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $calls = 0;
    $stream->expects($this->exactly($readFails ? 2 : 1))->method('read')->willReturnCallback(
        static function (int $length) use ($header, $readFails, $readError, &$calls): string {
            ++$calls;
            if ($calls === 1) {
                Assert::assertSame(33, $length);
                return $readFails ? substr($header, 0, 8) : $header;
            }
            Assert::assertSame(25, $length);
            throw $readError;
        },
    );

    try {
        (new NativeImageMetadataReader())->read($stream);
        Assert::fail('Restoration failure must not be reported as metadata or null.');
    } catch (StreamPositionRestoreException $failure) {
        Assert::assertSame($restoreError, $failure->getPrevious());
        if ($readFails) {
            Assert::assertInstanceOf(StreamReadException::class, $failure->readFailure);
            Assert::assertSame($readError, $failure->readFailure->getPrevious());
        } else {
            Assert::assertNull($failure->readFailure);
        }
    }
})->with([false, true]);
