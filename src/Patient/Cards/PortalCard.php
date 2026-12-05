<?php

/**
 * Portal Card
 *
 * The Patient Portal / API Access card on the patient's Demographics page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Robert Down <robertdown@live.com>
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2022 Robert Down <robertdown@live.com
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Services\Globals\UserSettingsService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class PortalCard extends CardModel
{
    private const TEMPLATE_FILE = 'patient/partials/portal.html.twig';

    public const CARD_ID = 'patient_portal';

    public function __construct(int $pid, EventDispatcherInterface $dispatcher, OEGlobalsBag $globals)
    {
        $injections = $dispatcher->dispatch(new RenderEvent(self::CARD_ID), RenderEvent::EVENT_HANDLE);

        parent::__construct([
            'acl' => ['patients', 'demo'],
            'initiallyCollapsed' => self::initiallyCollapsed(),
            'add' => false,
            'edit' => false,
            'collapse' => true,
            'templateFile' => self::TEMPLATE_FILE,
            'identifier' => self::CARD_ID,
            'title' => xl('Patient Portal') . ' / ' . xl('API Access'),
            'dispatcher' => $dispatcher,
            'templateVariables' => [
                'pid' => $pid,
                'allowpp' => self::choicesGroupName(),
                'isPortalEnabled' => $globals->getBoolean('portal_onsite_two_enable'),
                // maybe can use filter_var() someday but the default value in globals
                // fails with FILTER_VALIDATE_URL
                'isPortalSiteAddressValid' => $globals->has('portal_onsite_two_address'),
                'isPortalAllowed' => self::patientField($pid, 'allow_patient_portal') === 'YES',
                'portalLoginHref' => $globals->getKernel()->getWebRoot() . "/interface/patient_file/summary/create_portallogin.php",
                'isApiAllowed' => strtoupper(self::patientField($pid, 'prevent_portal_apps')) !== 'YES',
                'areCredentialsCreated' => self::credentialsCreated($pid),
                'isContactEmail' => self::patientField($pid, 'email') !== '' || self::patientField($pid, 'email_direct') !== '',
                'isEnforceSigninEmailPortal' => $globals->getBoolean('enforce_signin_email'),
                'prependedInjection' => $injections->getPrependedInjection(),
                'appendedInjection' => $injections->getAppendedInjection(),
            ],
        ]);
    }

    /**
     * Whether the user last left the card collapsed; never toggled counts as collapsed.
     */
    private static function initiallyCollapsed(): bool
    {
        $setting = UserSettingsService::getUserSetting(self::CARD_ID . '_expand');

        return $setting === null || $setting === '0';
    }

    /**
     * The title of the Demographics layout's "Choices" group (group 4), which holds the
     * portal permission fields.
     */
    private static function choicesGroupName(): string
    {
        $title = QueryUtils::fetchSingleValue(
            "SELECT grp_title FROM layout_group_properties WHERE grp_group_id = 4 AND grp_form_id = 'DEM'",
            'grp_title'
        );

        return is_string($title) && $title !== '' ? $title : 'Choices';
    }

    /**
     * One patient_data column, as text ('' when missing).
     *
     * @param 'allow_patient_portal'|'prevent_portal_apps'|'email'|'email_direct' $column
     */
    private static function patientField(int $pid, string $column): string
    {
        $value = QueryUtils::fetchSingleValue(
            "SELECT `$column` FROM patient_data WHERE pid = ?",
            $column,
            [$pid]
        );

        return is_string($value) ? $value : '';
    }

    private static function credentialsCreated(int $pid): bool
    {
        $created = QueryUtils::fetchSingleValue(
            "SELECT date_created FROM `patient_access_onsite` WHERE `pid` = ?",
            'date_created',
            [$pid]
        );

        return is_string($created) && $created !== '';
    }
}
