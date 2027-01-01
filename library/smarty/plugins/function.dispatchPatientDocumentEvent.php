<?php

/**
 * dispatchPatientDocumentEvent() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDocuments\PatientDocumentEvent;
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Smarty {dispatchPatientDocumentEvent} function plugin
 *
 * Type:     function<br />
 * Name:     dispatchPatientDocumentEvent<br />
 * Purpose:  Event listener for PatientDocumentEvent<br />
 *
 * Examples:
 *
 * {dispatchPatientDocumentEvent event="javascript_ready_fax_dialog"}
 * {dispatchPatientDocumentEvent event="actions_render_fax_anchor"}
 *
 * @param array $params
 * @param mixed $smarty
 */


function smarty_function_dispatchPatientDocumentEvent($params, &$smarty): void
{
    if (empty($params['event'])) {
        trigger_error("dispatchPatientDocumentEvent: missing 'event' parameter", E_USER_WARNING);
        return;
    } else {
        $event = $params['event'];
    }

    $eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
    if ($event == "javascript_ready_fax_dialog") {
        $eventDispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::JAVASCRIPT_READY_FAX_DIALOG);
    } elseif ($event == "actions_render_fax_anchor") {
        $eventDispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_FAX_ANCHOR);
    } else {
        trigger_error("dispatchPatientDocumentEvent: invalid 'event' parameter", E_USER_WARNING);
        return;
    }
}
