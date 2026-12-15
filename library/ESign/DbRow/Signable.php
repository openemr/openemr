<?php

/**
 * Abstract implementation of SignableIF which represents a signable row
 * in the database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Medical Information Integration, LLC
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace ESign;

use OpenEMR\Common\ESign\SignatureWriteLock;
use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/SignableIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Signature.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Utils/Verification.php';

abstract class DbRowSignable implements SignableIF
{
    private $_signatures = [];
    private $_verification;

    public function __construct(protected $_tableId, protected $_tableName)
    {
        $this->_verification = new UtilsVerification();
    }

    public function getSignatures()
    {
        $this->_signatures = [];

        $statement = "SELECT E.id, E.tid, E.table, E.uid, U.fname, U.lname, U.suffix, U.valedictory, E.datetime, E.is_lock, E.amendment, E.hash, E.signature_hash FROM esign_signatures E ";
        $statement .= "JOIN users U ON E.uid = U.id ";
        $statement .= "WHERE E.tid = ? AND E.table = ? ";
        $statement .= "ORDER BY E.datetime ASC";
        $result = sqlStatement($statement, [ $this->_tableId, $this->_tableName ]);

        while ($row = sqlFetchArray($result)) {
            $signature = new Signature(
                $row['id'],
                $row['tid'],
                $row['table'],
                $row['is_lock'],
                $row['uid'],
                $row['fname'],
                $row['lname'],
                $row['suffix'],
                $row['valedictory'],
                $row['datetime'],
                $row['hash'],
                $row['amendment'],
                $row['signature_hash']
            );
            $this->_signatures[] = $signature;
        }

        return $this->_signatures;
    }

    /**
     * Get the hash of the last signature of type LOCK.
     *
     * This is used for comparison with a current hash to
     * verify data integrity.
     *
     * @return string sha1 or sha3-512 hash, or empty string
     */
    protected function getLastLockHash()
    {
        $statement = "SELECT E.tid, E.table, E.hash FROM esign_signatures E ";
        $statement .= "WHERE E.tid = ? AND E.table = ? AND E.is_lock = ? ";
        $statement .= "ORDER BY E.datetime DESC LIMIT 1";
        $row = sqlQuery($statement, [ $this->_tableId, $this->_tableName, SignatureIF::ESIGN_LOCK ]);
        $hash = null;
        if ($row && isset($row['hash'])) {
            $hash = $row['hash'];
        }

        return $hash;
    }

    public function getTableId()
    {
        return $this->_tableId;
    }

    public function isLocked()
    {
        $statement = "SELECT E.is_lock FROM esign_signatures E ";
        $statement .= "WHERE E.tid = ? AND E.table = ? AND is_lock = ? ";
        $statement .= "ORDER BY E.datetime DESC LIMIT 1 ";
        $row = sqlQuery($statement, [ $this->_tableId, $this->_tableName, SignatureIF::ESIGN_LOCK ]);
        return is_array($row);
    }

    public function sign($userId, $lock = false, $amendment = null)
    {
        $statement = "INSERT INTO `esign_signatures` ( `tid`, `table`, `uid`, `datetime`, `is_lock`, `hash`, `amendment`, `signature_hash` ) ";
        $statement .= "VALUES ( ?, ?, ?, NOW(), ?, ?, ?, ? ) ";

        // Make type string
        $isLock = SignatureIF::ESIGN_NOLOCK;
        if ($lock) {
            $isLock = SignatureIF::ESIGN_LOCK;
        }

        $table = is_string($this->_tableName) ? $this->_tableName : '';
        $tid = is_numeric($this->_tableId) ? (int) $this->_tableId : 0;
        if ($lock && !SignatureWriteLock::acquire($table, $tid)) {
            throw new \Exception("Error occurred while attempting to insert a signature into the database.");
        }
        $id = false;
        try {
            // Hash inside the lock so a paragraph save cannot land between the hash and the signature.
            $hash = $this->_verification->hash($this->getData());

            // Crate a hash of the signature data itself. This is the same data as Signature::getData() method
            $signature = [
                $this->_tableId,
                $this->_tableName,
                $userId,
                $isLock,
                $hash,
                $amendment ];
            $signatureHash = $this->_verification->hash($signature);

            // Append the hash of the signature data to the insert array before we insert
            $signature[] = $signatureHash;
            $id = sqlInsert($statement, $signature);
        } finally {
            if ($lock) {
                SignatureWriteLock::release($table, $tid);
            }
        }

        if ($id === false) {
            throw new \Exception("Error occurred while attempting to insert a signature into the database.");
        }

        return $id;
    }

    public function verify()
    {
        $valid = true;
        // Verify the signable data integrity
        // Check to see if this SignableIF is locked
        if ($this->isLocked()) {
            $signatures = $this->getSignatures();

            // SignableIF is locked, so if it has any signatures, make sure it hasn't been edited since lock
            if (count($signatures)) {
                // Verify the data of the SignableIF object
                $lastLockHash = $this->getLastLockHash();
                $valid = $this->_verification->verify($this->getData(), $lastLockHash);

                if ($valid === true) {
                    // If still vlaid, verify each signatures' integrity
                    foreach ($signatures as $signature) {
                        if ($signature instanceof SignatureIF) {
                            $valid = $signature->verify();
                            if ($valid === false) {
                                break;
                            }
                        }
                    }
                }
            }
        }

        return $valid;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(DbRowSignable::class, 'ESign\\DbRow_Signable');
