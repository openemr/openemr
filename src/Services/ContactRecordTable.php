<?php

/**
 * The tables whose rows belong to one contact
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

enum ContactRecordTable: string
{
    case Address = 'contact_address';
    case Telecom = 'contact_telecom';
    case Relation = 'contact_relation';

    /** The submitted form field that holds a row's id. */
    public function idField(): string
    {
        return match ($this) {
            self::Address => 'contact_address_id',
            self::Telecom => 'contact_telecom_id',
            self::Relation => 'owner_contact_relation_id',
        };
    }
}
