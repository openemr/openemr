<?php

/**
 * Decrypted package preview for the import screen. Never auto-matches a patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final readonly class TransferImportPreview
{
    /**
     * @param array<string, string> $files path => contents
     * @param list<array{path: string, sha3_512: string, size: int}> $listing
     */
    public function __construct(
        public TransferManifest $manifest,
        public array $files,
        public array $listing,
        public string $packageSha3_512,
        public ?string $signerFingerprint = null,
    ) {
    }

    /**
     * @param array<string, string> $files
     */
    public static function fromParsed(
        TransferManifest $manifest,
        array $files,
        string $packageSha3_512,
        ?string $signerFingerprint = null,
    ): self {
        $listing = [];
        foreach ($manifest->files as $entry) {
            $path = $entry['path'];
            $contents = $files[$path] ?? '';
            $listing[] = [
                'path' => $path,
                'sha3_512' => $entry['sha3_512'],
                'size' => strlen($contents),
            ];
        }
        return new self($manifest, $files, $listing, $packageSha3_512, $signerFingerprint);
    }
}
