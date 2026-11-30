<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Dimensions;

test('dimensions require positive axes', function (int $width, int $height): void {
    $this->expectException(InvalidArgumentException::class);
    new Dimensions($width, $height);
})->with([[0, 1], [1, 0], [-1, 1], [1, -1]]);

test('dimensions are an immutable pair, not an area or unordered set', function (): void {
    $landscape = new Dimensions(1920, 1080);
    $portrait = new Dimensions(1080, 1920);
    $same = new Dimensions(1920, 1080);
    expect($landscape->equals($same))->toBeTrue()
        ->and($same->equals($landscape))->toBeTrue()
        ->and($landscape->equals($portrait))->toBeFalse()
        ->and($landscape->fitsWithin($portrait))->toBeFalse()
        ->and($portrait->fitsWithin($landscape))->toBeFalse()
        ->and($landscape->pixelCount())->toBe($portrait->pixelCount());
    expect(fn () => $landscape->width = 1)->toThrow(Error::class);
});

test('inclusive containment compares each dimension independently', function (): void {
    $bounds = new Dimensions(1920, 1080);
    foreach ([[1, 1, true], [1920, 1080, true], [1920, 1, true], [1, 1080, true], [1921, 1, false], [1, 1081, false]] as [$w, $h, $expected]) {
        $value = new Dimensions($w, $h);
        expect($value->fitsWithin($bounds))->toBe($expected)
            ->and($bounds->contains($value))->toBe($expected);
    }
});

test('aspect ratio is exact and symmetric even when cross products overflow', function (int $a, int $b, int $c, int $d, bool $same): void {
    $left = new Dimensions($a, $b);
    $right = new Dimensions($c, $d);
    expect($left->hasSameAspectRatio($right))->toBe($same)
        ->and($right->hasSameAspectRatio($left))->toBe($same);
})->with([
    [16, 9, 1920, 1080, true],
    [1920, 1080, 1920, 1080, true],
    [16, 9, 9, 16, false],
    [1, 1, PHP_INT_MAX, PHP_INT_MAX, true],
    [PHP_INT_MAX, PHP_INT_MAX - 1, PHP_INT_MAX - 1, PHP_INT_MAX - 2, false],
    [PHP_INT_MAX - 1, PHP_INT_MAX - 3, intdiv(PHP_INT_MAX - 1, 2), intdiv(PHP_INT_MAX - 3, 2), true],
    [PHP_INT_MAX, 1, PHP_INT_MAX - 1, 1, false],
]);

test('ratio and pixel predicates match exact native arithmetic on a bounded domain', function (): void {
    // Deterministic exhaustive cross-check; products are representable on all supported platforms.
    for ($a = 1; $a <= 10; ++$a) {
        for ($b = 1; $b <= 10; ++$b) {
            $left = new Dimensions($a, $b);
            expect($left->pixelCount())->toBe($a * $b);
            expect($left->exceedsPixelCount($a * $b - 1))->toBeTrue();
            expect($left->exceedsPixelCount($a * $b))->toBeFalse();
            for ($c = 1; $c <= 10; ++$c) {
                for ($d = 1; $d <= 10; ++$d) {
                    expect($left->hasSameAspectRatio(new Dimensions($c, $d)))->toBe($a * $d === $c * $b);
                }
            }
        }
    }
});

test('area overflow never silently promotes to float', function (): void {
    $exact = new Dimensions(PHP_INT_MAX, 1);
    $oversized = new Dimensions(PHP_INT_MAX, 2);
    expect($exact->pixelCount())->toBe(PHP_INT_MAX)
        ->and($exact->exceedsPixelCount(PHP_INT_MAX))->toBeFalse()
        ->and($oversized->exceedsPixelCount(PHP_INT_MAX))->toBeTrue()
        ->and($exact->exceedsPixelCount(0))->toBeTrue();
    expect(fn () => $oversized->pixelCount())->toThrow(OverflowException::class);
    expect(fn () => $exact->exceedsPixelCount(-1))->toThrow(InvalidArgumentException::class);
});
