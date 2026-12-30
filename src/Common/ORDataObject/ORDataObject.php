<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\ORDataObject;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

class ORDataObject
{
    /**
     * @var array<string, list<string>>
     * Cache of raw enum values keyed by "table.field_name".
     * Stores cleaned values before blank/flip processing.
     */
    private static array $enumCache = [];

    // TODO: @adunsulag at some point we need to set this default to false
    // currently most objects assume we need to save when we call persist
    private $_isObjectModified = true;
    private $_throwExceptionOnError = false;

    /**
     * Fields that held a value when last loaded or saved. persist() writes an
     * empty value only for these, so an edit can clear a field without a
     * partial save blanking columns the object never loaded.
     *
     * @var array<string, true>
     */
    private array $fieldsLoadedWithValue = [];
    protected $_prefix;
    protected $_table;
    protected $_db;

    public function __construct($table = null, $prefix = null)
    {
        // default is to just die in SQL
        $this->setThrowExceptionOnError(false);
        // TODO: with testing we could probably remove the isset... but we will leave this here until there are more
        // unit tests saying this doesn't break subclass constructors
        if (isset($table)) {
            $this->_table = $table;
        }
        if (isset($prefix)) {
            $this->_prefix = $prefix;
        }

        $this->_db = OEGlobalsBag::getInstance()->get('adodb')['db'];
    }

    public function markObjectModified()
    {
        $this->_isObjectModified = true;
    }

    public function isObjectModified()
    {
        return $this->_isObjectModified;
    }

    protected function setIsObjectModified($isModified)
    {
        $this->_isObjectModified = $isModified;
    }

    /**
     * While locally this is truly a boolean return type, several subclasses
     * have overloaded persist() to return other types.
     */
    public function persist(): mixed
    {
        if (!$this->isObjectModified()) {
            return true;
        }

        $table = $this->_table;
        $prefix = $this->_prefix ?? '';
        if (!is_string($table) || !is_string($prefix)) {
            throw new \LogicException('ORDataObject::persist() needs a string table name and prefix');
        }
        $fields = QueryUtils::listTableFields($table);
        $db = get_db();
        $pkeys = $db->MetaPrimaryKeys($table);
        // An INSERT leaves out empty fields so the column defaults apply.
        // The UPDATE also writes the ones this object cleared since it loaded them.
        $insertColumns = [];
        $insertBinds = [];
        $updateColumns = [];
        $updateBinds = [];
        $withValue = [];

        foreach ($fields as $field) {
            $func = "get_" . $field;
            if (!is_callable([$this, $func])) {
                continue;
            }
            $val = $this->{$func}();

            if (in_array($field, $pkeys, true) && in_array($val, [null, '', '0', 0, 0.0, false], true)) {
                $last_id = QueryUtils::generateId();
                $this->{'set_' . $field}($last_id);
                $val = $last_id;
            }
            $val = self::normalizeForPersist($val);

            if ($val !== null && $val !== '') {
                $column = '`' . $field . '` = ?';
                $insertColumns[] = $column;
                $insertBinds[] = $val;
                $updateColumns[] = $column;
                $updateBinds[] = $val;
                $withValue[$field] = true;
                continue;
            }

            if (!array_key_exists($field, $this->fieldsLoadedWithValue)) {
                continue;
            }
            // A null clears only a nullable column; a NOT NULL column keeps its value, and stays tracked.
            if ($val === '') {
                $updateColumns[] = '`' . $field . '` = ?';
                $updateBinds[] = '';
            } elseif (in_array($field, QueryUtils::listNullableTableFields($table), true)) {
                $updateColumns[] = '`' . $field . '` = NULL';
            } else {
                $withValue[$field] = true;
            }
        }

        $sql = 'INSERT INTO ' . QueryUtils::escapeTableName($prefix . $table)
            . ' SET ' . implode(', ', $insertColumns)
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updateColumns);
        $binds = array_merge($insertBinds, $updateBinds);

        if ($this->_throwExceptionOnError) {
            QueryUtils::sqlStatementThrowException($sql, $binds);
        } else {
            sqlStatement($sql, $binds);
        }
        $this->fieldsLoadedWithValue = $withValue;
        return true;
    }

    /**
     * Converts a getter's value to the string persist() binds, or null for no
     * value: a DateTime becomes a datetime string, a bool 1 or 0.
     *
     * @throws \UnexpectedValueException for a value with no string form
     */
    private static function normalizeForPersist(mixed $val): ?string
    {
        if ($val === null || is_string($val)) {
            return $val;
        }
        if ($val instanceof \DateTimeInterface) {
            // Store to the second; fractional seconds would need a column declared with them.
            return $val->format('Y-m-d H:i:s');
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_int($val) || is_float($val) || $val instanceof \Stringable) {
            return (string) $val;
        }
        throw new \UnexpectedValueException('Cannot persist a value of type ' . get_debug_type($val));
    }

    /**
     * Records which of the given fields now hold a value, so a later persist()
     * can clear them. populate_array() calls this; a subclass that overrides
     * populate_array() without calling the parent must call it too.
     *
     * @param array<mixed> $results the row that was loaded, keyed by field name
     */
    protected function recordLoadedFields(array $results): void
    {
        foreach (array_keys($results) as $field) {
            if (!is_string($field)) {
                continue;
            }
            $getter = 'get_' . $field;
            if (!is_callable([$this, $getter])) {
                continue;
            }
            $val = $this->{$getter}();
            if ($val !== null && $val !== '') {
                $this->fieldsLoadedWithValue[$field] = true;
            } else {
                unset($this->fieldsLoadedWithValue[$field]);
            }
        }
    }

    public function populate()
    {
        $sql = "SELECT * from " . escape_table_name($this->_prefix . $this->_table) . " WHERE id = ?";
        $results = sqlQuery($sql, [strval($this->get_id())]);
        $this->populate_array($results);
    }

    public function populate_array($results)
    {
        if (is_array($results)) {
            foreach ($results as $field_name => $field) {
                $func = "set_" . $field_name;
                // Pass a stored '0' to its setter; skip only values that hold nothing.
                if (is_callable([$this, $func]) && !in_array($field, [null, '', []], true)) {
                    $this->{$func}($field);
                }
            }
            $this->recordLoadedFields($results);
        }
    }

    public function get_data_for_save()
    {
        $fields = QueryUtils::listTableFields($this->_table);
        foreach ($fields as $field) {
            $func = "get_" . $field;
            if (is_callable([$this, $func])) {
                $val = $this->{$func}();
                $values[$field] = $val;
            }
        }
        return $values;
    }

    public function shouldthrowExceptionOnError()
    {
        return $this->_throwExceptionOnError;
    }

    public function setThrowExceptionOnError($throwException)
    {
        $this->_throwExceptionOnError = $throwException;
    }

    /**
     * Helper function that loads enumerations from the database as an array.
     * Results are cached per table.field_name combination.
     *
     * @param string $field_name name of the enumeration in this object's table
     * @param bool   $blank      include an empty element at position 0 (default true)
     * @return array<string, int> values as name-to-index pairs
     */
    protected function loadEnum(string $field_name, bool $blank = true): array
    {
        if ($this->_table === null || $this->_table === '') {
            return [];
        }

        $cacheKey = $this->_table . '.' . $field_name;

        if (!array_key_exists($cacheKey, self::$enumCache)) {
            $cols = $this->_db->MetaColumns($this->_table);
            $rawEnums = [];

            if (is_array($cols) || ($cols && !$cols->EOF)) {
                foreach ($cols as $col) {
                    if ($col->name === $field_name && $col->type === 'enum') {
                        foreach ($col->enums as $enumValue) {
                            $rawEnums[] = str_replace("'", '', $enumValue);
                        }
                        break;
                    }
                }
            }

            self::$enumCache[$cacheKey] = $rawEnums;
        }

        $rawEnums = self::$enumCache[$cacheKey];

        if ($rawEnums === []) {
            return [];
        }

        $enum = $rawEnums;
        array_unshift($enum, ' ');

        if (!$blank) {
            unset($enum[0]);
        }

        return array_flip($enum);
    }

    /**
     * @param string $field_name name of the enumeration in this object's table
     * @param bool   $blank      include an empty element at position 0 (default true)
     * @return array<string, int> values as name-to-index pairs
     */
    #[\Deprecated('use loadEnum(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    protected function _load_enum(string $field_name, bool $blank = true): array // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->loadEnum($field_name, $blank);
    }

    public function utilityArray($obj_ar, $reverse = false, $blank = true, $name_func = "get_name", $value_func = "get_id"): array
    {
        $ar = [];
        if ($blank) {
            $ar[0] = " ";
        }

        if (!is_array($obj_ar)) {
            return $ar;
        }

        foreach ($obj_ar as $obj) {
            $ar[$obj->{$value_func}()] = $obj->{$name_func}();
        }

        if ($reverse) {
            $ar = array_flip($ar);
        }

        return $ar;
    }

    /**
     * @param mixed $obj_ar
     * @param mixed $reverse
     * @param mixed $blank
     * @param mixed $name_func
     * @param mixed $value_func
     * @return array<mixed>
     */
    #[\Deprecated('use utilityArray(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _utility_array($obj_ar, $reverse = false, $blank = true, $name_func = "get_name", $value_func = "get_id"): array // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->utilityArray($obj_ar, $reverse, $blank, $name_func, $value_func);
    }
}
