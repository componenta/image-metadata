<?php

declare(strict_types=1);

// An isolated native-call seam: real PHP warnings, apparently successful
// metadata, and unexpected exceptions are injected without replacing the
// reader or installing process-wide test doubles in the Pest process.
namespace Componenta\Image\Metadata {
    function getimagesizefromstring(string $bytes): array|false
    {
        if ($GLOBALS['avifFailureMode'] === 'warning') {
            file_get_contents(__FILE__ . '/missing');
            return [16, 9, 'mime' => 'image/avif'];
        }

        throw $GLOBALS['avifFailureCause'];
    }
}

namespace {
    use Componenta\Image\Metadata\NativeImageMetadataReader;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $reader = new NativeImageMetadataReader();
    $bytes = pack('N', 16) . 'ftypavif' . pack('N', 0);
    $calls = 0;
    $caller = static function () use (&$calls): bool {
        ++$calls;
        return true;
    };
    set_error_handler($caller);
    ob_start();
    try {
        $GLOBALS['avifFailureMode'] = 'warning';
        if ($reader->read($bytes) !== null || $calls !== 0 || ob_get_contents() !== '') {
            throw new \LogicException('A native diagnostic must reject metadata without leaking.');
        }
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ($installed !== $caller) {
            throw new \LogicException('Caller handler lost after diagnostic.');
        }

        $cause = new \LogicException('Unexpected native failure.');
        $GLOBALS['avifFailureMode'] = 'throw';
        $GLOBALS['avifFailureCause'] = $cause;
        try {
            $reader->read($bytes);
            throw new \LogicException('Unexpected failure swallowed.');
        } catch (\LogicException $error) {
            if ($error !== $cause) {
                throw $error;
            }
        }
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ($installed !== $caller) {
            throw new \LogicException('Caller handler lost after exception.');
        }
        trigger_error('test caller handler', E_USER_NOTICE);
        if ($calls !== 1 || ob_get_contents() !== '') {
            throw new \LogicException('Caller handler did not resume.');
        }
    } finally {
        ob_end_clean();
        restore_error_handler();
    }

    echo "Native AVIF failure contract verified.\n";
}
