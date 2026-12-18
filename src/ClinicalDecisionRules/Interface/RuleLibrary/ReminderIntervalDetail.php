<?php

/**
 * Clinical decision rule reminder interval detail
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalRange;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalType;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\TimeUnit;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalDetail
 *
 * @author aron
 */
class ReminderIntervalDetail
{
    /**
     *
     * @param ReminderIntervalType $intervalType
     * @param ReminderIntervalRange $intervalRange
     * @param int $amount
     * @param TimeUnit $timeUnit
     */
    public function __construct(public $intervalType, public $intervalRange, public $amount, public $timeUnit)
    {
    }

    public function display(): string
    {
        $display = $this->intervalRange->lbl . ": "
            . $this->amount . " " . $this->timeUnit->lbl;
        return $display;
    }
}
