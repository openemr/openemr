<?php

/**
 * Decides whether the signed-in user may add an item to a list through the "Add" button of a
 * list field (library/ajax/addlistitem.php).
 *
 * The list must be one an Add button is shown for: a layout field of the "list with add" data
 * type, a list used by the address, telecom or related-person fields, or the employer and
 * subscriber state or country list when those globals select the "list with add" data type.
 * The user then needs the permission the button itself takes: lists/<list id> when that ACO
 * exists, otherwise lists/default. Patient Finder column lists hold column names the finder
 * turns into SQL, so only administrators may add to them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Lists;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PatientFinder\PatientFinderColumnList;

final readonly class ListItemAddPolicy
{
    /** Layout data type of a single-selection list with an Add button. */
    public const LIST_WITH_ADD_BUTTON = 26;

    private const ADDRESS_LISTS = ['address-uses', 'address-types', 'state', 'country'];

    private const TELECOM_LISTS = ['telecom_systems', 'telecom_uses'];

    /**
     * Lists that the address (54), telecom (55) and related-person (56) fields render with an
     * Add button, by the layout data type of the field. Each related person has its own address
     * and telecom forms.
     */
    private const FIELD_LISTS = [
        54 => self::ADDRESS_LISTS,
        55 => self::TELECOM_LISTS,
        56 => [
            'administrative_sex', 'related_person_relationship', 'related_person_role',
            ...self::ADDRESS_LISTS, ...self::TELECOM_LISTS,
        ],
    ];

    /**
     * Globals that give the data type and list of the employer and subscriber state and country.
     */
    private const GLOBAL_LISTS = [
        'state_data_type' => 'state_list',
        'country_data_type' => 'country_list',
    ];

    public function __construct(
        private ListItemAddLookup $lookup,
        private OEGlobalsBag $globals,
    ) {
    }

    public function allows(string $listId): bool
    {
        if ($listId === '') {
            return false;
        }
        if (PatientFinderColumnList::isColumnList($listId)) {
            return $this->lookup->userIsSuperuser();
        }
        if (!$this->hasAddButton($listId)) {
            return false;
        }
        $aco = $this->lookup->listAcoExists($listId) ? $listId : 'default';
        return $this->lookup->userHasListAco($aco);
    }

    private function hasAddButton(string $listId): bool
    {
        if ($this->lookup->layoutHasField(self::LIST_WITH_ADD_BUTTON, $listId)) {
            return true;
        }
        foreach (self::FIELD_LISTS as $dataType => $lists) {
            if (in_array($listId, $lists, true) && $this->lookup->layoutHasField($dataType)) {
                return true;
            }
        }
        foreach (self::GLOBAL_LISTS as $dataTypeKey => $listKey) {
            if (
                $this->globals->getInt($dataTypeKey) === self::LIST_WITH_ADD_BUTTON
                && $this->globals->getString($listKey) === $listId
            ) {
                return true;
            }
        }
        return false;
    }
}
