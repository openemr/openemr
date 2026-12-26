<?php

/**
 * Envelope windows for a statement PDF, email, or saved invoice.
 *
 * The site template opts in by defining StatementSiteTemplate. An older
 * copy of statement.inc.php does not, and the stock PDF margins stay.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

use OpenEMR\Billing\StatementEnvelope;
use OpenEMR\Billing\StatementEnvelopeProfile;
use OpenEMR\Billing\TextWindowProblem;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Pdf\ConfigMpdf;

final class StatementEnvelopeDocuments
{
    /**
     * This site's statement template draws envelope windows.
     */
    public static function siteSupportsWindows(): bool
    {
        return class_exists(\StatementSiteTemplate::class, false)
            && \StatementSiteTemplate::supportsEnvelopeWindows();
    }

    /**
     * mPDF settings for a statement. Windowed profiles use a zero margin
     * so the template's own positions land in the envelope windows.
     *
     * @return array<string, mixed>
     */
    public static function pdfConfig(?StatementEnvelope $envelope = null): array
    {
        if (!self::siteSupportsWindows()) {
            return ConfigMpdf::getConfigMpdf();
        }

        return ($envelope ?? StatementEnvelope::fromGlobals())->mpdfConfig();
    }

    /**
     * One patient's own file. A batch keeps the window CSS on the first
     * sheet and a page break before each later one, so a saved or emailed
     * copy needs that CSS and must not open on a blank page.
     */
    public static function forOnePatient(string $html, ?StatementEnvelope $envelope = null): string
    {
        if (!self::siteSupportsWindows()) {
            return $html;
        }

        return ($envelope ?? StatementEnvelope::fromGlobals())->individualDocument($html);
    }

    /**
     * A windowed text statement is positioned from the corner of the sheet.
     * The stock text margins push that text out of the windows.
     */
    public static function textMarginsAreZero(?StatementEnvelope $envelope = null): bool
    {
        $env = $envelope ?? StatementEnvelope::fromGlobals();

        return self::siteSupportsWindows() && $env->isWindowed();
    }

    /**
     * Why a run must not print, or null when the profile can be used.
     * None is a valid choice and is not refused here.
     */
    public static function refusalMessage(
        ?StatementDelivery $delivery = null,
        ?StatementEnvelope $envelope = null,
        ?string $appearance = null,
    ): ?string {
        if (!self::siteSupportsWindows()) {
            return null;
        }
        $env = $envelope ?? StatementEnvelope::fromGlobals();
        if (!$env->isWindowed() && !$env->isMisconfigured()) {
            return null;
        }
        $stopped = self::stopped($delivery);
        if (!$env->sheetCanBeMeasured()) {
            return xl('The paper size in Globals is not a size this site can print.') . ' ' . $stopped;
        }
        if ($env->isMisconfigured()) {
            $short = $env->presetPaperReason() === 'short';

            return match ($env->selectedPreset()) {
                StatementEnvelopeProfile::Hash9 => ($short
                    ? xl('The paper is too short for a US #9 envelope.')
                    : xl('The paper is too tall for a US #9 envelope.')) . ' ' . $stopped,
                StatementEnvelopeProfile::Hash10 => ($short
                    ? xl('The paper is too short for a US #10 envelope.')
                    : xl('The paper is too tall for a US #10 envelope.')) . ' ' . $stopped,
                StatementEnvelopeProfile::Custom, StatementEnvelopeProfile::Default, null => xl('The custom envelope measurements are blank or do not fit the page.') . ' ' . $stopped,
            };
        }
        if (self::printsTextStatement($appearance)) {
            $problem = $env->textWindowProblem();
            if ($problem !== null) {
                return match ($problem) {
                    TextWindowProblem::ReturnWindow => xl('The return window cannot hold a line of text.') . ' ' . $stopped,
                    TextWindowProblem::RecipientWindow => xl('The recipient window cannot hold the name, the street, and the city.') . ' ' . $stopped,
                    TextWindowProblem::Both => xl('The return window cannot hold a line of text, and the recipient window cannot hold the name, the street, and the city.') . ' ' . $stopped,
                };
            }
        }

        return null;
    }

    /**
     * Print is the usual run. A download or a PDF is not a print.
     */
    private static function stopped(?StatementDelivery $delivery): string
    {
        return match ($delivery) {
            StatementDelivery::Download => xl('No statements were downloaded.'),
            StatementDelivery::Pdf => xl('No statements were saved as PDF.'),
            default => xl('No statements were printed.'),
        };
    }

    /**
     * statement_appearance 1 is the HTML statement. Anything else is the text stub.
     */
    private static function printsTextStatement(?string $appearance = null): bool
    {
        $value = $appearance ?? OEGlobalsBag::getInstance()->getString('statement_appearance');

        return $value !== '1';
    }
}
