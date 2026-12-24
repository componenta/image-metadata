# Componenta Image Metadata

[Русский](README.ru.md)

Bounded inspection of raster image headers from binary strings, PSR-7 streams or local files. PHP 8.4+, no GD, Imagick, EXIF, Fileinfo or DI container required. Supported signatures: JPEG, PNG, GIF, WebP, AVIF and BMP.

## Installation

composer require componenta/image-metadata:^1.0.1

## Public API

| Contract | Operation |
| --- | --- |
| ImageMetadataReaderInterface | read(string or PSR-7 StreamInterface $content): ?ImageMetadata |
| FileImageMetadataReaderInterface | readFile(string $path): ?ImageMetadata |
| NativeImageMetadataReader | Implements both contracts; constructor accepts int $maxHeaderBytes = 1048576. |

Strings passed to read are always binary content, never paths. The positive header budget is an upper bound for all sources, not a required number of bytes. PNG, GIF and WebP use a fixed probe of at most 33 bytes. BMP may need one additional byte for its compression field (34 bytes in total). JPEG extends its prefix only as needed through the first complete frame header, with at most 256-byte read-ahead for unresolved marker boundaries and short non-frame segments. Impossible segment extents or SOF lengths are rejected before acquiring their payload. A complete non-AVIF ftyp or a declared ftyp that cannot fit the budget is rejected without reading the remaining bytes. Recognized AVIF uses top-level box extents to stop at the first complete version-zero meta box. Other layouts (including zero-sized or oversized boxes) retain the original bounded native-inspection behavior. The dimensions describe the encoded primary image item, not the dimensions of every animation frame. A bounded structural guard rejects provably malformed child boundaries within meta, iprp and ipco, association records or counts that cannot fit their declared ipma box, conflicting primary item IDs, multiple item-property boxes (iprp), ambiguous property containers, and multiple spatial-extent associations for the primary item when those associations are available in the prefix; it does not decode or independently extract AVIF dimensions. The file and stream readers extend their probe on the same opened source. Errors in bytes that are not needed and never read do not affect a result.

The implementation reuses Componenta File Reader and Stream Reader for bounded I/O. MIME types are instances of Componenta\Mime\MimeType from componenta/mime-type. It does not run a separate MIME detector.

`ImageSignature::detect(string $bytes): ?Componenta\Mime\MimeTypes\Image` recognizes only the supported raster signatures. It is a cheap preflight for processing policies, not a metadata reader or complete format check. Callers must bound the supplied bytes themselves.

## Result

ImageMetadata is immutable. Its fields:

| Property | Meaning |
| --- | --- |
| mimeType: MimeType | Concrete image type without parameters. |
| dimensions: Dimensions | Positive encoded raster width and height in pixels, before orientation. |
| bitDepth: ?int | Bits per encoded sample (JPEG, PNG) or palette index (indexed PNG) when reliably available. |
| channels: ?int | Encoded color/alpha component count, when reliably available (JPEG, non-indexed PNG). Not a palette size. |
| bitsPerPixel: ?int | Nominal raster bits per pixel, currently supplied for BMP when consistent with its DIB layout and compression. Not compressed byte occupancy. |

Other optional values are null; no guessed depth, decoded color model or frame count is implied. Invalid metadata construction or a nonpositive inspection budget throws InvalidArgumentException.

## Dimensions

`new Dimensions(int $width, int $height)` requires positive integer axes. `equals(Dimensions $other)` compares both axes. `fitsWithin(Dimensions $bounds)` and `contains(Dimensions $other)` are inclusive componentwise comparisons (no rotation). `hasSameAspectRatio(Dimensions $other)` compares the exact reduced ratios. `exceedsPixelCount(int $limit)` compares the exact area against a nonnegative integer without overflow. `pixelCount()` returns the exact integer area or throws `OverflowException` if unrepresentable. No total ordering is defined. Width and height are public readonly properties.

## Failure model

Empty content, unsupported signatures, insufficient header bytes, nonpositive dimensions, native malformed-input diagnostics and unrecognized headers return null. This does not establish that the complete file is invalid. Stream and file failures propagate through Componenta\Stdlib\Exception\StreamExceptionInterface and FileExceptionInterface respectively. Restoration failures retain their distinct exception type. Expected inspection backend failures implement ImageMetadataExceptionInterface. Unexpected programming errors are not converted to null.

## Security and limitations

The signature allowlist precedes the native AVIF header parser. AVIF recognition is limited by the PHP runtime's native header backend: even complete and decodable AVIF images can return null. For example, PHP 8.4.24's libavifinfo cannot extract metadata for a primary item ID above 255; increasing the inspection budget does not remove that backend limit. This limitation is distinct from malformed input. When native header inspection or its diagnostic handling is unavailable, recognized AVIF input raises ImageMetadataExceptionInterface; the other five formats remain independent. JPEG uses a bounded non-hierarchical frame-header parser following ITU-T T.81 Annex B.2.2: it checks marker boundaries, complete segment lengths, sample precision, dimensions, component count, distinct component IDs, sampling factors and quantization selectors. Hierarchical/differential JPEG and heights defined only by a later DNL marker return null rather than report a frame or unknown dimension as the image size. The parser stops at the complete first SOF; it does not check tables or entropy data. PNG uses a fixed-size IHDR parser: it verifies the chunk length/type, dimensions, standard color/depth combinations, method fields and IHDR CRC without inspecting image data. GIF dimensions describe the logical screen, not an individual frame. BMP reads the dimension and bit-count fields of known DIB layouts, rejects plane counts other than one and pixel offsets overlapping the declared DIB header or the mandatory external color masks of a 40-byte Windows DIB, distinguishes unsigned OS/2 dimensions from signed Windows dimensions (ambiguous 40/52/56-byte layouts use Windows semantics), and computes the magnitude of top-down height without native signed overflow. Known Windows RLE and embedded JPEG/PNG compression with a negative height is rejected. If the compression field is absent from the budget or its value does not establish a reliable nominal bit count, bitsPerPixel is null; this includes Windows BMP with embedded JPEG/PNG. WebP checks the first chunk against the declared unsigned RIFF envelope (including extents above the signed 32-bit range), rejects a declared remainder too short to hold another chunk header, recognizes VP8 key-frame and VP8L signatures/version, and validates the VP8X canvas area according to RFC 9649. Reserved VP8X fields are ignored as required. These checks do not read pixel data or prove complete container integrity. It prevents routing arbitrary native parser formats (including compressed SWF) through the image reader. A recognized header does not prove complete file integrity, decodability, animation status, safety, authenticity or suitability for a processor. Byte limits do not establish absolute native memory or runtime limits. Applications must authorize paths, enforce their own input policies and isolate untrusted decoding when appropriate. Metadata dimensions are encoded dimensions, not EXIF-oriented display dimensions.

## Development

composer check runs Pest and PHPStan. composer bench runs PHPBench. CI uses PHP 8.4 and 8.5. Test fixtures include independently generated raster images and deliberately incomplete headers. No decoder extension is required.

The benchmark matrix uses the same independently encoded 16×9 JPEG, PNG, GIF, WebP, AVIF and BMP fixtures as the tests. It validates each fixture before timing bytes, a reused positioned PSR-7 stream, local file reads and the native header function separately. The native function is a reference cost only; it does not provide the reader's signature, invariant, ownership or PNG CRC guarantees. File creation, stream creation and base64 decoding are outside timed operations.

The large-source benchmark uses complete 2048×1536 RGB PNG and BMP files of at least 9 MiB. It compares 64-byte and 1 MiB inspection budgets across binary strings, memory-backed PSR-7 streams and local files. Setup validates dimensions and source equivalence outside the timed operations. File measurements use a warm local filesystem; they are not cold-storage latency measurements. Zlib is required only by development benchmarks.

The large PNG benchmark also measures the full-prefix strategy on the same runner, using the existing bounded prefix operations followed by inspection of the returned bytes. This is a strategy comparison, not a byte-for-byte benchmark of the historical implementation.

The variable-header benchmark uses JPEG files larger than 2 MiB with valid comment segments before or after SOF, and an AVIF file padded with a trailing free box. It compares staged string/stream/file inspection with full-prefix acquisition at a 1 MiB budget. It measures header I/O, not pixel decoding or historical byte-for-byte implementation cost.
