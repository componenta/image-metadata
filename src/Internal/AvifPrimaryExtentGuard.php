<?php

declare(strict_types=1);

namespace Componenta\Image\Metadata\Internal;

/**
 * Reject ambiguous primary-item associations and provably malformed child
 * boundaries that libavifinfo may ignore after retrieving its features.
 * This is not a second image metadata decoder.
 *
 * @internal
 */
final class AvifPrimaryExtentGuard
{
    public static function rejects(#[\SensitiveParameter] string $bytes): bool
    {
        $ftyp = AvifFileType::size($bytes);
        if ($ftyp === null) {
            return false;
        }
        foreach (BmffBox::walk($bytes, $ftyp, PHP_INT_MAX, true) as $box) {
            if ($box->type === 'meta' && min(strlen($bytes), $box->end) - $box->payload >= 4
                && $bytes[$box->payload] === "\0") {
                return self::inspectMeta($bytes, $box->payload + 4, $box->end);
            }
        }

        return false;
    }

    private static function inspectMeta(string $bytes, int $start, int $end): bool
    {
        $primary = null;
        $properties = null;
        $multipleProperties = false;
        $children = BmffBox::walk($bytes, $start, $end);
        foreach ($children as $box) {
            if ($box->type === 'iprp') {
                // HEIF permits at most one iprp in a meta box. Property indexes
                // are local to its ipco; libavifinfo can otherwise merge separate
                // index spaces and report a different item's spatial extent.
                if ($properties !== null) {
                    $multipleProperties = true;
                } else {
                    $properties = $box;
                }
                continue;
            }
            if ($box->type !== 'pitm' || min(strlen($bytes), $box->end) - $box->payload < 4) {
                continue;
            }
            $version = ord($bytes[$box->payload]);
            $width = match ($version) {
                0 => 2,
                1 => 4,
                default => 0,
            };
            if ($width === 0 || min(strlen($bytes), $box->end) - $box->payload < 4 + $width) {
                continue;
            }
            // Compare unsigned IDs as bytes, including on 32-bit PHP.
            $id = str_pad(substr($bytes, $box->payload + 4, $width), 4, "\0", STR_PAD_LEFT);
            if ($primary !== null && $primary !== $id) {
                return true;
            }
            $primary = $id;
        }
        if (!$children->getReturn()) {
            return true;
        }
        if ($primary === null) {
            return false;
        }

        return $multipleProperties
            || ($properties !== null && self::inspectProperties($bytes, $properties, $primary));
    }

    private static function inspectProperties(string $bytes, BmffBox $box, string $primary): bool
    {
        $indexes = [];
        $containerSeen = false;
        $children = BmffBox::walk($bytes, $box->payload, $box->end);
        foreach ($children as $child) {
            if ($child->type !== 'ipco') {
                continue;
            }
            // The property index is relative to the single ipco in iprp.
            if ($containerSeen) {
                return true;
            }
            $containerSeen = true;
            $index = 1;
            $propertyBoxes = BmffBox::walk($bytes, $child->payload, $child->end);
            foreach ($propertyBoxes as $property) {
                // Beyond the 15-bit ipma index range, check only the box
                // framing. Such a property cannot be associated with an item.
                if ($index <= 0x7fff && $property->type === 'ispe') {
                    $indexes[$index] = true;
                }
                ++$index;
            }
            if (!$propertyBoxes->getReturn()) {
                return true;
            }
        }
        if (!$children->getReturn()) {
            return true;
        }
        if ($indexes === []) {
            return false;
        }

        $hits = 0;
        foreach (BmffBox::walk($bytes, $box->payload, $box->end) as $child) {
            if ($child->type === 'ipma') {
                $hits += self::associationCount($bytes, $child, $primary, $indexes);
                if ($hits > 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<int, true> $indexes */
    private static function associationCount(string $bytes, BmffBox $box, string $primary, array $indexes): int
    {
        $start = $box->payload;
        $end = min(strlen($bytes), $box->end);
        if ($end - $start < 8) {
            return 0;
        }
        $version = ord($bytes[$start]);
        if ($version > 1) {
            return 0;
        }
        $idWidth = $version === 0 ? 2 : 4;
        $wide = (ord($bytes[$start + 3]) & 1) !== 0;
        $propertyWidth = $wide ? 2 : 1;
        $position = $start + 8;
        // An unsigned 32-bit entry_count can become negative in unpack()
        // on 32-bit PHP. Interpret it exactly, then cap it by the number of
        // minimum-sized records that actually fit in this prefix before
        // converting to a native integer. No declared count drives work
        // beyond the available bytes.
        $declared = ord($bytes[$start + 4]) * 16777216.0
            + (ord($bytes[$start + 5]) << 16)
            + (ord($bytes[$start + 6]) << 8)
            + ord($bytes[$start + 7]);
        $entries = (int) min($declared, intdiv($end - $position, $idWidth + 1));
        $hits = 0;
        // Every entry must consume at least the ID and count fields. A corrupt
        // declared count cannot induce work beyond the available bytes.
        for ($entry = 0; $entry < $entries && $end - $position >= $idWidth + 1; ++$entry) {
            $id = str_pad(substr($bytes, $position, $idWidth), 4, "\0", STR_PAD_LEFT);
            $count = ord($bytes[$position + $idWidth]);
            $position += $idWidth + 1;
            $length = $count * $propertyWidth;
            if ($id === $primary) {
                $availableCount = min($count, intdiv($end - $position, $propertyWidth));
                for ($i = 0; $i < $availableCount; ++$i) {
                    $offset = $position + $i * $propertyWidth;
                    $index = $wide
                        ? ((ord($bytes[$offset]) & 0x7f) << 8) | ord($bytes[$offset + 1])
                        : ord($bytes[$offset]) & 0x7f;
                    if (isset($indexes[$index]) && ++$hits > 1) {
                        return $hits;
                    }
                }
            }
            if ($length > $end - $position) {
                break;
            }
            $position += $length;
        }

        return $hits;
    }
}
