<?php

/**
 * Clinical decision rule simple text criteria
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaSimpleText
 *
 * @author aron
 */
abstract class RuleCriteriaSimpleText extends RuleCriteria
{
    public function __construct(public $title, public $value)
    {
    }

    public function getRequirements()
    {
        return $this->value;
    }

    public function getTitle()
    {
        return $this->title;
    }

    public function getView()
    {
        return "simple_text_criteria.php";
    }

    public function updateFromRequest()
    {
        parent::updateFromRequest();
        $value = Common::post("fld_value");
        $this->value = $value;
    }
}
