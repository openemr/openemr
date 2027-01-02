<?php

/**
 * Printable medication list for one patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDemographics\ViewEvent;
use Symfony\Component\HttpFoundation\Response;

final class ActiveMedicationPrintPage
{
    /**
     * Same permission as the dashboard Print button: demographics,
     * medications, the medication issue, and the print feature visible.
     */
    public static function mayOpen(): bool
    {
        return self::mayOpenWith(
            OEGlobalsBag::getInstance()->getInt('gbl_print_log_option'),
            static fn (string $section, string $value): bool => AclMain::aclCheckCore($section, $value),
            static fn (string $issue): bool => AclMain::aclCheckIssue($issue),
        );
    }

    /**
     * @param callable(string, string): bool $aclCore
     * @param callable(string): bool $aclIssue
     */
    public static function mayOpenWith(int $printLogOption, callable $aclCore, callable $aclIssue): bool
    {
        if ($printLogOption === 1) {
            return false;
        }
        if (!$aclCore('patients', 'demo') || !$aclCore('patients', 'med')) {
            return false;
        }

        return $aclIssue('medication');
    }

    /**
     * Write the print page for the open chart and stop.
     */
    public static function emit(): never
    {
        if (!self::mayOpen()) {
            AccessDeniedHelper::deny('Unauthorized access to medication list');
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = ActiveMedicationListService::printPatientId(
            CurrentRequest::get()->query->get('pid'),
            $session->get('pid', 0)
        );
        if ($pid < 1) {
            AccessDeniedHelper::deny('No patient selected');
        }

        $viewEvent = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(
            new ViewEvent($pid),
            ViewEvent::EVENT_HANDLE
        );
        if ($viewEvent->authorized() !== true) {
            AccessDeniedHelper::deny('Unauthorized access to medication list');
        }

        EventAuditLogger::getInstance()->setRequestPatientId($pid);
        $patient = self::patientRow($pid);
        $includePrescriptions = !OEGlobalsBag::getInstance()->getBoolean('disable_prescriptions')
            && AclMain::aclCheckCore('patients', 'rx');
        $service = new ActiveMedicationListService();
        $snapshot = $service->getListsSnapshot($pid, $includePrescriptions);
        $active = $snapshot['active'];
        $inactive = $snapshot['inactive'];
        $formatMedDate = static fn (?string $d): string => ActiveMedicationListService::formatListDate(
            $d,
            static fn (string $raw) => oeFormatShortDate($raw)
        );
        $section = new ActiveMedicationSectionView(ServiceContainer::getTwig());
        ob_start();
        Header::setupHeader(['common']);
        $header = ob_get_clean();
        ob_start();
        require OEGlobalsBag::getInstance()->getSrcDir() . '/restoreSession.php';
        $printLog = ob_get_clean();
        $html = ServiceContainer::getTwig()->render(
            'patient/active_medications_print.html.twig',
            [
                'header' => is_string($header) ? $header : '',
                'printScript' => self::printScript(is_string($printLog) ? $printLog : '', $pid),
                'patientName' => ActiveMedicationListService::patientName($patient),
                'prescriptionsHidden' => !$includePrescriptions,
                'activeHtml' => $section->render(
                    'Active',
                    $active,
                    xl(...),
                    $formatMedDate,
                    'table table-bordered table-sm'
                ),
                'inactiveHtml' => $section->render(
                    'Inactive',
                    $inactive,
                    xl(...),
                    $formatMedDate,
                    'table table-bordered table-sm'
                ),
            ]
        );
        self::response($html)->send();
        exit;
    }

    /**
     * The list is patient data, so the browser must not store it.
     */
    public static function response(string $html): Response
    {
        $response = new Response($html);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');

        return $response;
    }

    /**
     * The print log runs as its own script so the template does not put a
     * value inside a script tag. The patient id is the one this page already
     * authorized.
     */
    public static function printScript(string $captured, int $pid): string
    {
        return "<script>\n"
            . $captured
            . "\nwindow.printlog_pid = " . $pid . ";\n"
            . "printLogPrint(window);\n"
            . "</script>\n";
    }

    /**
     * Name columns for the print page. A missing row is empty.
     *
     * Normalize a database row from patient_data into a string-keyed array.
     *
     * @return array<string, mixed>
     */
    public static function normalizePatientRow(mixed $record): array
    {
        if (!is_array($record)) {
            return [];
        }
        $patient = [];
        foreach ($record as $column => $value) {
            if (!is_string($column)) {
                continue;
            }
            $patient[$column] = $value;
        }

        return $patient;
    }

    /**
     * @return array<string, mixed>
     */
    private static function patientRow(int $pid): array
    {
        $record = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                title,
                fname,
                mname,
                lname
            FROM patient_data
            WHERE pid = ?
            ORDER BY date DESC
            LIMIT 1
            SQL,
            [$pid],
        );
        return self::normalizePatientRow($record);
    }
}
