<?php

/**
 * Form implementation of SignableIF interface, which represents an
 * object that can be signed, locked and/or amended.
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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/DbRow/Signable.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/SignableIF.php';

class FormSignable extends DbRowSignable implements SignableIF
{
    public function __construct(protected $_formId, protected $_formDir, protected $_encounterId)
    {
        parent::__construct($this->_formId, 'forms');
    }

    protected function getLastLockHash()
    {
        $hash = null;
        if ($this->isLocked()) {
            // Check to see if there was an explicit lock hash
            $hash = parent::getLastLockHash();

            // If there was no explicit lock hash, then we must have been locked because
            // our encounter was locked, so get our last hash
            if ($hash === null) {
                $statement = "SELECT E.tid, E.table, E.hash FROM esign_signatures E ";
                $statement .= "WHERE E.tid = ? AND E.table = ? ";
                $statement .= "ORDER BY E.datetime DESC LIMIT 1";
                $row = sqlQuery($statement, [ $this->_tableId, $this->_tableName ]);
                $hash = null;
                if ($row && isset($row['hash'])) {
                    $hash = $row['hash'];
                }
            }
        }

        return $hash;
    }

    /**
     * Check to see if this table is locked (read-only)
     *
     * A form is locked if it has a lock entry in the esign_signatures
     * table, or if it's encounter is locked.
     *
     * @see \ESign\DbRowSignable::isLocked()
     */
    public function isLocked()
    {
        // Initialize to false and check individual form
        $locked = false;
        if (OEGlobalsBag::getInstance()->getBoolean('lock_esign_individual')) {
            $locked = parent::isLocked();
        }

        // Check the "parent" encounter if signing is allowed at encounter level
        if (!$locked && OEGlobalsBag::getInstance()->getBoolean('lock_esign_all')) {
            $statement = "SELECT E.is_lock FROM esign_signatures E ";
            $statement .= "WHERE E.tid = ? AND E.table = ? AND E.is_lock = ? ";
            $statement .= "ORDER BY E.datetime DESC LIMIT 1";
            $row = sqlQuery($statement, [ $this->_encounterId, 'form_encounter', SignatureIF::ESIGN_LOCK ]);
            if ($row && $row['is_lock'] == SignatureIF::ESIGN_LOCK) {
                $locked = true;
            }
        }

        return $locked;
    }

    /**
     * Get the data in an array for this form.
     *
     * First, we check the forms table to get the row id in the
     * specific table. Then we get the row of data from the specific
     * form_* table.
     *
     * @see SignableIF::getData()
     */
    public function getData(): array
    {
      // Use default standards based on formdir value
      // Exceptions are specified in formdir_keys list
        $row = sqlQuery(
            "SELECT title FROM list_options WHERE list_id = ? AND option_id = ? AND activity = 1",
            ['formdir_keys', $this->_formDir]
        );
        if (isset($row['title'])) {
            $excp = json_decode("{" . $row['title'] . "}");
        }

        $tbl = ($excp->tbl ?? "form_" . $this->_formDir);

        // eye form fix
        if ($tbl == 'form_eye_mag') {
            $tbl = 'form_eye_base';
        }

        $id = ($excp->id ?? 'id');
        $limit = ($excp->limit ?? 1);

      // Get form data based on key from forms table
        $sql = sprintf(
            "SELECT fd.* FROM %s fd
      		INNER JOIN forms f ON fd.%s = f.form_id
      		WHERE f.id = ?",
            escape_table_name($tbl),
            escape_sql_column_name($id, [$tbl])
        );
        $sqlBindArray = [ $this->_formId ];
        if ($limit != '*') {
            $sql .= ' LIMIT ?';
            $sqlBindArray[] = (is_numeric($limit) ? (int) $limit : 0);
        }

        $rows = QueryUtils::fetchRecords($sql, $sqlBindArray);
        if (count($rows) === 1) { // maintain legacy hash
            return $rows[0];
        }

        return $rows;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(FormSignable::class, 'ESign\\Form_Signable');
