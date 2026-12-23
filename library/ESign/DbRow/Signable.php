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

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\ESign\ESignSignedEventNotifier;
use OpenEMR\Events\ESign\ESignVerifyEventNotifier;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/SignableIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Signature.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Utils/Verification.php';

abstract class DbRow_Signable implements SignableIF
{
    private $_signatures = [];
    private $_verification;

    /** @var list<string> */
    private array $lastSignWarnings = [];

    public function __construct(protected $_tableId, protected $_tableName)
    {
        $this->_verification = new Utils_Verification();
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

        // Create a hash of the signable object so we can verify it's integrity
        $data = $this->getData();
        $hash = $this->_verification->hash($data);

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

        if ($id === false) {
            throw new \Exception("Error occurred while attempting to insert a signature into the database.");
        }

        // Fail-open: a throwing listener must not undo the successful insert.
        $this->lastSignWarnings = [];
        $signedEvent = (new ESignSignedEventNotifier(
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
            ServiceContainer::getLogger(),
        ))->notifyAfterSign(
            $id,
            $this->_tableId,
            $this->_tableName,
            $userId,
            $isLock === SignatureIF::ESIGN_LOCK,
            $amendment,
            $data,
        );
        if ($signedEvent !== null) {
            $this->lastSignWarnings = $signedEvent->getWarnings();
        }

        return $id;
    }

    /**
     * Warnings collected from listeners after the last successful sign().
     *
     * @return list<string>
     */
    public function getLastSignWarnings(): array
    {
        return $this->lastSignWarnings;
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

        // Listeners may only tighten true -> false. Fail-open on listener errors.
        $tableId = (is_int($this->_tableId) || is_string($this->_tableId)) ? $this->_tableId : 0;
        $tableName = is_string($this->_tableName) ? $this->_tableName : '';
        return (new ESignVerifyEventNotifier(
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
            ServiceContainer::getLogger(),
        ))->notify($tableId, $tableName, $valid === true);
    }
}
