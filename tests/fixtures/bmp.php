<?php

declare(strict_types=1);

// 16x9 24-bit Windows BMP with 48-byte rows and no row padding.
$bytes = 'BM' . pack('VvvV', 486, 0, 0, 54)
    . pack('VVVvvVVVVVV', 40, 16, 9, 1, 24, 0, 432, 0, 0, 0, 0)
    . str_repeat("\x78\x5a\x14", 144);
return $bytes;
