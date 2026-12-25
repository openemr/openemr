<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Fetching deprecated class constant DataMatrix of enum OpenEMR\\\\Common\\\\Barcode\\\\BarcodeType\\:
since 8\\.7\\.0; use Code128B, barcode_label_type 9\\. Scheduled for
            removal no earlier than 8\\.8\\.0\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Common/Barcode/BarcodeType.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
