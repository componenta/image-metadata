<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Exception\ImageMetadataExceptionInterface;
use Componenta\Image\Metadata\NativeImageMetadataReader;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (function_exists($_SERVER['argv'][1])) {
    throw new LogicException('Native parser must be disabled for this fixture.');
}
$reader = new NativeImageMetadataReader();
$fixtures = require __DIR__ . '/raster-images.php';
foreach (['PNG', 'GIF', 'WebP', 'JPEG'] as $name) {
    $bytes = base64_decode($fixtures[$name][0], true);
    if ($reader->read($bytes)?->dimensions->width !== 16) {
        throw new LogicException('Independent header parsing must remain available: ' . $name);
    }
}
$bmp = require __DIR__ . '/bmp.php';
if ($reader->read($bmp)?->dimensions->width !== 16) {
    throw new LogicException('Fixed BMP parsing must remain available.');
}
$avif = base64_decode($fixtures['AVIF'][0], true);
if ($reader->read('unsupported') !== null) {
    throw new LogicException('Independent PNG and unsupported-input paths must remain available.');
}
try {
    $reader->read($avif);
    throw new LogicException('Expected unavailable native backend failure.');
} catch (ImageMetadataExceptionInterface $failure) {
    if (!$failure instanceof RuntimeException) {
        throw new LogicException('Backend failure must be a runtime exception.', previous: $failure);
    }
}

echo "Native failure distinguished from unavailable metadata.\n";
