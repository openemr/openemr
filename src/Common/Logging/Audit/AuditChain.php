<?php

/**
 * Links audit checksums so a missing row breaks the next one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

final class AuditChain
{
    /**
     * The link value that comes before the first chained audit row.
     * Rows written before chaining are not part of this value.
     */
    public static function genesis(): string
    {
        return hash('sha3-512', 'openemr-audit-chain-v1');
    }

    /**
     * The next link. The key is not stored in the database, so repairing a
     * gap requires the site key as well as the row contents.
     */
    public static function link(
        string $previous,
        string $logId,
        string $checksum,
        string $key,
        string $checksumApi = '',
    ): string {
        return hash_hmac(
            'sha3-512',
            $previous . '|' . $logId . '|' . $checksum . '|' . $checksumApi,
            $key,
        );
    }

    /**
     * The keyed value stored beside the anchor. Someone who can write to
     * the database but has no key cannot point the anchor at an older row.
     */
    public static function anchorMac(string $logId, string $chain, string $key): string
    {
        return hash_hmac('sha3-512', 'anchor|' . $logId . '|' . $chain, $key);
    }

    /**
     * The key that signs the anchor. After a restart or rotation it is
     * bound to the newest epoch record, so deleting that record makes
     * the anchor invalid.
     */
    public static function anchorKey(string $key, string $epochSeed): string
    {
        return $epochSeed === '' ? $key : hash_hmac('sha3-512', 'epoch-anchor|' . $epochSeed, $key);
    }

    public static function anchorIsValid(string $logId, string $chain, string $mac, string $key): bool
    {
        return $chain !== '' && hash_equals(self::anchorMac($logId, $chain, $key), $mac);
    }

    /**
     * The keyed seal on a row stored while the chain was busy. It proves
     * the row came from the application, so the next chained write can
     * link it.
     */
    public static function deferredSeal(string $logId, string $checksum, string $key, string $checksumApi = ''): string
    {
        return hash_hmac('sha3-512', 'deferred|' . $logId . '|' . $checksum . '|' . $checksumApi, $key);
    }

    /**
     * Stores the signed anchor of an empty chain. An existing anchor is kept.
     */
    public static function genesisAnchorStatement(): string
    {
        return <<<'SQL'
            INSERT INTO log_chain_anchor (id, log_id, chain, mac)
            VALUES (1, 0, ?, ?)
            ON DUPLICATE KEY UPDATE id = id
            SQL;
    }

    /**
     * @return list<string>
     */
    public static function genesisAnchorValues(string $key): array
    {
        $genesis = self::genesis();

        return [$genesis, self::anchorMac('0', $genesis, $key)];
    }

    /**
     * Checksum of one log or api_log row.
     *
     * Version 5 rows separate each field with a length prefix, so shifting
     * a character from one field into the next changes the checksum. Rows
     * written before that still verify when their stored checksum matches
     * the older concatenation.
     *
     * @param list<mixed> $values
     */
    public static function boundedChecksum(array $values): string
    {
        $packed = '';
        foreach ($values as $value) {
            $text = self::checksumText($value);
            $packed .= pack('N', strlen($text)) . $text;
        }

        return hash('sha3-512', $packed);
    }

    /**
     * The checksum written before field boundaries were marked.
     *
     * @param list<mixed> $values
     */
    public static function legacyChecksum(array $values): string
    {
        $text = '';
        foreach ($values as $value) {
            $text .= self::checksumText($value);
        }

        return hash('sha3-512', $text);
    }

    /**
     * True when the stored checksum is the bounded form or the older concatenation.
     *
     * @param list<mixed> $values
     */
    public static function acceptsStored(string $stored, array $values): bool
    {
        if ($stored === '') {
            return false;
        }
        $bounded = self::boundedChecksum($values);
        if (hash_equals($bounded, $stored)) {
            return true;
        }

        return hash_equals(self::legacyChecksum($values), $stored);
    }

    /**
     * The value the tamper report shows. A stored checksum that still
     * matches is shown as stored. A mismatch shows the current digest,
     * not an empty string.
     *
     * @param list<mixed> $values
     */
    public static function digestForDisplay(string $stored, array $values): string
    {
        if (self::acceptsStored($stored, $values)) {
            return $stored;
        }

        return self::boundedChecksum($values);
    }

    private static function checksumText(mixed $value): string
    {
        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }

        return '';
    }
}
