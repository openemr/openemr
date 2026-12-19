<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\Code;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CodeManager
 *
 * @author aron
 */
class CodeManager
{
    const SQL_SELECT =
        "SELECT id,
            code,
            code_text,
            code_types.ct_key as code_type
       FROM codes JOIN code_types on codes.code_type = code_types.ct_id";

    const SQL_WHERE_SEARCH =
        "WHERE id LIKE ? OR code_text LIKE ? OR code_text_short LIKE ? OR code LIKE ? OR code_types.ct_key LIKE ?";

    const SQL_WHERE_GET =
        "WHERE id = ?";


    public function __construct()
    {
    }

    /**
     * Returns an array of Code
     * @param string $searchTerm
     * @return Code[]
     */
    public function search($searchTerm): array
    {
        $stmt = sqlStatement(
            self::SQL_SELECT . " " . self::SQL_WHERE_SEARCH,
            ["%$searchTerm%", "%$searchTerm%", "%$searchTerm%", "%$searchTerm%", "%$searchTerm%"]
        );

        $codes = [];

        for ($iter = 0; $row = sqlFetchArray($stmt); $iter++) {
            $code = new Code($row['id'], $row['code'], $row['code_text'], $row['code_type']);
            array_push($codes, $code);
        }

        return $codes;
    }

    /**
     * @return Code
     */
    public function get($id)
    {
        $row = sqlQuery(self::SQL_SELECT . " " . self::SQL_WHERE_GET, [$id]);
        if (!$row) {
            return null;
        }
        return new Code($row['id'], $row['code'], $row['code_text'], $row['code_type']);
    }
}
