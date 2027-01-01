<?php

/**
 * Functions that read and write the forms registry.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\InfoTxt;
use OpenEMR\Core\OEGlobalsBag;

function isValidFormDirectory(mixed $directory, ?string $formsRoot = null): bool
{
    if (!is_string($directory) || Preg::match('/\A[A-Za-z0-9_-]+\z/', $directory) !== 1) {
        return false;
    }
    if (in_array($directory, ['LBF', 'CVS'], true)) {
        return false;
    }
    $base = realpath($formsRoot ?? (OEGlobalsBag::getInstance()->getSrcDir() . '/../interface/forms'));
    if ($base === false || !is_dir($base)) {
        return false;
    }
    $target = realpath($base . '/' . $directory);
    return $target !== false && is_dir($target) && str_starts_with($target, $base . DIRECTORY_SEPARATOR);
}

function registerForm($directory, $sql_run = 0, $unpackaged = 1, $state = 0)
{
    if (!is_string($directory) || !isValidFormDirectory($directory)) {
        return false;
    }
    $check = sqlQuery("select state from registry where directory=?", [$directory]);
    if ($check == false) {
        $info = InfoTxt::read(OEGlobalsBag::getInstance()->getSrcDir() . "/../interface/forms/$directory/info.txt");
        $name = $info->name ?? $directory;
        $category = $info->category ?? 'Miscellaneous';

        return sqlInsert("insert into registry set
			name=?,
			state=?,
			directory=?,
			sql_run=?,
            unpackaged=?,
            category=?,
			date=NOW()
		", [$name, $state, $directory, $sql_run, $unpackaged, $category]);
    }

    return false;
}

function updateRegistered($id, $mod)
{
    return sqlInsert("update registry set $mod, date=NOW() where id=?", [$id]);
}

/**
 * @param string $state
 * @param string $limit
 * @param string $offset
 * @param string $encounterType all|patient|therapy_group
 */
function getRegistered($state = "1", $limit = "unlimited", $offset = "0", $encounterType = 'all')
{
    $sql = "select * from registry where state like ? ";
    $sqlBindArray = [$state];
    if ($encounterType !== 'all') {
        switch ($encounterType) {
            case 'patient':
                $sql .= 'AND patient_encounter = 1 ';
                break;
            case 'therapy_group':
                $sql .= 'AND therapy_group_encounter = 1 ';
                break;
        }
    }
    $sql .= "order by priority, name ";
    if ($limit != "unlimited") {
        $sql .= " LIMIT ? OFFSET ?";
        array_push($sqlBindArray, (is_numeric($limit) ? (int) $limit : 0), (is_numeric($offset) ? (int) $offset : 0));
    }

    return QueryUtils::fetchRecords($sql, $sqlBindArray);
}

function getRegistryEntry($id, $cols = "*")
{
    $sql = "select " . escape_sql_column_name(process_cols_escape($cols), ['registry']) . " from registry where id=?";
    return sqlQuery($sql, [$id]);
}

function getRegistryEntryByDirectory($directory, $cols = "*")
{
    $sql = "select " . escape_sql_column_name(process_cols_escape($cols), ['registry']) . " from registry where directory = ?";
    return sqlQuery($sql, $directory);
}

function installSQL($dir): bool
{
    $sqltext = $dir . "/table.sql";
    if ($sqlarray = @file($sqltext)) {
        $sql = implode("", $sqlarray);
        $sqla = explode(";", $sql);
        foreach ($sqla as $sqlq) {
            if (strlen($sqlq) > 5) {
                sqlStatement(rtrim("$sqlq"));
            }
        }

        return true;
    }
    return false;
}


/*
 * is a form registered
 *  (optional - and active)
 * in the database?
 *
 * NOTE - sometimes the Name of a form has a line-break at the end, thus this function might be better
 *
 *  INPUT =   directory => form directory
 *            state => 0=inactive / 1=active
 *  OUTPUT = true or false
 */
function isRegistered($directory, $state = 1): bool
{
    $sql = "select id from registry where directory=? and state=?";
    $result = sqlQuery($sql, [$directory, $state]);
    return is_array($result);
}

function getTherapyGroupCategories(): array
{
    return [''];
}

// This gets an array including both standard and LBF visit form types,
// one row per form type, sorted by category, priority, is lbf, name.
//
function getFormsByCategory($state = '1', $lbfonly = false): array
{
    global $attendant_type;
    $all = [];
    if (!$lbfonly) {
        // First get the traditional form types from the registry table.
        // form_foreign_id identifies which questionnaire a questionnaire_assessments row
        // stands for; every such row shares one directory, so callers that need to tell
        // them apart have nothing else to key on.
        $sql = "SELECT category, nickname, name, state, directory, id, sql_run, " .
            "unpackaged, date, priority, aco_spec, form_foreign_id FROM registry WHERE ";
        if (($attendant_type ?? 'pid') == 'pid') {
            $sql .= "patient_encounter = 1 AND ";
        } else {
            $sql .= "therapy_group_encounter = 1 AND ";
        }
        $sql .= "state LIKE ? ORDER BY category, priority, name";
        $res = sqlStatement($sql, [$state]);
        if ($res) {
            while ($row = sqlFetchArray($res)) {
                // Flag this entry as not LBF
                $row['LBF'] = false;
                $all[] = $row;
            }
        }
    }

    // Merge LBF form types into the registry array of form types.
    // Note that the mapping value is used as the category name.
    $lres = sqlStatement(
        "SELECT * FROM layout_group_properties " .
        "WHERE grp_form_id LIKE 'LBF%' AND grp_group_id = '' AND grp_activity = 1 " .
        "ORDER BY grp_mapping, grp_seq, grp_title"
    );
    while ($lrow = sqlFetchArray($lres)) {
        $rrow = [];
        $rrow['category']  = $lrow['grp_mapping'] ?: 'Clinical';
        $rrow['name']      = $lrow['grp_title'];
        $rrow['nickname']  = $lrow['grp_title'];
        $rrow['directory'] = $lrow['grp_form_id']; // should start with LBF
        $rrow['priority']  = $lrow['grp_seq'];
        $rrow['aco_spec']  = $lrow['grp_aco_spec'];
        $rrow['LBF']       = true; // Flag this form as LBF
        $all[] = $rrow;
    }

    // Sort by category, priority, is lbf, name.
    usort($all, function (array $a, array $b) {
        // Anonymous functions supported as of PHP 5.3. Yay!
        if ($a['category'] == $b['category']) {
            if ($a['priority'] == $b['priority']) {
                if ($a['LBF'] == $b['LBF']) {
                    $name1 = $a['nickname'] ?: $a['name'];
                    $name2 = $b['nickname'] ?: $b['name'];
                    return $name1 <=> $name2;
                }
                // Sort LBF with the same priority after standard forms
                return $b['LBF'] ? -1 : 1;
            }
            return $a['priority'] < $b['priority'] ? -1 : 1;
        }
        return $a['category'] < $b['category'] ? -1 : 1;
    });
    return $all;
}
