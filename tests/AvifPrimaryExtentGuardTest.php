<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Internal\AvifPrimaryExtentGuard;
use PHPUnit\Framework\Assert;

function extentGuardBox(string $type, string $payload = ''): string
{
    return pack('N', 8 + strlen($payload)) . $type . $payload;
}

function extentGuardFtyp(): string
{
    return extentGuardBox('ftyp', 'avif' . pack('N', 0));
}

function extentGuardPrimary(int $id = 1): string
{
    return extentGuardBox('pitm', "\0\0\0\0" . pack('n', $id));
}

function extentGuardMeta(string $children): string
{
    return extentGuardFtyp() . extentGuardBox('meta', "\0\0\0\0" . $children);
}

function extentGuardIspe(int $width = 16, int $height = 9): string
{
    return extentGuardBox('ispe', "\0\0\0\0" . pack('NN', $width, $height));
}

function extentGuardProperties(string $properties, string $associations): string
{
    return extentGuardBox('iprp', extentGuardBox('ipco', $properties) . $associations);
}

function extentGuardAssociation(int $id, array $indexes, int $declaredEntries = 1, ?int $declaredCount = null): string
{
    return extentGuardBox('ipma', "\0\0\0\0" . pack('NnC', $declaredEntries, $id, $declaredCount ?? count($indexes)) . pack('C*', ...$indexes));
}

test('the AVIF conflict guard does not invent an ambiguity from absent or unsupported structures', function (string $bytes): void {
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });
    try {
        Assert::assertFalse(AvifPrimaryExtentGuard::rejects($bytes));
    } finally {
        restore_error_handler();
    }
})->with([
    'no file-type box' => [''],
    'file type only' => [extentGuardFtyp()],
    'unsupported meta version' => [extentGuardFtyp() . extentGuardBox('meta', "\x01\0\0\0")],
    'truncated fullbox header' => [extentGuardFtyp() . extentGuardBox('meta', "\0\0")],
    'no primary' => [extentGuardMeta(extentGuardProperties(extentGuardIspe(), extentGuardAssociation(1, [1, 1])))],
    'unknown primary version' => [extentGuardMeta(extentGuardBox('pitm', "\x02\0\0\0" . pack('n', 1)) . extentGuardProperties(extentGuardIspe(), extentGuardAssociation(1, [1, 1])))],
    'incomplete primary ID' => [extentGuardMeta(extentGuardBox('pitm', "\x01\0\0\0" . pack('n', 1)) . extentGuardProperties(extentGuardIspe(), extentGuardAssociation(1, [1, 1])))],
    'no spatial property' => [extentGuardMeta(extentGuardPrimary() . extentGuardProperties(extentGuardBox('free'), extentGuardAssociation(1, [1, 1])))],
    'unknown association version' => [extentGuardMeta(extentGuardPrimary() . extentGuardProperties(extentGuardIspe(), extentGuardBox('ipma', "\x02\0\0\0" . pack('NnCCC', 1, 1, 2, 1, 1))))],
    'nonprimary associations do not determine primary dimensions' => [extentGuardMeta(extentGuardPrimary() . extentGuardProperties(extentGuardIspe() . extentGuardIspe(8, 8), extentGuardAssociation(2, [1, 2]) . extentGuardAssociation(1, [1])))],
]);

test('the conflict guard detects two available primary associations even when the remaining list is truncated', function (): void {
    $properties = extentGuardIspe() . extentGuardIspe(8, 8);
    $association = extentGuardAssociation(1, [1, 2, ...array_fill(0, 253, 0)]);
    $bytes = extentGuardMeta(extentGuardPrimary() . extentGuardProperties($properties, $association));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($bytes));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(substr($bytes, 0, -253)));

    // The declared box can hold all associations, but the acquired prefix
    // contains only the first one. No conflict has been established yet.
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(substr($bytes, 0, -254)));
});

test('the spatial property index uses the full representable 15-bit range', function (): void {
    // At most index 32767 can appear in a wide ipma association.
    $properties = extentGuardIspe() . str_repeat(extentGuardBox('free'), 32765)
        . extentGuardIspe(8, 8) . extentGuardIspe(4, 4);
    $association = extentGuardBox('ipma', "\0\0\0\x01" . pack('NnCnn', 1, 1, 2, 1, 0xffff));
    $bytes = extentGuardMeta(extentGuardPrimary() . extentGuardProperties($properties, $association));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($bytes));

    $association = extentGuardBox('ipma', "\0\0\0\x01" . pack('NnCnn', 1, 1, 2, 1, 0x8000));
    $bytes = extentGuardMeta(extentGuardPrimary() . extentGuardProperties($properties, $association));
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects($bytes));
});


test('separate item-property index spaces cannot establish unambiguous primary dimensions', function (bool $before): void {
    $original = extentGuardProperties(extentGuardIspe(128, 64), extentGuardAssociation(1, [1]));
    $extra = extentGuardProperties(extentGuardIspe(64, 64), '');
    $prefix = extentGuardPrimary();
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(extentGuardMeta($prefix . $original)));
    $bytes = extentGuardMeta($prefix . ($before ? $extra . $original : $original . $extra));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($bytes));
})->with([true, false]);


test('the primary identifier and item properties need not be encountered in a particular order by the conflict guard', function (bool $conflict): void {
    $properties = extentGuardProperties(
        extentGuardIspe(128, 64) . extentGuardIspe(64, 64),
        extentGuardAssociation(1, $conflict ? [1, 2] : [1]),
    );
    Assert::assertSame($conflict, AvifPrimaryExtentGuard::rejects(extentGuardMeta($properties . extentGuardPrimary())));
    Assert::assertSame($conflict, AvifPrimaryExtentGuard::rejects(extentGuardMeta(extentGuardPrimary() . $properties)));
})->with([true, false]);

test('the conflict guard checks later metadata without interpreting free-box payloads as properties', function (): void {
    $properties = extentGuardProperties(extentGuardIspe(), extentGuardAssociation(1, [1]));
    $padding = str_repeat(extentGuardBox('free'), 1024);
    $fake = extentGuardBox('free', extentGuardPrimary(2) . $properties);
    $children = extentGuardPrimary() . $padding . $fake . $properties . $padding;
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(extentGuardMeta($children)));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta($children . extentGuardPrimary(2))));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta($children . $properties)));
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(extentGuardMeta(extentGuardPrimary() . $padding)));
});


test('AVIF rejects unsigned association counts that cannot fit their declared box', function (int $high, int $low): void {
    // These counts cannot fit the declared box, independently of native
    // integer size or whether the available association list conflicts.
    $count = pack('n2', $high, $low);
    $properties = extentGuardIspe(128, 64) . extentGuardIspe(64, 64);
    $association = static fn (array $indexes): string => extentGuardBox(
        'ipma', "\0\0\0\0" . $count . pack('nC', 1, count($indexes)) . pack('C*', ...$indexes),
    );
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta(
        extentGuardPrimary() . extentGuardProperties($properties, $association([1, 2])),
    )));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta(
        extentGuardPrimary() . extentGuardProperties($properties, $association([1])),
    )));
})->with([[0x7fff, 0xffff], [0x8000, 0], [0xffff, 0xffff]]);

test('AVIF does not inspect bytes beyond the declared association record count', function (): void {
    $properties = extentGuardIspe(128, 64) . extentGuardIspe(64, 64);
    $extra = pack('nCC', 1, 1, 2);
    $association = extentGuardBox('ipma', "\0\0\0\0" . pack('NnCC', 1, 1, 1, 1) . $extra);
    $children = extentGuardPrimary() . extentGuardProperties($properties, $association);
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(extentGuardMeta($children)));

    $association = extentGuardBox('ipma', "\0\0\0\0" . pack('NnCC', 2, 1, 1, 1) . $extra);
    $children = extentGuardPrimary() . extentGuardProperties($properties, $association);
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta($children)));
});


test('AVIF rejects provably malformed child boundaries without interpreting unknown payloads', function (string $tail): void {
    $primary = extentGuardPrimary();
    $property = extentGuardIspe();
    $association = extentGuardAssociation(1, [1]);
    $properties = extentGuardProperties($property, $association);
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta($primary . $properties . $tail)));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta(
        $primary . extentGuardBox('iprp', extentGuardBox('ipco', $property) . $association . $tail),
    )));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects(extentGuardMeta(
        $primary . extentGuardProperties($property . $tail, $association),
    )));

    // Bytes in the payload of an unknown box are not child headers.
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects(extentGuardMeta(
        $primary . $properties . extentGuardBox('free', $tail),
    )));
})->with([
    'trailing three bytes' => ['xxx'],
    'too-small box' => [pack('N', 4) . 'free'],
    'child outside parent' => [pack('N', 100) . 'free'],
    'nested zero-size box' => [pack('N', 0) . 'free'],
    'extended size cannot fit' => [pack('N', 1) . 'free'],
]);

test('AVIF does not treat an unacquired but plausible child header as malformed', function (): void {
    $children = extentGuardPrimary() . extentGuardProperties(extentGuardIspe(), extentGuardAssociation(1, [1]));
    $tail = pack('N', 1) . 'free' . pack('NN', 0, 24) . str_repeat('x', 8);
    $bytes = extentGuardMeta($children . $tail);
    $start = strlen($bytes) - strlen($tail);
    for ($i = 0; $i <= strlen($tail); ++$i) {
        Assert::assertFalse(AvifPrimaryExtentGuard::rejects(substr($bytes, 0, $start + $i)));
    }
});


test('AVIF distinguishes impossible declared association extents from incomplete acquired lists', function (): void {
    $properties = extentGuardIspe();
    $wrap = static fn (string $associations): string => extentGuardMeta(
        extentGuardPrimary() . extentGuardProperties($properties, $associations),
    );

    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($wrap(extentGuardBox('ipma', "\0\0"))));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($wrap(extentGuardBox('ipma', "\0\0\0\0"))));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($wrap(extentGuardAssociation(1, [1], 2))));
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($wrap(extentGuardAssociation(1, [1], 1, 255))));

    // Two entry headers fit, but the first list's length leaves no space
    // for the second entry.
    Assert::assertTrue(AvifPrimaryExtentGuard::rejects($wrap(extentGuardAssociation(1, [1, 0, 0], 2))));

    $complete = $wrap(extentGuardAssociation(1, [1, 0, 0]));
    Assert::assertFalse(AvifPrimaryExtentGuard::rejects($complete));
    for ($i = 1; $i <= 11; ++$i) {
        Assert::assertFalse(AvifPrimaryExtentGuard::rejects(substr($complete, 0, -$i)));
    }
});
