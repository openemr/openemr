<?php

/**
 * Limits a query that reads across encounters to what was recorded in encounters the user may open.
 *
 * EncounterSensitivityGuard answers for one encounter. This is the same rule as a search field, for
 * a patient's history and other reads that span encounters. A record in no encounter, or in one with
 * no sensitivity, stays in the results.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Services\Search\CompositeSearchField;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\StringSearchField;

final readonly class EncounterSensitivityFilter
{
    /**
     * @param ?list<string> $allowed the sensitivities the user holds; null when the user may open any
     */
    private function __construct(private ?array $allowed)
    {
    }

    /**
     * The filter for the signed-in user's `sensitivities` ACL.
     */
    public static function forSignedInUser(): self
    {
        // A superuser may open every encounter, even one whose sensitivity is no longer in the ACL.
        if (AclMain::aclCheckCore('admin', 'super')) {
            return self::allowingAll();
        }
        $sensitivities = array_map(strval(...), array_keys(AclExtended::aclGetSensitivities()));
        return self::allowing(...array_filter(
            $sensitivities,
            static fn(string $sensitivity): bool => AclMain::aclCheckCore('sensitivities', $sensitivity),
        ));
    }

    public static function allowing(string ...$sensitivities): self
    {
        return new self(array_values($sensitivities));
    }

    public static function allowingAll(): self
    {
        return new self(null);
    }

    /**
     * The condition on `form_encounter.sensitivity`, to add to a service's search with AND. For
     * hand-written SQL, SearchFieldStatementResolver::getStatementForSearchField() turns it into a
     * fragment with bound values.
     *
     * @param string $column the sensitivity column as the query names it; NULL when the record has no encounter
     */
    public function searchField(string $column = 'sensitivity'): ISearchField
    {
        $field = new CompositeSearchField($column, [], false);
        $field->addChild(new StringSearchField($column, ['true'], SearchModifier::MISSING));
        if ($this->allowed === null) {
            $field->addChild(new StringSearchField($column, ['false'], SearchModifier::MISSING));
        } elseif ($this->allowed !== []) {
            $field->addChild(new StringSearchField($column, $this->allowed, SearchModifier::EXACT));
        }
        return $field;
    }
}
