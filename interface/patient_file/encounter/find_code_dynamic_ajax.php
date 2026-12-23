<?php

/**
 * Interactive code finder AJAX support.
 * For DataTables documentation see: http://legacy.datatables.net/
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015-2017 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;

require_once("../../globals.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");
require_once(OEGlobalsBag::getInstance()->getProjectDir() . '/custom/code_types.inc.php');

/** @var array<string, array<string, mixed>> $code_types */
$code_types = OEGlobalsBag::getInstance()->get('code_types');
/** @var array<int, array<int, mixed>> $code_external_tables */
$code_external_tables = OEGlobalsBag::getInstance()->get('code_external_tables', []);

$codetype = '';
$sellist = '';
$source = '';
$where1 = '';
$from = '';
$include_inactive = false;
$fe_array = [];

// Paging parameters.  -1 means not applicable.
//
$iDisplayStart  = filter_input(INPUT_GET, 'iDisplayStart', FILTER_VALIDATE_INT);
$iDisplayLength = filter_input(INPUT_GET, 'iDisplayLength', FILTER_VALIDATE_INT);
if (!is_int($iDisplayStart)) {
    $iDisplayStart = -1;
}
if (!is_int($iDisplayLength)) {
    $iDisplayLength = -1;
}
$limit = '';
$limitBinds = [];
if ($iDisplayStart >= 0 && $iDisplayLength >= 0) {
    $limit = "LIMIT ? OFFSET ?";
    $limitBinds = [$iDisplayLength, $iDisplayStart];
}
$searchTerm = InputString::of(CurrentRequest::get()->query, 'sSearch') ?? '';

// What we are picking from: codes, fields, lists or groups
$what = InputString::of(CurrentRequest::get()->query, 'what') ?? '';
$codetype = InputString::of(CurrentRequest::get()->query, 'codetype') ?? '';
$inactive = InputString::of(CurrentRequest::get()->query, 'inactive') ?? '';
$source = InputString::of(CurrentRequest::get()->query, 'source') ?? '';
$layoutIdIn = InputString::of(CurrentRequest::get()->query, 'layout_id') ?? '';
$layout_id = '';

if ($what === 'codes') {
    $prod = $codetype === 'PROD';
    $ncodetype = $code_types[$codetype]['id'];
    $include_inactive = $inactive !== '';
} elseif ($what === 'fields') {
    $source = $source !== '' ? $source : 'D';
    if ($source === 'D') {
        $layout_id = 'DEM';
    } elseif ($source === 'H') {
        $layout_id = 'HIS';
    } elseif ($source === 'E') {
        $layout_id = 'LBF%';
    }
} elseif ($what === 'groups') {
    if ($layoutIdIn !== '') {
        $layout_id = $layoutIdIn;
    }
}

$form_encounter_layout = [
    ['field_id'     => 'date',
        'title'        => xl('Visit Date'),
        'uor'          => '1',
        'data_type'    => '4',               // Text-date
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'facility_id',
        'title'        => xl('Service Facility'),
        'uor'          => '1',
        'data_type'    => '35',              // Facilities
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'pc_catid',
        'title'        => xl('Visit Category'),
        'uor'          => '1',
        'data_type'    => '18',              // Visit Category
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'reason',
        'title'        => xl('Reason for Visit'),
        'uor'          => '1',
        'data_type'    => '2',               // Text
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'onset_date',
        'title'        => xl('Date of Onset'),
        'uor'          => '1',
        'data_type'    => '4',               // Text-date
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'referral_source',
        'title'        => xl('Referral Source'),
        'uor'          => '1',
        'data_type'    => '1',               // List
        'list_id'      => 'refsource',
        'edit_options' => '',
    ],
    ['field_id'     => 'shift',
        'title'        => xl('Shift'),
        'uor'          => '1',
        'data_type'    => '1',               // List
        'list_id'      => 'shift',
        'edit_options' => '',
    ],
    ['field_id'     => 'billing_facility',
        'title'        => xl('Billing Facility'),
        'uor'          => '1',
        'data_type'    => '35',              // Facilities
        'list_id'      => '',
        'edit_options' => '',
    ],
    ['field_id'     => 'voucher_number',
        'title'        => xl('Voucher Number'),
        'uor'          => '1',
        'data_type'    => '2',               // Text
        'list_id'      => '',
        'edit_options' => '',
    ],
];

function feSearchSort($search = '', $column = 0, $reverse = false): array
{
    global $form_encounter_layout;
    $arr = [];
    foreach ($form_encounter_layout as $feitem) {
        if (
            $search && stripos((string) $feitem['field_id'], (string) $search) === false &&
            stripos((string) $feitem['title'], (string) $search) === false
        ) {
            continue;
        }
        $feitem['fld_length' ] = 20;
        $feitem['max_length' ] = 0;
        $feitem['titlecols'  ] = 1;
        $feitem['datacols'   ] = 3;
        $feitem['description'] = '';
        $feitem['fld_rows'   ] = 0;
        $key = $column ? 'title' : 'field_id';
        $arr[$feitem[$key]] = $feitem;
    }
    ksort($arr);
    if ($reverse) {
        $arr = array_reverse($arr);
    }
    return $arr;
}

function genFieldIdString($row): string
{
    return 'CID|' . json_encode($row);
}

// Column sorting parameters.
//
$orderby = '';
$ordermode = null;
$fe_column = 0;
$fe_reverse = false;
if (isset($_GET['iSortCol_0'])) {
    for ($i = 0; $i < intval($_GET['iSortingCols']); ++$i) {
        $iSortCol = intval($_GET["iSortCol_$i"]);
        if ($_GET["bSortable_$iSortCol"] == "true") {
            $sSortDir = escape_sort_order($_GET["sSortDir_$i"]); // ASC or DESC
            // We are to sort on column # $iSortCol in direction $sSortDir.
            $orderby .= $orderby ? ', ' : 'ORDER BY ';

            // Note the primary sort column and direction for later logic.
            if ($i == 0) {
                $fe_column = $iSortCol;
                $fe_reverse = $sSortDir == 'DESC';
            }

            if ($what === 'codes') {
                if ($iSortCol == 0) {
                    // $orderby .= $prod ? "d.drug_id $sSortDir, t.selector $sSortDir" : "c.code $sSortDir";
                    $ordermode = ['code', 'description'];
                } else {
                    // $orderby .= $prod ? "d.name $sSortDir" : "c.code_text $sSortDir";
                    $ordermode = ['description', 'code'];
                }
            } elseif ($what === 'fields') {
                if ($source === 'V') {
                    // No action needed here.
                } else {
                    // Remaining sources (D, H, E) come from a layout.
                    if ($iSortCol == 0) {
                        $orderby .= "lo.field_id $sSortDir";
                    } else {
                        $orderby .= "lo.title $sSortDir";
                    }
                }
            } elseif ($what === 'lists') {
                if ($iSortCol == 0) {
                    $orderby .= "li.list_id $sSortDir";
                } else {
                    $orderby .= "li.option_id $sSortDir";
                }
            } elseif ($what === 'groups') {
                if ($iSortCol == 0) {
                    $orderby .= "code $sSortDir";
                } else {
                    $orderby .= "description $sSortDir";
                }
            }
        }
    }
}

if ($what === 'codes') {
    // Nothing to do here.
} elseif ($what === 'fields') {
    if ($source === 'V') {
        // No setup needed.
    } elseif ($source === 'E') {
        $sellist = "lo.field_id, " .
            "MIN(lo.group_id    ) AS group_id, "     .
            "MIN(lo.title       ) AS title, "        .
            "MIN(lo.data_type   ) AS data_type, "    .
            "MIN(lo.uor         ) AS uor, "          .
            "MIN(lo.fld_length  ) AS fld_length, "   .
            "MIN(lo.max_length  ) AS max_length, "   .
            "MIN(lo.list_id     ) AS list_id, "      .
            "MIN(lo.titlecols   ) AS titlecols, "    .
            "MIN(lo.datacols    ) AS datacols, "     .
            "MIN(lo.edit_options) AS edit_options, " .
            "MIN(lo.description ) AS description, "  .
            "MIN(lo.fld_rows    ) AS fld_rows";
        $orderby = "GROUP BY lo.field_id $orderby";
        $from = "layout_options AS lo";
        $where1 = "WHERE lo.form_id LIKE '" . add_escape_custom($layout_id) . "' AND lo.uor > 0 AND lo.source = 'E'";
        if ($searchTerm !== "") {
            $sSearch = add_escape_custom($searchTerm);
            $where2 = "AND (lo.field_id LIKE '%$sSearch%' OR lo.title LIKE '%$sSearch%')";
        }
    } elseif ($source === 'D' || $source === 'H') {
        $sellist = "lo.*";
        $from = "layout_options AS lo";
        $where1 = "WHERE lo.form_id LIKE '" . add_escape_custom($layout_id) . "' AND lo.uor > 0";
        if ($searchTerm !== "") {
            $sSearch = add_escape_custom($searchTerm);
            $where2 = "AND (lo.field_id LIKE '%$sSearch%' OR lo.title LIKE '%$sSearch%')";
        }
    }
} elseif ($what === 'lists') {
    $sellist = "li.option_id AS code, li.title AS description";
    $from = "list_options AS li";
    $where1 = "WHERE li.list_id LIKE 'lists' AND li.activity = 1";
    if ($searchTerm !== "") {
        $sSearch = add_escape_custom($searchTerm);
        $where2 = "AND (li.list_id LIKE '%$sSearch%' OR li.title LIKE '%$sSearch%')";
    }
} elseif ($what === 'groups') {
    $sellist .= "DISTINCT lp.grp_group_id AS code, lp.grp_title AS description";
    $from = "layout_group_properties AS lp";
    $where1 = "WHERE lp.grp_form_id LIKE '" . add_escape_custom($layout_id) . "' AND lp.grp_group_id != ''";
    if ($searchTerm !== "") {
        $sSearch = add_escape_custom($searchTerm);
        $where2 = "AND lp.grp_title LIKE '%$sSearch%'";
    }
} else {
    error_log('Invalid request to find_code_dynamic_ajax.php');
    exit();
}

// Initialize variables to avoid undefined variable warnings
$iTotal = 0;
$iFilteredTotal = 0;

$skipTableCount = false;
if ($what === 'fields' && $source === 'V') {
    $fe_array = feSearchSort($searchTerm, $fe_column, $fe_reverse);
    $iTotal = count($form_encounter_layout);
    $iFilteredTotal = count($fe_array);
} elseif ($what !== 'codes') {
    // we don't want to do counts for codes type anymore

    // Get total number of rows with no filtering.
    $iTotal = sqlNumRows(sqlStatement("SELECT $sellist FROM $from $where1 $orderby"));
    // Get total number of rows after filtering.
    $iFilteredTotal = sqlNumRows(sqlStatement("SELECT $sellist FROM $from $where1 " . ($where2 ?? '') . " $orderby"));
}

// Build the output data array.
//
$out = [
    "sEcho"                => intval($_GET['sEcho']),
    "iTotalRecords"        => $iTotal ?: 0,
    "iTotalHasMoreRecords" => false,
    "iSearchEmptyError"    => false,
    "iTotalDisplayRecords" => $iFilteredTotal ?: 0,
    "aaData"               => []
];

if ($what === 'fields' && $source === 'V') {
    foreach ($fe_array as $feitem) {
        $arow = ['DT_RowId' => genFieldIdString($feitem)];
        $arow[] = $feitem['field_id'];
        // Escape title to prevent XSS - DataTables renders cells via innerHTML
        $arow[] = attr((string) $feitem['title']);
        $out['aaData'][] = $arow;
    }
} elseif ($what === 'codes') {
    // for an external table with tons of codes for performance reasons we need to force them to search for something
    $externalTableId = $code_types[$codetype]['external'] ?? 0;
    /**
     * @global $code_external_tables
     */
    $stopEmptySearch = $externalTableId && $code_external_tables[$externalTableId][SKIP_TOTAL_TABLE_COUNT] ?? false;
    if (trim($searchTerm) === '' && $stopEmptySearch) {
        $out['iSearchEmptyError'] = xl('Search term is required for this code type.');
        echo json_encode($out);
        exit;
    }
    $start = null;
    $number = null;
    // only go out to 500 records for performance reasons, we'll display a message if there are more
    $maxCount = 500;
    if ($iDisplayStart >= 0 && $iDisplayLength >= 0) {
        $start  = $iDisplayStart;
        $number = $iDisplayLength;
    }
    $res = main_code_set_search(
        $codetype,
        $searchTerm,
        null,
        null,
        !$include_inactive,
        $ordermode,
        false,
        $start,
        $maxCount + 1 // always grab one more than we need to know if there are more records
    );
    ;
    $count = 0;
    $iFilteredTotal = $start;
    $iTotalRecords = $start;
    if (!empty($res)) {
        while ($count < $number && $row = sqlFetchArray($res)) {// && $iFilteredTotal < $maxCount) {
            // In a multi-code-set search the row identifies its own code type;
            // the request's codetype is the whole search list and may include
            // VALUESET even when this row came from ICD10, SNOMED, etc.
            $dynCodeType = $row['code_type_name'] ?? $codetype;
            if (stripos((string) $dynCodeType, 'VALUESET') !== false) {
                $dynCodeType = $row['valueset_code_type'] ?? 'VALUESET';
            }
            $arow = ['DT_RowId' => genFieldIdString([
                'code' => (string) $row['code'],
                'description' => $row['code_text'],
                'codetype' => $dynCodeType,
                'modifier' => $row['modifier'],
            ])];
            $arow[] = str_replace('|', ':', rtrim((string) $row['code'], '|'));
            // Escape code_text to prevent XSS - DataTables renders cells via innerHTML
            $arow[] = attr((string) $row['code_text']);
            $arow[] = $row['modifier'];
            $out['aaData'][] = $arow;
            $count += 1;
        }
        while ($count < $maxCount && $row = sqlFetchArray($res)) {
            $count += 1;
        }
        $out['iTotalHasMoreRecords'] = (bool) sqlFetchArray($res);
    }
    $out['iTotalDisplayRecords'] = min($maxCount, $start + $count);
    $out['iTotalRecords'] = min($maxCount, $start + $count);
} else {
    $query = "SELECT $sellist FROM $from $where1 " . ($where2 ?? '') . " $orderby $limit";
    $res = QueryUtils::fetchRecords($query, $limitBinds);
    foreach ($res as $row) {
        $arow = ['DT_RowId' => genFieldIdString($row)];
        if ($what === 'fields') {
            $arow[] = $row['field_id'];
            // Escape title to prevent XSS - DataTables renders cells via innerHTML
            $arow[] = attr((string) $row['title']);
        } else {
            $arow[] = str_replace('|', ':', rtrim((string) $row['code'], '|'));
            // Escape description to prevent XSS - DataTables renders cells via innerHTML
            $arow[] = attr((string) ($row['description'] ?? ''));
            $arow[] = $row['modifier'] ?? "";
        }
        $out['aaData'][] = $arow;
    }
}

// error_log($query); // debugging

// Dump the output array as JSON.
//
echo json_encode($out);
