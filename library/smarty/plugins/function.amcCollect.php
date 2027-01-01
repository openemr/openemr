<?php

/**
 * amcCollect() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Smarty {amcCollect} function plugin
 *
 * Type:     function<br />
 * Name:     amcCollect<br />
 * Purpose:  amcCollect in OpenEMR - Smarty templates<br />
 *
 * @param array<string, mixed> $params
 * @param Smarty $smarty
 */

function smarty_function_amcCollect($params, &$smarty): void
{
    $amc_id = $params['amc_id'];
        $patient_id = $params['patient_id'];
        $object_category = $params['object_category'];
        $object_id = $params['object_id'];

    $returnArray = amcCollect($amc_id, $patient_id, $object_category, $object_id);
        $smarty->assign('amcCollectReturn', $returnArray);
}

/* vim: set expandtab: */
