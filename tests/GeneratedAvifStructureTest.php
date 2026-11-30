<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Internal\AvifFileType;
use Componenta\Image\Metadata\Internal\AvifMetadataPrefix;
use Componenta\Image\Metadata\Internal\AvifPrimaryExtentGuard;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Construct independent BMFF structures and expected conflict outcomes.
 * These are structural header oracles, not claims about AV1 decodability.
 */
test('generated AVIF structures distinguish conflicts, impossible lengths and valid incomplete prefixes', function (): void {
    $random = new Randomizer(new Mt19937(209871));
    $box = static fn (string $type, string $payload = '', bool $extended = false): string =>
        ($extended
            ? pack('N', 1) . $type . pack('NN', 0, 16 + strlen($payload))
            : pack('N', 8 + strlen($payload)) . $type) . $payload;
    $primary = static fn (int $id, int $version): string =>
        $box('pitm', chr($version) . "\0\0\0" . pack($version === 0 ? 'n' : 'N', $id));
    $spatial = static fn (int $w, int $h): string => $box('ispe', "\0\0\0\0" . pack('NN', $w, $h));
    $record = static fn (int $id, int $version, bool $wide, array $properties): string =>
        pack($version === 0 ? 'n' : 'N', $id) . chr(count($properties)) . pack($wide ? 'n*' : 'C*', ...$properties);

    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        for ($case = 0; $case < 128; ++$case) {
            $version = $random->getInt(0, 1);
            $wide = (bool) $random->getInt(0, 1);
            $essential = $wide ? 0x8000 : 0x80;
            $id = $random->getInt(1, $version === 0 ? 65534 : 0x7ffffffe);
            $ftyp = $box('ftyp', 'avif' . pack('N', 0) . ($case % 3 === 0 ? 'mif1' : ''), $case % 5 === 0);
            $padding = $box('free', $random->getBytes($random->getInt(1, 32)), $case % 3 === 0);
            $build = static fn (string $children): string => $ftyp . $box('meta', "\0\0\0\0" . $children, $case % 3 === 0);

            $n = $random->getInt(0, 5);
            $first = $n + 1;
            $second = $n + 3;
            $properties = str_repeat($box('free'), $n) . $spatial(128, 64) . $box('free') . $spatial(64, 64);
            $ipco = $box('ipco', $properties, $case % 7 === 0);
            $fullbox = chr($version) . "\0\0" . chr((int) $wide);
            $other = $record($id + 1, $version, $wide, [$second | $essential]);
            $own = $record($id, $version, $wide, [$first | $essential]);
            $ipma = $box('ipma', $fullbox . pack('N', 2) . ($case % 2 === 0 ? $other . $own : $own . $other));
            $iprp = $box('iprp', $ipco . $padding . $ipma, $case % 4 === 0);
            $pitm = $primary($id, $version);
            $children = $case % 2 === 0 ? $pitm . $padding . $iprp : $iprp . $padding . $pitm;
            $valid = $build($children . $padding);
            Assert::assertFalse(AvifPrimaryExtentGuard::rejects($valid), "Valid structure $case");

            foreach ([0, 8, strlen($ftyp), $random->getInt(0, strlen($valid)), strlen($valid) - 1] as $limit) {
                Assert::assertFalse(AvifPrimaryExtentGuard::rejects(substr($valid, 0, $limit)), "Valid prefix $case:$limit");
            }

            // The same declared property index denotes the primary extent
            // independently of the size encoding, ID width or child order.
            $conflict = $box('ipma', $fullbox . pack('N', 1) . $record($id, $version, $wide, [$first, $second | $essential]));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($pitm . $box('iprp', $ipco . $conflict))));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($children . $primary($id + 1, $version))));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($children . $iprp)));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($children . pack('N', 4) . 'free')));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($children . 'xyz')));

            $impossible = $box('ipma', $fullbox . pack('n2', 0xffff, 0xffff) . $own);
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($pitm . $box('iprp', $ipco . $impossible))));
            $oversizedList = $box('ipma', $fullbox . pack('N', 1) . pack($version === 0 ? 'n' : 'N', $id)
                . chr(255) . pack($wide ? 'n' : 'C', $first));
            Assert::assertTrue(AvifPrimaryExtentGuard::rejects($build($pitm . $box('iprp', $ipco . $oversizedList))));

            // Independently mutate bytes. No oracle is claimed for arbitrary
            // corrupted metadata; the operation must terminate without diagnostics.
            $mutated = $valid;
            for ($i = 0; $i < 4; ++$i) {
                $at = $random->getInt(0, strlen($mutated) - 1);
                $mutated[$at] = chr(ord($mutated[$at]) ^ (1 << $random->getInt(0, 7)));
            }
            AvifPrimaryExtentGuard::rejects(substr($mutated, 0, $random->getInt(0, strlen($mutated))));

            // Acquisition should reach exactly the complete metadata box
            // even when unrelated padding precedes it and the source is larger.
            $source = $ftyp . $padding . substr($valid, strlen($ftyp)) . $box('free', str_repeat('x', 300));
            $metaEnd = strlen($valid) + strlen($padding);
            $limit = strlen($source);
            $extent = max(33, strlen($ftyp));
            $offset = 0;
            $skipped = 0;
            Assert::assertTrue(AvifFileType::matches(substr($source, 0, $extent)));
            do {
                $next = AvifMetadataPrefix::next(substr($source, 0, $extent), $offset, $skipped, $limit);
                if (is_int($next)) {
                    Assert::assertGreaterThan($extent, $next);
                    Assert::assertLessThanOrEqual($metaEnd, $next);
                    $extent = $next;
                }
            } while (is_int($next));
            Assert::assertFalse($next);
            Assert::assertSame($metaEnd, $extent);
        }
    } finally {
        restore_error_handler();
    }
});
