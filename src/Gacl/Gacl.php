<?php

/**
 * Gacl class - phpGACL main class
 *
 * Original code from phpGACL - Generic Access Control List
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Mike Benoit <ipso@snappymail.ca>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2002-2003 Mike Benoit <ipso@snappymail.ca>
 * @copyright Copyright (c) 2020 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html GNU Lesser General Public License 2.1
 */

namespace OpenEMR\Gacl;

use OpenEMR\BC\{
    DatabaseConnectionFactory,
    DatabaseConnectionOptions,
};
use OpenEMR\Core\OEGlobalsBag;

/*
 * Path to ADODB.
 */

if (!defined('ADODB_DIR')) {
    define('ADODB_DIR', __DIR__ . '/../vendor/adodb/adodb-php');
}

class Gacl
{
    /*
    --- phpGACL Configuration path/file ---
    */
    private $config_file = '';

    /*
    --- Private properties ---
    */
    /** Enables Debug output if true */
    private bool $_debug = false;

    /*
    --- Database configuration. ---
    */
    /**  Prefix for all the phpgacl tables in the database */
    public string $_db_table_prefix = 'gacl_';

    /** @var \ADOConnection An ADODB database connector object */
    private $_db;

    /** @var \ADOConnection An ADODB database connector object */
    public $db;

    /** @var int Number of items to display per page */
    protected int $_items_per_page = 100;

    /** @var int Maximum number of items to display in a select box */
    protected int $_max_select_box_items = 100;

    /** @var int Maximum number of items to return in a search */
    protected int $_max_search_return_items = 100;

    /** A switch to put acl_check into '_group_' mode */
    private string $_group_switch = '_group_';

    /**
     * @param array<string, mixed>|null $options An array of options to override the class defaults
     */
    public function __construct($options = null)
    {
        $available_options = ['db','debug','items_per_page','max_select_box_items','max_search_return_items','db_table_prefix'];

        // Values supplied in $options array overwrite those in the config file.
        if (file_exists($this->config_file)) {
                $config = parse_ini_file($this->config_file);

            if (is_array($config)) {
                    $gacl_options = array_merge($config, $options ?? []);
            }

                unset($config);
        }

        if (is_array($options)) {
            foreach ($options as $key => $value) {
                $this->debug_text("Option: $key");

                if (in_array($key, $available_options, true)) {
                    $this->debug_text("Valid Config options: $key");
                    // AI / Claude Code refactored to solve phpstan reported issue
                    $stringVal = is_scalar($value) ? (string) $value : '';
                    $intVal = is_numeric($value) ? (int) $value : 0;
                    match ($key) {
                        'db' => $value instanceof \ADOConnection ? $this->_db = $value : null,
                        'debug' => $this->_debug = (bool) $value,
                        'items_per_page' => $this->_items_per_page = $intVal,
                        'max_select_box_items' => $this->_max_select_box_items = $intVal,
                        'max_search_return_items' => $this->_max_search_return_items = $intVal,
                        default => $this->_db_table_prefix = $stringVal,
                    };
                    // End of AI / Claude Code refactor
                } else {
                    $this->debug_text("ERROR: Config option: $key is not a valid option");
                }
            }
        }

        $bag = OEGlobalsBag::getInstance();
        $site = $bag->getString('OE_SITE_DIR');
        $dbConfig = DatabaseConnectionOptions::forSite($site);

        $persistent = DatabaseConnectionFactory::detectConnectionPersistenceFromGlobalState();
        $db = DatabaseConnectionFactory::createAdodb($dbConfig, persistent: $persistent);

        // fixme: just read this straight out of $options arg
        if (is_object($this->_db)) {
            $this->db = &$this->_db;
        } else {
            $this->db = $db;
            // Use NUM for slight performance/memory reasons.
            $this->db->SetFetchMode(ADODB_FETCH_NUM);

            if (!empty(OEGlobalsBag::getInstance()->get('debug_ssl_mysql_connection'))) {
                error_log("CHECK SSL CIPHER IN GACL ADODB: " . htmlspecialchars(print_r($this->db->Execute("SHOW STATUS LIKE 'Ssl_cipher';")->fields, true), ENT_QUOTES));
            }
        }
        $this->db->debug = $this->_debug;
    }

    /**
     * Prints debug text if debug is enabled.
     *
     * @param string $text THe text to output
     * @return bool Always returns true
     */
    public function debug_text($text): bool
    {

        if ($this->_debug) {
            echo "$text<br />\n";
        }

        return true;
    }

    /**
     * Prints database debug text if debug is enabled.
     *
     * @param string $function_name The name of the function calling this method
     * @return string Returns an error message
     */
    public function debug_db($function_name = '')
    {
        if ($function_name != '') {
            $function_name .= ' (): ';
        }

        return $this->debug_text($function_name . 'database error: ' . $this->db->ErrorMsg() . ' (' . $this->db->ErrorNo() . ')');
    }

    /**
     * Check if the current user has a given type or types of access to an access control object.
     *
     * Implemented as a wrapper of acl_query().
     * This function exists simply to return TRUE/FALSE accordingly.
     *
     * @param string $aco_section_value The ACO section value
     * @param string $aco_value The ACO value
     * @param string $aro_section_value The ARO section value
     * @param string $aro_value The ARO value
     * @param string $axo_section_value The AXO section value (optional)
     * @param string $axo_value The AXO section value (optional)
     * @param int $root_aro_group The group id of the ARO (optional)
     * @param int $root_axo_group The group id of the AXO (optional)
     * @return bool true if the check succeeds, false if not.
     */
    public function acl_check($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value = null, $axo_value = null, $root_aro_group = null, $root_axo_group = null)
    {
        $acl_result = $this->acl_query($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value, $axo_value, $root_aro_group, $root_axo_group);

        return $acl_result['allow'] ?? null;
    }

    /**
     * Wraps the actual acl_query() function.
     *
     * Quick access to the return value of an ACL.
     *
     * @param string $aco_section_value The ACO section value
     * @param string $aco_value The ACO value
     * @param string $aro_section_value The ARO section value
     * @param string $aro_value The ARO section
     * @param string $axo_section_value The AXO section value (optional)
     * @param string $axo_value The AXO section value (optional)
     * @param int $root_aro_group The group id of the ARO (optional)
     * @param int $root_axo_group The group id of the AXO (optional)
     * @return string The return value of the ACL
     */
    public function acl_return_value($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value = null, $axo_value = null, $root_aro_group = null, $root_axo_group = null)
    {
        $acl_result = $this->acl_query($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value, $axo_value, $root_aro_group, $root_axo_group);

        return $acl_result['return_value'] ?? null;
    }

    /**
     * Handles ACL lookups over arrays of AROs
     *
     * @param string $aco_section_value The ACO section value
     * @param string $aco_value The ACO value
     * @param array $aro_array An named array of arrays, each element in the format aro_section_value=>array(aro_value1,aro_value1,...)
     * @return mixed The same data format as inputted.
     */
    public function acl_check_array($aco_section_value, $aco_value, $aro_array)
    {
        /*
            Input Array:
                Section => array(Value, Value, Value),
                Section => array(Value, Value, Value)

         */

        if (!is_array($aro_array)) {
            $this->debug_text("acl_query_array(): ARO Array must be passed");
            return false;
        }

        foreach ($aro_array as $aro_section_value => $aro_value_array) {
            foreach ($aro_value_array as $aro_value) {
                $this->debug_text("acl_query_array(): ARO Section Value: $aro_section_value ARO VALUE: $aro_value");

                if ($this->acl_check($aco_section_value, $aco_value, $aro_section_value, $aro_value)) {
                    $this->debug_text("acl_query_array(): ACL_CHECK True");
                    $retarr[$aro_section_value][] = $aro_value;
                } else {
                    $this->debug_text("acl_query_array(): ACL_CHECK False");
                }
            }
        }

        return $retarr;
    }

    /**
     * The Main function that does the actual ACL lookup.
     *
     * @param string $aco_section_value The ACO section value
     * @param string $aco_value The ACO value
     * @param string $aro_section_value The ARO section value
     * @param string $aro_value The ARO value
     * @param string $axo_section_value The AXO section value (optional)
     * @param string $axo_value The AXO value (optional)
     * @param string $root_aro_group The value of the ARO group (optional)
     * @param string $root_axo_group The value of the AXO group (optional)
     * @param bool $debug Debug the operation if true (optional)
     * @param bool $return_all Option to return all applicable ACL's rather than just one. (optional) (Added by OpenEMR)
     * @return array<array-key, mixed>|false Returns as much information as possible about the ACL so other functions can trim it down and omit unwanted data.
     */
    public function acl_query($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value = null, $axo_value = null, $root_aro_group = null, $root_axo_group = null, $debug = null, $return_all = false)
    {
        return $this->queryRules(
            $aco_section_value,
            $aco_value,
            $aro_section_value,
            $aro_value,
            $axo_section_value,
            $axo_value,
            $root_aro_group,
            $root_axo_group,
            $debug,
            $return_all
        );
    }

    /**
     * Only for the deny-overrides evaluator, which consumes every matching rule.
     *
     * @param string $section
     * @param string $value
     * @param string $user
     * @return array<array-key, mixed>|false
     */
    public function rulesForDecision($section, $value, $user): array|false
    {
        return $this->queryRules($section, $value, 'users', $user, return_all: true, ordered: false);
    }

    /**
     * @param string $aco_section_value
     * @param string $aco_value
     * @param string $aro_section_value
     * @param string $aro_value
     * @param string|null $axo_section_value
     * @param string|null $axo_value
     * @param string|null $root_aro_group
     * @param string|null $root_axo_group
     * @param bool|null $debug
     * @param bool $return_all
     * @return array<array-key, mixed>|false
     */
    private function queryRules($aco_section_value, $aco_value, $aro_section_value, $aro_value, $axo_section_value = null, $axo_value = null, $root_aro_group = null, $root_axo_group = null, $debug = null, $return_all = false, bool $ordered = true): array|false
    {

        $retarr = false;

            /*
             * Grab all groups mapped to this ARO/AXO
             */
            $aro_group_ids = $this->acl_get_groups($aro_section_value, $aro_value, $root_aro_group, 'ARO');

        if (is_array($aro_group_ids) && !empty($aro_group_ids)) {
            $sql_aro_group_ids = implode(',', $aro_group_ids);
        }

        if ($axo_section_value != '' && $axo_value != '') {
            $axo_group_ids = $this->acl_get_groups($axo_section_value, $axo_value, $root_axo_group, 'AXO');

            if (is_array($axo_group_ids) && !empty($axo_group_ids)) {
                $sql_axo_group_ids = implode(',', $axo_group_ids);
            }
        }

            /*
             * This query is where all the magic happens.
             * The ordering is very important here, as well very tricky to get correct.
             * Currently there can be  duplicate ACLs, or ones that step on each other toes. In this case, the ACL that was last updated/created
             * is used; unless the $return_all parameter is set to TRUE, then will return the entire array of applicable ACL information (this
                         * option was added by OpenEMR)
             *
             * This is probably where the most optimizations can be made.
             */

            $order_by = [];

            $query = '
					SELECT		a.id,a.allow,a.return_value
					FROM		' . $this->_db_table_prefix . 'acl a
					LEFT JOIN 	' . $this->_db_table_prefix . 'aco_map ac ON ac.acl_id=a.id';

        if ($aro_section_value != $this->_group_switch) {
            $query .= '
					LEFT JOIN	' . $this->_db_table_prefix . 'aro_map ar ON ar.acl_id=a.id';
        }

        if ($axo_section_value != $this->_group_switch) {
            $query .= '
					LEFT JOIN	' . $this->_db_table_prefix . 'axo_map ax ON ax.acl_id=a.id';
        }

            /*
             * if there are no aro groups, don't bother doing the join.
             */
        if (isset($sql_aro_group_ids)) {
            $query .= '
					LEFT JOIN	' . $this->_db_table_prefix . 'aro_groups_map arg ON arg.acl_id=a.id
					LEFT JOIN	' . $this->_db_table_prefix . 'aro_groups rg ON rg.id=arg.group_id';
        }

            // this join is necessary to weed out rules associated with axo groups
            $query .= '
					LEFT JOIN	' . $this->_db_table_prefix . 'axo_groups_map axg ON axg.acl_id=a.id';

            /*
             * if there are no axo groups, don't bother doing the join.
             * it is only used to rank by the level of the group.
             */
        if (isset($sql_axo_group_ids)) {
            $query .= '
					LEFT JOIN	' . $this->_db_table_prefix . 'axo_groups xg ON xg.id=axg.group_id';
        }

            // Move the below line to the LEFT JOIN above for PostgreSQL's sake.
            // AND   ac.acl_id=a.id
            $query .= '
					WHERE		a.enabled=1
						AND		(ac.section_value=' . $this->db->Quote($aco_section_value) . ' AND ac.value=' . $this->db->Quote($aco_value) . ')';

            // if we are querying an aro group
        if ($aro_section_value == $this->_group_switch) {
            // if acl_get_groups did not return an array
            if (!isset($sql_aro_group_ids)) {
                $this->debug_text('acl_query(): Invalid ARO Group: ' . $aro_value);
                return false;
            }

            $query .= '
						AND		rg.id IN (' . $sql_aro_group_ids . ')';

            $order_by[] = '(rg.rgt-rg.lft) ASC';
        } else {
            $query .= '
						AND		((ar.section_value=' . $this->db->Quote($aro_section_value) . ' AND ar.value=' . $this->db->Quote($aro_value) . ')';

            if (isset($sql_aro_group_ids)) {
                $query .= ' OR rg.id IN (' . $sql_aro_group_ids . ')';

                $order_by[] = '(CASE WHEN ar.value IS NULL THEN 0 ELSE 1 END) DESC';
                $order_by[] = '(rg.rgt-rg.lft) ASC';
            }

            $query .= ')';
        }


            // if we are querying an axo group
        if ($axo_section_value == $this->_group_switch) {
            // if acl_get_groups did not return an array
            if (!isset($sql_axo_group_ids)) {
                $this->debug_text('acl_query(): Invalid AXO Group: ' . $axo_value);
                return false;
            }

            $query .= '
						AND		xg.id IN (' . $sql_axo_group_ids . ')';

            $order_by[] = '(xg.rgt-xg.lft) ASC';
        } else {
            $query .= '
						AND		(';

            if ($axo_section_value == '' && $axo_value == '') {
                $query .= '(ax.section_value IS NULL AND ax.value IS NULL)';
            } else {
                $query .= '(ax.section_value=' . $this->db->Quote($axo_section_value) . ' AND ax.value=' . $this->db->Quote($axo_value) . ')';
            }

            if (isset($sql_axo_group_ids)) {
                $query .= ' OR xg.id IN (' . $sql_axo_group_ids . ')';

                $order_by[] = '(CASE WHEN ax.value IS NULL THEN 0 ELSE 1 END) DESC';
                $order_by[] = '(xg.rgt-xg.lft) ASC';
            } else {
                $query .= ' AND axg.group_id IS NULL';
            }

            $query .= ')';
        }

            /*
             * The ordering is always very tricky and makes all the difference in the world.
             * Order (ar.value IS NOT NULL) DESC should put ACLs given to specific AROs
             * ahead of any ACLs given to groups. This works well for exceptions to groups.
                         * If the $return_all parameter is set to TRUE, then will return the entire
                         * array of applicable ACL information (this option was added by OpenEMR)
             */

            $order_by[] = 'a.updated_date DESC';

        if ($ordered) {
            $query .= '
					ORDER BY	' . implode(',', $order_by) . '
					';
        }

            // we are only interested in the first row unless $return_all is set
                        $rs = $return_all ? $this->db->Execute($query) : $this->db->SelectLimit($query, 1);

        if (!is_object($rs)) {
            $this->debug_db('acl_query');
            return false;
        }

        if ($return_all) {
            while ($arr = $rs->FetchRow()) {
                            $row[] = $arr;
            }
        } else {
                $row = $rs->FetchRow();
        }


            /*
             * Return ACL ID. This is the key to "hooking" extras like pricing assigned to ACLs etc... Very useful.
             */
        if (isset($row) && is_array($row)) {
            if ($return_all) {
                foreach ($row as $single_row) {
                    $allow = false;
                    if (isset($single_row[1]) && $single_row[1] == 1) {
                        $allow = true;
                    }
                    if ($retarr === false) {
                        // PHP 8.1 deprecates Autovivification on false and it will break in PHP 9.0, so need to set the
                        //  array explicitly
                        $retarr = [['acl_id' => &$single_row[0], 'return_value' => &$single_row[2], 'allow' => $allow]];
                    } else {
                        $retarr[] = ['acl_id' => &$single_row[0], 'return_value' => &$single_row[2], 'allow' => $allow];
                    }
                }
            } else {
                $allow = false;
                if (isset($row[1]) && $row[1] == 1) {
                    $allow = true;
                }
                    $retarr = ['acl_id' => &$row[0], 'return_value' => &$row[2], 'allow' => $allow];
            }
        } else {
            if ($return_all) {
                        // Permission denied.
                        $retarr = [['acl_id' => null, 'return_value' => null, 'allow' => false]];
            } else {
                    // Permission denied.
                    $retarr = ['acl_id' => null, 'return_value' => null, 'allow' => false];
            }
        }

            /*
             * Return the query that we ran if in debug mode.
             */
        if ($debug == true) {
            $retarr['query'] = &$query;
        }

        if ($return_all) {
            $this->debug_text("<b>acl_query():</b> ACO Section: $aco_section_value ACO Value: $aco_value ARO Section: $aro_section_value ARO Value $aro_value ACL ID: OMITTED due to return_all");
        } else {
            $this->debug_text("<b>acl_query():</b> ACO Section: $aco_section_value ACO Value: $aco_value ARO Section: $aro_section_value ARO Value $aro_value ACL ID: " . $retarr['acl_id'] . ' Result: ' . $retarr['allow']);
        }

        return $retarr;
    }

    /**
     * Grabs all groups mapped to an ARO. You can also specify a root_group for subtree'ing.
     *
     * @param string $section_value The section value or the ARO or ACO
     * @param string $value The value of the ARO or ACO
     * @param int $root_group The group id of the group to start at (optional)
     * @param string $group_type The type of group, either ARO or AXO (optional)
     */
    public function acl_get_groups($section_value, $value, $root_group = null, $group_type = 'ARO')
    {

        switch (strtolower(is_scalar($group_type) ? (string) $group_type : '')) {
            case 'axo':
                $group_type = 'axo';
                $object_table = $this->_db_table_prefix . 'axo';
                $group_table = $this->_db_table_prefix . 'axo_groups';
                $group_map_table = $this->_db_table_prefix . 'groups_axo_map';
                break;
            default:
                $group_type = 'aro';
                $object_table = $this->_db_table_prefix . 'aro';
                $group_table = $this->_db_table_prefix . 'aro_groups';
                $group_map_table = $this->_db_table_prefix . 'groups_aro_map';
                break;
        }

            // Make sure we get the groups
            $query = '
					SELECT 		DISTINCT g2.id';

        if ($section_value == $this->_group_switch) {
            $query .= '
					FROM		' . $group_table . ' g1,' . $group_table . ' g2';

            $where = '
					WHERE		g1.value=' . $this->db->Quote($value);
        } else {
            $query .= '
					FROM		' . $object_table . ' o,' . $group_map_table . ' gm,' . $group_table . ' g1,' . $group_table . ' g2';

            $where = '
					WHERE		(o.section_value=' . $this->db->Quote($section_value) . ' AND o.value=' . $this->db->Quote($value) . ')
						AND		gm.' . $group_type . '_id=o.id
						AND		g1.id=gm.group_id';
        }

            /*
             * If root_group_id is specified, we have to narrow this query down
             * to just groups deeper in the tree then what is specified.
             * This essentially creates a virtual "subtree" and ignores all outside groups.
             * Useful for sites like sourceforge where you may separate groups by "project".
             */
        if ($root_group != '') {
            // It is important to note the below line modifies the tables being selected.
            // This is the reason for the WHERE variable.
            $query .= ',' . $group_table . ' g3';

            $where .= '
						AND		g3.value=' . $this->db->Quote($root_group) . '
						AND		((g2.lft BETWEEN g3.lft AND g1.lft) AND (g2.rgt BETWEEN g1.rgt AND g3.rgt))';
        } else {
            $where .= '
						AND		(g2.lft <= g1.lft AND g2.rgt >= g1.rgt)';
        }

            $query .= $where;

            $rs = $this->db->Execute($query);

        if (!is_object($rs)) {
            $this->debug_db('acl_get_groups');
            return false;
        }

            $retarr = [];

            // Unbuffered query?
        while (!$rs->EOF) {
            $retarr[] = reset($rs->fields);
            $rs->MoveNext();
        }

        return $retarr;
    }
}
