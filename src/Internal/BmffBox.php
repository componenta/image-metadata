<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

use function min;
use function substr;

/** Declared bounds of an ISO BMFF box; its payload need not be available. @internal */
final readonly class BmffBox
{
    private function __construct(
        public string $type,
        public int $payload,
        public int $end,
    ) {}

    /**
     * Read a complete header within its declared parent and available prefix.
     * Zero-size boxes are permitted only at top level when explicitly enabled.
     */
    public static function read(
        #[\SensitiveParameter] string $bytes,
        int $offset,
        int $parentEnd,
        bool $allowToEnd = false,
    ): ?self {
        $available = min(strlen($bytes), $parentEnd);
        if ($available - $offset < 8) {
            return null;
        }
        $size = unpack('Nsize', $bytes, $offset)['size'] ?? null;
        $header = 8;
        if ($size === 1) {
            $header = 16;
            if ($available - $offset < $header
                || substr($bytes, $offset + 8, 4) !== "\0\0\0\0") {
                return null;
            }
            $size = unpack('Nsize', $bytes, $offset + 12)['size'] ?? null;
        } elseif ($size === 0 && $allowToEnd) {
            $size = $parentEnd - $offset;
        }
        if (!is_int($size) || $size < $header || $size > $parentEnd - $offset) {
            return null;
        }

        return new self(substr($bytes, $offset + 4, 4), $offset + $header, $offset + $size);
    }

    /**
     * Walk declared child boundaries, without requiring the complete payload.
     * The generator returns false for a provably invalid boundary, true for
     * an exact end or a potentially valid but incomplete prefix.
     *
     * @return \Generator<int, self, mixed, bool>
     */
    public static function walk(
        #[\SensitiveParameter] string $bytes,
        int $start,
        int $end,
        bool $allowToEnd = false,
    ): \Generator {
        $available = min(strlen($bytes), $end);
        while ($available - $start >= 8) {
            $box = self::read($bytes, $start, $end, $allowToEnd);
            if ($box === null) {
                // A partially acquired extended-size header is not a
                // malformed header if its declared parent has room for it.
                return $available - $start < 16 && $end - $start >= 16
                    && substr($bytes, $start, 4) === "\0\0\0\x01";
            }
            yield $box;
            $start = $box->end;
        }

        // A nonempty tail shorter than a basic box header cannot contain a
        // child, even if its remaining bytes have not yet been acquired.
        return $start === $end || $end - $start >= 8;
    }
}
