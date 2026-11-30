<?php

declare(strict_types=1);

use Componenta\Detector\MimeTypes\Image;
use Componenta\Image\Metadata\Internal\ImageSignature;

test('AVIF signature requires a bounded complete ftyp and a real brand', function (): void {
    expect(ImageSignature::detect(pack('N', 20) . 'ftypmif1' . pack('N', 0) . 'avif'))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('N', 16) . 'ftypmif1avif'))->toBeNull();
    expect(ImageSignature::detect(pack('N', 16) . 'ftypavis' . pack('N', 0)))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('NN', 1, 0x66747970) . pack('NN', 0, 24) . 'avif' . pack('N', 0)))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('NN', 1, 0x66747970) . pack('NN', 1, 24) . 'avif' . pack('N', 0)))->toBeNull();
    expect(ImageSignature::detect(pack('N', 200) . 'ftypavif' . pack('N', 0)))->toBeNull();
    expect(ImageSignature::detect("CWS\x09ftypavif" . pack('N', 0)))->toBeNull();
});
