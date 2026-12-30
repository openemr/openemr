<?php

/**
 * The fee sheet sections above the line items that fold away, and which of them
 * start folded for the current user.
 *
 * The choice is saved per user under each section's _expand key, the same way as
 * the patient dashboard cards. A section the user never folded starts open.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Services\Globals\CollapsedSections;

final readonly class FeeSheetSections
{
    public const PRICE_LEVEL = 'fee_sheet_price_level_expand';
    public const SELECT_CODE = 'fee_sheet_select_code_expand';
    public const CODE_SEARCH = 'fee_sheet_code_search_expand';

    private const ALL = [self::PRICE_LEVEL, self::SELECT_CODE, self::CODE_SEARCH];

    /**
     * @param bool $searched the page is the answer to a code search, so its results must show
     */
    public function __construct(
        private CollapsedSections $collapsed,
        private bool $searched,
    ) {
    }

    public static function forCurrentUser(bool $searched): self
    {
        return new self(CollapsedSections::forCurrentUser(self::ALL), $searched);
    }

    /**
     * Whether a section starts folded. Search results open the search section
     * for this page only; the saved choice is kept for the next visit.
     */
    public function isCollapsed(string $section): bool
    {
        if ($section === self::CODE_SEARCH && $this->searched) {
            return false;
        }

        return $this->collapsed->isCollapsed($section);
    }
}
