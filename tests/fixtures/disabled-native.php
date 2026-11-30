<?php

declare(strict_types=1);

use Componenta\Image\Metadata\Exception\ImageMetadataExceptionInterface;
use Componenta\Image\Metadata\NativeImageMetadataReader;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (function_exists('getimagesizefromstring')) {
    throw new LogicException('Native parser must be disabled for this fixture.');
}
$reader = new NativeImageMetadataReader();
$fixtures = require __DIR__ . '/raster-images.php';
$png = base64_decode($fixtures['PNG'][0], true);
$jpeg = base64_decode($fixtures['JPEG'][0], true);
if ($reader->read('unsupported') !== null
    || $reader->read($png)?->dimensions->width !== 16) {
    throw new LogicException('Independent PNG and unsupported-input paths must remain available.');
}
try {
    $reader->read($jpeg);
    throw new LogicException('Expected unavailable native backend failure.');
} catch (ImageMetadataExceptionInterface $failure) {
    if (!$failure instanceof RuntimeException) {
        throw new LogicException('Backend failure must be a runtime exception.', previous: $failure);
    }
}

echo "Native failure distinguished from unavailable metadata.\n";
