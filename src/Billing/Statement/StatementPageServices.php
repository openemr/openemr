<?php

/**
 * What a page that lists and runs patient statements needs, built from the globals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PortalMessageDelivery;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class StatementPageServices
{
    private function __construct(
        public StatementPortal $portal,
        public StatementEmail $email,
        public StatementRunHandler $runHandler,
        public StatementRunOnce $runOnce,
    ) {
    }

    /**
     * The services for a statements page, from what the site's statement.inc.php
     * (make_statement(), $STMT_TEMP_FILE, $STMT_TEMP_FILE_PDF) and config.php
     * (OPENEMR_PRINT_COMMAND) define. Both pages load those files first.
     *
     * @param mixed $batchFile $STMT_TEMP_FILE
     * @param mixed $pdfFile $STMT_TEMP_FILE_PDF
     * @param string $today Y-m-d
     * @throws \RuntimeException when statement.inc.php doesn't set $STMT_TEMP_FILE or define make_statement()
     */
    public static function forSite(
        OEGlobalsBag $globals,
        SessionInterface $session,
        LoggerInterface $logger,
        mixed $batchFile,
        mixed $pdfFile,
        string $today,
        string $batchDownloadName = '',
        string $pdfDownloadName = '',
    ): self {
        if (!is_string($batchFile) || $batchFile === '') {
            throw new \RuntimeException('$STMT_TEMP_FILE must be set by statement.inc.php');
        }
        if (!function_exists('make_statement')) {
            throw new \RuntimeException('make_statement() must be defined by statement.inc.php');
        }
        return self::create(
            $globals,
            $session,
            $logger,
            static function (array $stmt): string {
                $statement = make_statement($stmt);
                return is_string($statement) ? $statement : '';
            },
            $batchFile,
            is_string($pdfFile) ? $pdfFile : '',
            defined('OPENEMR_PRINT_COMMAND') ? OPENEMR_PRINT_COMMAND : '',
            $today,
            (new PortalMessageDelivery($session))->send(...),
            $batchDownloadName,
            $pdfDownloadName,
        );
    }

    /**
     * @param \Closure(array<string, mixed>): string $buildStatement make_statement() from the site's statement.inc.php
     * @param string $batchFile $STMT_TEMP_FILE from the site's statement.inc.php
     * @param string $pdfFile $STMT_TEMP_FILE_PDF from the site's statement.inc.php
     * @param string $printCommand OPENEMR_PRINT_COMMAND from the site's config.php
     * @param string $today Y-m-d
     * @param ?\Closure(mixed, mixed, mixed, mixed, mixed, mixed, mixed, mixed, mixed, mixed=, mixed=): (int|string) $sendMail PortalMessageDelivery::send()
     */
    public static function create(
        OEGlobalsBag $globals,
        SessionInterface $session,
        LoggerInterface $logger,
        \Closure $buildStatement,
        string $batchFile,
        string $pdfFile,
        string $printCommand,
        string $today,
        ?\Closure $sendMail,
        string $batchDownloadName = '',
        string $pdfDownloadName = '',
    ): self {
        $portal = new StatementPortal(
            $globals->getBoolean('portal_onsite_two_enable'),
            $globals->getString('OE_SITE_DIR') . '/documents/onsite_portal_documents/templates',
            $session,
            $sendMail
        );
        $email = new StatementEmail($logger, $session, $globals->getString('patient_reminder_sender_email'));
        $htmlStatements = $globals->getString('statement_appearance') === '1';
        $rightToLeft = $session->get('language_direction') === 'rtl';
        $userId = $session->get('authUserID');
        $steps = new PageStatementRunSteps(
            $buildStatement,
            $email,
            $portal,
            $htmlStatements,
            $rightToLeft,
            $today,
            is_numeric($userId) ? (int) $userId : 0,
        );
        $output = new StatementFileOutput($pdfFile, $globals->getString('temporary_files_dir'), $htmlStatements, $rightToLeft, $printCommand, $logger, $batchDownloadName, $pdfDownloadName);
        return new self(
            $portal,
            $email,
            new StatementRunHandler(new StatementRun($steps, $logger), $output, $batchFile),
            new StatementRunOnce($session),
        );
    }
}
