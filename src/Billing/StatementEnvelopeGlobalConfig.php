<?php

/**
 * Globals UI for custom statement envelope measurements.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

class StatementEnvelopeGlobalConfig
{
    /**
     * HTML display section for Administration > Billing > Statement envelope.
     *
     * The caller passes the global field id and definition. This section does
     * not read them; the script finds the fields by data-global.
     */
    public static function renderCustomFields(mixed $fldid, mixed $fldarray): string
    {
        unset($fldid, $fldarray);
        $twig = ServiceContainer::getTwig();
        $g = OEGlobalsBag::getInstance();
        return $twig->render('billing/statement_envelope_custom.html.twig', [
            'webroot' => $g->getWebRoot(),
            'assetVersion' => $g->getString('v_js_includes'),
        ]);
    }
}
