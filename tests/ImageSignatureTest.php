<?php

declare(strict_types=1);

use Componenta\Mime\MimeTypes\Image;
use Componenta\Image\Metadata\ImageSignature;

test('AVIF signature requires a bounded complete ftyp and a real brand', function (): void {
    expect(ImageSignature::detect(pack('N', 20) . 'ftypmif1' . pack('N', 0) . 'avif'))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('N', 16) . 'ftypmif1avif'))->toBeNull();
    expect(ImageSignature::detect(pack('N', 16) . 'ftypavis' . pack('N', 0)))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('NN', 1, 0x66747970) . pack('NN', 0, 24) . 'avif' . pack('N', 0)))->toBe(Image::Avif);
    expect(ImageSignature::detect(pack('NN', 1, 0x66747970) . pack('NN', 1, 24) . 'avif' . pack('N', 0)))->toBeNull();
    expect(ImageSignature::detect(pack('N', 200) . 'ftypavif' . pack('N', 0)))->toBeNull();
    expect(ImageSignature::detect("CWS\x09ftypavif" . pack('N', 0)))->toBeNull();
});

test('signature recognition is independent of header completeness', function (string $bytes, Image $format): void {
    expect(ImageSignature::detect($bytes))->toBe($format);
})->with([
    'JPEG marker' => ["\xff\xd8\xff", Image::Jpeg],
    'PNG signature' => ["\x89PNG\r\n\x1a\n", Image::Png],
    'GIF87a signature' => ['GIF87a', Image::Gif],
    'GIF89a signature' => ['GIF89a', Image::Gif],
    'WebP container form' => ['RIFF' . pack('V', 4) . 'WEBP', Image::Webp],
    'BMP signature' => ['BM', Image::Bmp],
    'AVIF major brand' => [pack('N', 16) . 'ftypavif' . pack('N', 0), Image::Avif],
]);

test('unsupported and incomplete signatures are not guessed from partial matches', function (string $bytes): void {
    expect(ImageSignature::detect($bytes))->toBeNull();
})->with([
    'empty' => [''],
    'JPEG SOI only' => ["\xff\xd8"],
    'partial PNG' => ["\x89PNG\r\n\x1a"],
    'partial GIF' => ['GIF89'],
    'invalid GIF version' => ['GIF90a'],
    'RIFF without form' => ['RIFF' . pack('V', 4)],
    'WAVE is not WebP' => ['RIFF' . pack('V', 4) . 'WAVE'],
    'lowercase webp' => ['RIFF' . pack('V', 4) . 'webp'],
    'partial BMP' => ['B'],
    'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"/>'],
    'SWF' => ["FWS\x09\x00\x00\x00\x00"],
]);
