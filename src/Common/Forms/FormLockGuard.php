<?php

/**
 * E-sign lock guard for encounter form saves.
 *
 * The encounter page hides a locked form's Edit button, but a form's save
 * script is reachable directly. A save that changes an existing form calls this
 * guard first, so a signed and locked form stays as it was signed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use ESign\Api;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\ValidationUtils;

final class FormLockGuard
{
    /**
     * @param Api $esignApi builds the e-sign view of a form; entry scripts load
     *                      library/ESign/Api.php before they construct it
     */
    public function __construct(private readonly Api $esignApi)
    {
    }

    /**
     * Ends the request with a 403 when the form is locked, on its own or through
     * its encounter, by the same rules the encounter page uses to hide Edit.
     *
     * @param int $formId the form's row id in its own table (forms.form_id); 0 for a new form
     */
    public function assertNotLocked(int $formId, string $formDir): void
    {
        if ($formId <= 0) {
            return;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT `id`, `encounter` FROM `forms` WHERE `form_id` = ? AND `formdir` = ? ORDER BY `id` DESC LIMIT 1',
            [$formId, $formDir],
        );
        if (!is_array($row)) {
            return;
        }
        $formsId = ValidationUtils::parsePositiveInt($row['id'] ?? null);
        $encounter = ValidationUtils::parsePositiveInt($row['encounter'] ?? null);
        if ($formsId === null || $encounter === null) {
            return;
        }
        if (!$this->esignApi->createFormESign($formsId, $formDir, $encounter)->isLocked()) {
            return;
        }
        AccessDeniedHelper::deny(sprintf('Form %d/%s is e-signed and locked', $formId, $formDir));
    }
}
