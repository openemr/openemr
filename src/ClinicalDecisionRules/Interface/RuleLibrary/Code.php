<?php

/**
 * Clinical decision rule code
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
 * Description of Code
 *
 * @author aron
 */
class Code
{
    public function __construct(public $id, public $code, public $text, public $codeType)
    {
    }

    public function display(): string
    {
        return $this->codeType . ":" . $this->id . " - " . $this->code . " " . $this->text;
    }
}
