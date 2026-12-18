<?php

/**
 * Clinical decision rule allergy criteria
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaSimpleText;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaMedication
 *
 * @author aron
 */
class RuleCriteriaAllergy extends RuleCriteriaSimpleText
{
    public function __construct($title, $value = '')
    {
        parent::__construct($title, $value);
    }

    public function getDbView()
    {
        $dbView = parent::getDbView();

        $dbView->method = "lists";
        $dbView->methodDetail = "allergy";
        $dbView->value = $this->value;
        return $dbView;
    }
}
