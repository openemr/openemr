<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("RsPatient.php");
/**
 * Defines a population of patients
 *
 * @implements Iterator<int, RsPatient>
 * @implements ArrayAccess<int, RsPatient>
 */
class RsPopulation implements Countable, Iterator, ArrayAccess
{
    private int $position = 0;
    /** @var array<int, RsPatient> */
    protected array $_patients = [];

    /*
     * initialize the patient population
     */
    public function __construct(array $patientIdArray)
    {
        foreach ($patientIdArray as $patientId) {
            $this->_patients[] = new RsPatient($patientId);
        }
    }

    /*
     * Countable Interface
     */
    public function count(): int
    {
        return count($this->_patients);
    }

    /*
     * Iterator Interface
     */
    public function rewind(): void
    {
        reset($this->_patients);
        $this->position = 0;
    }

    /**
     * @return RsPatient
     */
    public function current(): mixed
    {
        return $this->_patients[$this->position];
    }

    public function key(): mixed
    {
        return $this->position;
    }

    public function next(): void
    {
        ++$this->position;
    }

    public function valid(): bool
    {
        return isset($this->_patients[$this->position]);
    }


    /*
     * ArrayAccess Interface
     */
    public function offsetSet($offset, $value): void
    {
        if ($value instanceof CqmPatient) {
            if ($offset == "") {
                $this->_patients[] = $value;
            } else {
                $this->_patients[$offset] = $value;
            }
        } else {
            throw new Exception("Value must be an instance of RsPatient");
        }
    }

    public function offsetExists($offset): bool
    {
        return isset($this->_patients[$offset]);
    }

    public function offsetUnset($offset): void
    {
        unset($this->_patients[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        return $this->_patients[$offset] ?? null;
    }
}
