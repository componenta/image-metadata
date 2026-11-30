<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Internal\BmffBox;
use PHPUnit\Framework\Assert;

test('BMFF header bounds are independent of whether the declared payload is present', function (): void {
    $bytes = 'xxx' . pack('N', 40) . 'meta' . "\0\0\0\0";
    $box = BmffBox::read($bytes, 3, 43);
    Assert::assertInstanceOf(BmffBox::class, $box);
    Assert::assertSame(['meta', 11, 43], [$box->type, $box->payload, $box->end]);
    Assert::assertNull(BmffBox::read($bytes, 3, 42));
    Assert::assertNull(BmffBox::read(substr($bytes, 0, 10), 3, 43));
});

test('BMFF extended lengths and to-end boxes honor the same declared parent', function (): void {
    $extended = pack('N', 1) . 'meta' . pack('NN', 0, 24);
    $box = BmffBox::read($extended, 0, 24);
    Assert::assertInstanceOf(BmffBox::class, $box);
    Assert::assertSame(['meta', 16, 24], [$box->type, $box->payload, $box->end]);
    Assert::assertNull(BmffBox::read(substr($extended, 0, 15), 0, 24));
    Assert::assertNull(BmffBox::read(pack('N', 1) . 'meta' . pack('NN', 1, 24), 0, PHP_INT_MAX));

    $toEnd = pack('N', 0) . 'meta';
    Assert::assertNull(BmffBox::read($toEnd, 0, 40));
    $box = BmffBox::read($toEnd, 0, 40, true);
    Assert::assertInstanceOf(BmffBox::class, $box);
    Assert::assertSame(40, $box->end);
});

test('BMFF walking stops at a malformed child rather than scanning marker-like payload bytes', function (): void {
    $bytes = pack('N', 8) . 'free' . pack('N', 4) . 'junk' . pack('N', 8) . 'meta';
    $boxes = iterator_to_array(BmffBox::walk($bytes, 0, strlen($bytes)));
    Assert::assertCount(1, $boxes);
    Assert::assertSame('free', $boxes[0]->type);
});


test('BMFF child walking distinguishes malformed boundaries from incomplete prefixes', function (
    string $tail,
    int $declaredLength,
    bool $plausible,
): void {
    $bytes = pack('N', 8) . 'free' . $tail;
    $walk = BmffBox::walk($bytes, 0, 8 + $declaredLength);
    iterator_to_array($walk);
    Assert::assertSame($plausible, $walk->getReturn());
})->with([
    'exact end' => ['', 0, true],
    'incomplete next header' => ["\0\0\0", 8, true],
    'impossible short declared tail' => ["\0\0\0", 3, false],
    'child length below header' => [pack('N', 4) . 'free', 8, false],
    'child overlaps parent boundary' => [pack('N', 20) . 'free', 8, false],
    'nested zero size' => [pack('N', 0) . 'free', 8, false],
    'partial extended header' => [pack('N', 1) . 'free' . "\0\0\0\0", 20, true],
    'extended header cannot fit parent' => [pack('N', 1) . 'free', 12, false],
    'extended child with high size word' => [pack('N', 1) . 'free' . pack('NN', 1, 24), 24, false],
    'valid incomplete child payload' => [pack('N', 24) . 'free', 24, true],
    'valid extended child' => [pack('N', 1) . 'free' . pack('NN', 0, 16), 16, true],
]);
