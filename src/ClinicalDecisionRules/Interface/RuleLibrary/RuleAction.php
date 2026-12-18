<?php

/**
 * Clinical decision rule action
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleTemplateExtension;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleAction
 *
 * @author aron
 */
class RuleAction
{
    public $guid;
    public $id;
    public $category;
    public $categoryLbl;
    public $item;
    public $itemLbl;
    public $reminderLink;
    public $reminderMessage;
    public $customRulesInput;
    public $groupId;
    public $targetCriteria;

    public function __construct()
    {
    }

    public function getTitle(): string
    {
        return RuleTemplateExtension::getLabel($this->category, 'rule_action_category') . " - " . RuleTemplateExtension::getLabel($this->item, 'rule_action');
    }

    public function getCategoryLabel()
    {
        if (!$this->categoryLbl) {
            $this->categoryLbl = RuleTemplateExtension::getLabel($this->category, 'rule_action_category');
        }

        return $this->categoryLbl;
    }

    public function getItemLabel()
    {
        if (!$this->itemLbl) {
            $this->itemLbl = RuleTemplateExtension::getLabel($this->item, 'rule_action');
        }

        return $this->itemLbl;
    }
}
