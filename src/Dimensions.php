<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata;

use InvalidArgumentException;
use OverflowException;

/** Positive encoded raster dimensions in pixels, before any orientation transform. */
final readonly class Dimensions
{
    public function __construct(public int $width, public int $height)
    {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException('Image dimensions must be positive.');
        }
    }

    /** Equality of both axes; rotation is not implicit. */
    public function equals(self $other): bool
    {
        return $this->width === $other->width && $this->height === $other->height;
    }

    /** Inclusive componentwise comparison, without rotation or scaling. */
    public function fitsWithin(self $bounds): bool
    {
        return $this->width <= $bounds->width && $this->height <= $bounds->height;
    }

    /** Inclusive componentwise containment. */
    public function contains(self $other): bool
    {
        return $other->fitsWithin($this);
    }

    /** Exact ratio comparison; no floating-point approximation or integer overflow. */
    public function hasSameAspectRatio(self $other): bool
    {
        if ($this->equals($other)) {
            return true;
        }

        // The common case stays in native integer arithmetic.
        if ($this->width <= intdiv(PHP_INT_MAX, $other->height)
            && $other->width <= intdiv(PHP_INT_MAX, $this->height)) {
            return $this->width * $other->height === $other->width * $this->height;
        }

        $left = self::gcd($this->width, $this->height);
        $right = self::gcd($other->width, $other->height);

        return intdiv($this->width, $left) === intdiv($other->width, $right)
            && intdiv($this->height, $left) === intdiv($other->height, $right);
    }

    /** Compare the exact pixel count without multiplying potentially huge dimensions. */
    public function exceedsPixelCount(int $limit): bool
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('The pixel limit must be nonnegative.');
        }

        return $this->height > intdiv($limit, $this->width);
    }

    /** @throws OverflowException When the exact pixel count does not fit in a PHP integer. */
    public function pixelCount(): int
    {
        if ($this->exceedsPixelCount(PHP_INT_MAX)) {
            throw new OverflowException('The pixel count exceeds the PHP integer range.');
        }

        return $this->width * $this->height;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            $remainder = $a % $b;
            $a = $b;
            $b = $remainder;
        }

        return $a;
    }
}
