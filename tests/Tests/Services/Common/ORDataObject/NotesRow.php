<?php

/**
 * A bare ORDataObject over the notes table for ORDataObjectPersistClearTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\ORDataObject;

use OpenEMR\Common\ORDataObject\ORDataObject;

/**
 * A bare ORDataObject over the notes table, whose setters accept any value,
 * so the tests control exactly what persist() sees.
 */
final class NotesRow extends ORDataObject
{
    private mixed $id = null;
    private mixed $foreign_id = null;
    private mixed $note = null;
    private mixed $owner = null;
    private mixed $date = null;

    public function __construct()
    {
        parent::__construct('notes');
    }

    public function get_id(): mixed
    {
        return $this->id;
    }

    public function set_id(mixed $id): void
    {
        $this->id = $id;
    }

    public function get_foreign_id(): mixed
    {
        return $this->foreign_id;
    }

    public function set_foreign_id(mixed $foreignId): void
    {
        $this->foreign_id = $foreignId;
    }

    public function get_note(): mixed
    {
        return $this->note;
    }

    public function set_note(mixed $note): void
    {
        $this->note = $note;
    }

    public function get_owner(): mixed
    {
        return $this->owner;
    }

    public function set_owner(mixed $owner): void
    {
        $this->owner = $owner;
    }

    public function get_date(): mixed
    {
        return $this->date;
    }

    public function set_date(mixed $date): void
    {
        $this->date = $date;
    }
}
