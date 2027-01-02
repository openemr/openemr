<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

/**
 * What the import will do with one source row.
 */
enum RowAction
{
    /** Write a new OpenEMR record */
    case Insert;
    /** Match the row to the one OpenEMR record that already holds it */
    case Link;
    /** An earlier batch already imported this source id */
    case Skip;
    /** More than one OpenEMR record matches, so the row needs a decision */
    case Ambiguous;
    /** The row has errors */
    case Invalid;

    /**
     * Whether a real run must refuse to start while any row has this action.
     */
    public function blocksRun(): bool
    {
        return match ($this) {
            self::Insert, self::Link, self::Skip => false,
            self::Ambiguous, self::Invalid => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Insert => 'insert',
            self::Link => 'link to existing',
            self::Skip => 'already imported',
            self::Ambiguous => 'ambiguous',
            self::Invalid => 'invalid',
        };
    }
}
