<?php

/**
 * Crypto key lookups for audit comments, on the audit connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\KeyVersion;

final class AuditCrypto extends CryptoGen
{
    public function __construct(private readonly Connection $conn)
    {
        parent::__construct();
    }

    /**
     * @param array<array-key, mixed> $binds
     * @return array<string, mixed>|false
     */
    protected function sqlQueryNoLog(string $statement, array $binds = []): array|false
    {
        try {
            $row = $this->conn->fetchAssociative($statement, array_values($binds));
        } catch (Exception $failure) {
            throw new CryptoGenException('Could not read an audit encryption key.', previous: $failure);
        }

        return is_array($row) ? $row : false;
    }

    /**
     * @param array<array-key, mixed> $binds
     */
    protected function sqlStatementNoLog(string $statement, array $binds = []): mixed
    {
        try {
            return $this->conn->executeStatement($statement, array_values($binds));
        } catch (UniqueConstraintViolationException $failure) {
            throw $failure;
        } catch (Exception $failure) {
            throw new CryptoGenException('Could not store an audit encryption key.', previous: $failure);
        }
    }

    protected function createDatabaseKey(string $label, KeyVersion $keyVersion): string
    {
        try {
            return parent::createDatabaseKey($label, $keyVersion);
        } catch (Exception $failure) {
            if (!$failure instanceof UniqueConstraintViolationException) {
                throw $failure;
            }
            $sqlResult = $this->sqlQueryNoLog("SELECT `value` FROM `keys` WHERE `name` = ?", [$label]);
            $stored = is_array($sqlResult) ? ($sqlResult['value'] ?? '') : '';
            $key = is_string($stored) ? \OpenEMR\Common\Utils\LenientBase64::decode($stored) : '';
            if ($key === '') {
                throw new CryptoGenException("OpenEMR Error : Key creation in database is not working - Exiting.");
            }

            return $key;
        }
    }
}
