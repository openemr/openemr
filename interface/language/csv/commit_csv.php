<?php

/*
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Kevin Yeh <kevin.y@integralemr.com>
 * @author  Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2014 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2021 Rod Roark <rod@sunsetsystems.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// This script is ajax-loaded into a div by validate_csv.php, so much of
// the normal framework does not apply.
header('Content-Type: application/json');

require_once("../../globals.php");
require_once("translation_utilities.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Translation\TranslationCache;

if (!AclMain::aclCheckCore('admin', 'language')) {
    AccessDeniedHelper::deny(
        'commit_csv: admin/language',
        format: AccessDeniedResponseFormat::Json
    );
}
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// validate_csv.php sends every field with $.post(), so read the request body.
$body = CurrentRequest::get()->request;
$errmsg = '';

if (!$body->has('translations')) {
    $errmsg = xlt("No translations!");
}

if (!$errmsg && !$body->has('lang_id')) {
    $errmsg = xlt("No Language ID specified");
}

if (!$body->has('preview')) {
    $preview = true;
} else {
    $preview = $body->getString('preview');
    if ($preview === "false") {
        $preview = false;
    }
}

$unchanged = 0;
$empty = 0;
$changed = [];
$created = [];
$updated = [];

if (!$errmsg) {
    $lang_id = $body->getString('lang_id');
    $translations = json_decode($body->getString('translations'));
    foreach ($translations as $translation) {
        $result = verify_translation(
            str_replace("\r\n", "\n", $translation[0]),
            str_replace("\r\n", "\n", $translation[1]),
            $lang_id,
            true,
            "",
            $preview
        );
        if (!str_starts_with((string) $result, '[2]')) { // Definition Exists
            if (!str_starts_with((string) $result, '[1]')) { // Empty Definition
                if ($result) {
                    $changed[] = $result;
                    if (str_starts_with((string) $result, '[3]')) {
                        $updated[] = substr((string) $result, 3);
                    } elseif (str_starts_with((string) $result, '[5]')) {
                        $created[] = substr((string) $result, 3);
                    }
                }
            } else {
                $empty++;
            }
        } else {
            $unchanged++;
        }
    }
    // verify_translation() may have inserted, updated or deleted definitions.
    // Bump even in preview: its duplicate-constant cleanup deletes rows
    // regardless of the preview flag.
    TranslationCache::bumpSharedVersion();
}

if ($errmsg) {
    $created[] = xl('ERROR') . ': ' . $errmsg;
}

$retval = [];
$retval['changed'] = $changed;
$retval['unchanged'] = $unchanged;
$retval['empty'] = $empty;
$retval['updated'] = $updated;
$retval['created'] = $created;
$changes_html = "";
foreach ($changed as $change) {
    $changes_html .= $change . "<br>";
}
$retval['html_changes'] = $changes_html;
echo json_encode($retval);
