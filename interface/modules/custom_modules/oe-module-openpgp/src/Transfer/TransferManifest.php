<?php

/**
 * Package manifest.json (file paths + SHA3-512). No patient identifiers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final readonly class TransferManifest
{
    public const VERSION = 1;

    /**
     * @param list<array{path: string, sha3_512: string}> $files
     */
    public function __construct(
        public array $files,
        public int $version = self::VERSION,
    ) {
    }

    /**
     * @param list<TransferFile> $files
     */
    public static function fromFiles(array $files): self
    {
        $entries = [];
        foreach ($files as $file) {
            $entries[] = [
                'path' => $file->path,
                'sha3_512' => $file->sha3_512Hex(),
            ];
        }
        return new self($entries);
    }

    public function toJson(): string
    {
        $json = json_encode(
            [
                'version' => $this->version,
                'files' => $this->files,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        return $json;
    }

    public static function fromJson(string $json): self
    {
        try {
            /** @var mixed $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: invalid transfer manifest');
        }
        if (!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: invalid transfer manifest');
        }
        $version = isset($data['version']) && is_int($data['version']) ? $data['version'] : 0;
        $files = [];
        foreach ($data['files'] as $row) {
            if (!is_array($row)) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: invalid transfer manifest');
            }
            $path = $row['path'] ?? null;
            $hash = $row['sha3_512'] ?? null;
            if (!is_string($path) || $path === '' || !is_string($hash) || $hash === '') {
                throw new OpenPgpCryptoException('OpenPGP operation failed: invalid transfer manifest');
            }
            $files[] = ['path' => $path, 'sha3_512' => strtolower($hash)];
        }
        return new self($files, $version);
    }
}
