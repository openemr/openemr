<?php

/**
 * Minimal CBOR reader for WebAuthn attestation objects and COSE keys.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final class CborReader
{
    private int $offset = 0;

    public function __construct(
        private readonly string $data,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function read(): mixed
    {
        $initial = $this->byte();
        $major = $initial >> 5;
        $additional = $initial & 0x1f;
        return match ($major) {
            0 => $this->readLength($additional),
            1 => -1 - $this->readLength($additional),
            2 => $this->readBytes($this->readLength($additional)),
            3 => $this->readBytes($this->readLength($additional)),
            4 => $this->readArray($this->readLength($additional)),
            5 => $this->readMap($this->readLength($additional)),
            6 => $this->read(),
            7 => $this->readSimple($additional),
            default => throw new OpenPgpCryptoException('OpenPGP operation failed: cbor major'),
        };
    }

    private function readSimple(int $additional): mixed
    {
        return match ($additional) {
            20 => false,
            21 => true,
            22 => null,
            default => throw new OpenPgpCryptoException('OpenPGP operation failed: cbor simple'),
        };
    }

    /**
     * @return list<mixed>
     */
    private function readArray(int $length): array
    {
        $out = [];
        for ($i = 0; $i < $length; $i++) {
            $out[] = $this->read();
        }
        return $out;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readMap(int $length): array
    {
        $out = [];
        for ($i = 0; $i < $length; $i++) {
            $key = $this->read();
            if (!is_int($key) && !is_string($key)) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: cbor map key');
            }
            $out[$key] = $this->read();
        }
        return $out;
    }

    private function readLength(int $additional): int
    {
        if ($additional < 24) {
            return $additional;
        }
        if ($additional === 24) {
            return $this->byte();
        }
        if ($additional === 25) {
            $raw = $this->readBytes(2);
            $unpacked = unpack('n', $raw);
            if ($unpacked === false || !isset($unpacked[1]) || !is_int($unpacked[1])) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: cbor uint16');
            }
            return $unpacked[1];
        }
        if ($additional === 26) {
            $raw = $this->readBytes(4);
            $unpacked = unpack('N', $raw);
            if ($unpacked === false || !isset($unpacked[1]) || !is_int($unpacked[1])) {
                throw new OpenPgpCryptoException('OpenPGP operation failed: cbor uint32');
            }
            return $unpacked[1];
        }
        throw new OpenPgpCryptoException('OpenPGP operation failed: cbor length');
    }

    private function readBytes(int $length): string
    {
        if ($length < 0 || $this->offset + $length > strlen($this->data)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: cbor truncated');
        }
        $slice = substr($this->data, $this->offset, $length);
        $this->offset += $length;
        return $slice;
    }

    private function byte(): int
    {
        if ($this->offset >= strlen($this->data)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: cbor eof');
        }
        $value = ord($this->data[$this->offset]);
        $this->offset++;
        return $value;
    }
}
