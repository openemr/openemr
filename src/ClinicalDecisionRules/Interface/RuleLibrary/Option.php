<?php

/**
 * Clinical decision rule option
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\Option
 *
 * @author aron
 */
class Option
{
    public function __construct(public $id, public $label)
    {
    }
}
