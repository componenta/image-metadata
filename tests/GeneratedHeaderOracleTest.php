<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Internal\JpegFrameHeader;
use Componenta\Image\Metadata\ImageMetadata;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Independent header construction supplies the expected values, rather
 * than using the reader itself as the oracle. The seeded generator makes
 * failures reproducible and does not change PHP's global random state.
 */
test('generated JPEG frames preserve exact values and budget boundaries across staged acquisition', function (): void {
    $random = new Randomizer(new Mt19937(293831));
    $markers = [0xc0, 0xc1, 0xc2, 0xc3, 0xc9, 0xca, 0xcb];

    for ($case = 0; $case < 128; ++$case) {
        $marker = $markers[$case % count($markers)];
        $lossless = $marker === 0xc3 || $marker === 0xcb;
        $channels = $random->getInt(1, in_array($marker, [0xc2, 0xca], true) ? 4 : 16);
        $depth = $marker === 0xc0 ? 8 : ($lossless ? $random->getInt(2, 16) : [8, 12][$random->getInt(0, 1)]);
        $width = $random->getInt(1, 65535);
        $height = $random->getInt(1, 65535);
        $bytes = "\xff\xd8";
        for ($i = 0, $count = $random->getInt(0, 16); $i < $count; ++$i) {
            $payload = $random->getBytes($random->getInt(1, 512));
            $bytes .= str_repeat("\xff", $random->getInt(1, 8)) . "\xfe"
                . pack('n', strlen($payload) + 2) . $payload;
            if ($random->getInt(0, 3) === 0) {
                $bytes .= "\xff\x01";
            }
        }
        $bytes .= str_repeat("\xff", $random->getInt(1, 12)) . chr($marker)
            . pack('nCnnC', 8 + 3 * $channels, $depth, $height, $width, $channels);
        for ($i = 0; $i < $channels; ++$i) {
            $bytes .= chr($i) . chr(($random->getInt(1, 4) << 4) | $random->getInt(1, 4))
                . chr($lossless ? 0 : $random->getInt(0, 3));
        }
        $required = strlen($bytes);
        $bytes .= $random->getBytes(300);

        foreach ([$required - 1, $required, $required + 1, strlen($bytes)] as $budget) {
            $reader = new NativeImageMetadataReader($budget);
            $actual = $reader->read($bytes);
            $expected = $budget < $required ? null : [$width, $height, $depth, $channels];
            Assert::assertSame($expected, generatedJpegValues($actual), "JPEG case $case, budget $budget");
            $stream = Utils::streamFor($bytes);
            $stream->seek(3);
            Assert::assertEquals($actual, $reader->read($stream));
            Assert::assertSame(3, $stream->tell());
        }

        // Staged decisions must make strict progress and remain within the
        // budget even for mutated marker fields and incomplete segments.
        for ($i = 0; $i < 3; ++$i) {
            $position = $random->getInt(2, strlen($bytes) - 1);
            $bytes[$position] = chr(ord($bytes[$position]) ^ (1 << $random->getInt(0, 7)));
        }
        $budget = $random->getInt(3, strlen($bytes));
        $offset = 2;
        $extent = min(33, $budget);
        do {
            $result = JpegFrameHeader::probe(substr($bytes, 0, $extent), $offset, $budget);
            if (is_int($result)) {
                Assert::assertGreaterThan($extent, $result);
                Assert::assertLessThanOrEqual($budget, $result);
                $extent = $result;
            }
        } while (is_int($result));
        Assert::assertEquals(JpegFrameHeader::read($bytes, $budget), $result);
    }
});

function generatedJpegValues(?ImageMetadata $metadata): ?array
{
    return $metadata === null ? null : [
        $metadata->dimensions->width, $metadata->dimensions->height,
        $metadata->bitDepth, $metadata->channels,
    ];
}

test('generated fixed raster headers preserve independent dimension and encoding oracles', function (): void {
    $random = new Randomizer(new Mt19937(186431));
    $reader = new NativeImageMetadataReader();
    $pngModes = [
        [0, 1, 1], [0, 16, 1], [2, 8, 3], [3, 4, null],
        [4, 16, 2], [6, 8, 4],
    ];

    $riff = static fn (string $type, string $payload): string => 'RIFF'
        . pack('V', 12 + strlen($payload) + (strlen($payload) & 1))
        . 'WEBP' . $type . pack('V', strlen($payload)) . $payload;
    $u24 = static fn (int $value): string => substr(pack('V', $value), 0, 3);
    $path = tempnam(sys_get_temp_dir(), 'generated-raster-');
    Assert::assertIsString($path);

    try {
        for ($case = 0; $case < 64; ++$case) {
            $width = $random->getInt(1, 65535);
            $height = $random->getInt(1, 65535);
            [$color, $depth, $channels] = $pngModes[$case % count($pngModes)];
            $chunk = 'IHDR' . pack('NNCCCCC', $width, $height, $depth, $color, 0, 0, $case & 1);
            $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $chunk . pack('N', crc32($chunk));
            $gif = ($case & 1 ? 'GIF87a' : 'GIF89a') . pack('vvCCC', $width, $height, 0, 0, 0);
            $bpp = [1, 4, 8, 16, 24, 32][$case % 6];
            $bmp = 'BM' . pack('VvvV', 54, 0, 0, 54)
                . pack('VVVvvV', 40, $width, $case & 1 ? -$height : $height, 1, $bpp, 0);
            $lw = $random->getInt(1, 16384);
            $lh = $random->getInt(1, 16384);
            $lossless = $riff('VP8L', "\x2f" . pack('V', ($lw - 1) | (($lh - 1) << 14) | (($case & 1) << 28)));
            $vw = $random->getInt(1, 16383);
            $vh = $random->getInt(1, 16383);
            $lossy = $riff('VP8 ', chr(0x10 | (($case % 4) << 1)) . "\0\0\x9d\x01\x2a"
                . pack('vv', $vw | (($case % 4) << 14), $vh | ((($case + 1) % 4) << 14)));
            $extended = $riff('VP8X', $random->getBytes(4) . $u24($width - 1) . $u24($height - 1));

            foreach ([
                [$png, 'image/png', $width, $height, $depth, $channels, null, 33],
                [$gif, 'image/gif', $width, $height, null, null, null, 13],
                [$bmp, 'image/bmp', $width, $height, null, null, $bpp, 34],
                [$lossless, 'image/webp', $lw, $lh, null, null, null, 25],
                [$lossy, 'image/webp', $vw, $vh, null, null, null, 30],
                [$extended, 'image/webp', $width, $height, null, null, null, 30],
            ] as [$header, $mime, $w, $h, $bits, $count, $pixelBits, $minimum]) {
                $metadata = $reader->read($header);
                Assert::assertInstanceOf(ImageMetadata::class, $metadata, "$mime case $case");
                Assert::assertSame([$mime, $w, $h, $bits, $count, $pixelBits], [
                    $metadata->mimeType->value, $metadata->dimensions->width, $metadata->dimensions->height,
                    $metadata->bitDepth, $metadata->channels, $metadata->bitsPerPixel,
                ]);
                $stream = Utils::streamFor($header . 'unrelated bytes');
                $stream->seek(3);
                Assert::assertEquals($metadata, $reader->read($stream));
                Assert::assertSame(3, $stream->tell());
                Assert::assertEquals($metadata, (new NativeImageMetadataReader($minimum))->read($header));
                // BMP dimensions alone require 30 bytes, its bit count
                // requires the complete 34-byte compression field.
                Assert::assertNull((new NativeImageMetadataReader($mime === 'image/bmp' ? 29 : $minimum - 1))->read($header));
                if ($case % 8 === 0) {
                    Assert::assertSame(strlen($header), file_put_contents($path, $header));
                    Assert::assertEquals($metadata, $reader->readFile($path));
                }
            }

            // Known-invalid mutations have independent negative oracles.
            $badCrc = substr_replace($png, chr(ord($png[32]) ^ 1), 32, 1);
            Assert::assertNull($reader->read($badCrc));
            Assert::assertNull($reader->read(substr_replace($gif, "\0\0", 6, 2)));
            Assert::assertNull($reader->read(substr_replace($bmp, "\0\0", 26, 2)));
            Assert::assertNull($reader->read(substr_replace($lossless, chr(ord($lossless[24]) | 0x20), 24, 1)));
        }
    } finally {
        unlink($path);
    }
});
