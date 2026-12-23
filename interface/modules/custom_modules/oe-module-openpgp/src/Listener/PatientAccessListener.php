<?php

/**
 * Narrows patient demographics view through Web of Trust. Never grants beyond RBAC.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Listener;

use DateTimeImmutable;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Events\PatientDemographics\ViewEvent;
use OpenEMR\Events\PatientSelect\PatientSelectFilterEvent;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
use OpenEMR\Modules\OpenPgp\Smartcard\DbUserFingerprintLookup;
use OpenEMR\Modules\OpenPgp\Smartcard\DbUserSecurityStore;
use OpenEMR\Modules\OpenPgp\Smartcard\SmartcardRuntime;
use OpenEMR\Modules\OpenPgp\Wot\DbWotStore;
use OpenEMR\Modules\OpenPgp\Wot\WotAccessService;
use OpenEMR\Modules\OpenPgp\Wot\WotPolicyEngine;

final class PatientAccessListener
{
    public function onView(ViewEvent $event): void
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        if (!$settings->isWotEnabled()) {
            return;
        }
        $userId = SmartcardRuntime::currentUserId();
        $pid = $event->getPid() ?? 0;
        if ($userId <= 0 || $pid <= 0) {
            return;
        }
        $rbac = AclMain::aclCheckCore('patients', 'demo');
        $decision = $this->service($settings)->decide($userId, $pid, $rbac, new DateTimeImmutable('now'));
        if (!$decision->allowed) {
            $event->setAuthorized(false);
        }
    }

    public function onPatientSelect(PatientSelectFilterEvent $event): void
    {
        $settings = OpenPgpModuleSettings::fromGlobals();
        if (!$settings->isWotEnabled()) {
            return;
        }
        $userId = SmartcardRuntime::currentUserId();
        if ($userId <= 0) {
            return;
        }
        $rbac = AclMain::aclCheckCore('patients', 'demo');
        $ids = $this->service($settings)->visiblePatientIds($userId, $rbac, new DateTimeImmutable('now'));
        if ($ids === null) {
            return;
        }
        $filter = $event->getBoundFilter();
        if ($ids === []) {
            $filter->setFilterClause('0');
            $event->setBoundFilter($filter);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $clause = $filter->getFilterClause();
        $filter->setFilterClause('(' . $clause . ') AND patient_data.pid IN (' . $placeholders . ')');
        foreach ($ids as $id) {
            $filter->addBoundValue($id);
        }
        $event->setBoundFilter($filter);
    }

    private function service(OpenPgpModuleSettings $settings): WotAccessService
    {
        return new WotAccessService(
            $settings,
            new DbWotStore(),
            new WotPolicyEngine(),
            new DbUserFingerprintLookup(),
            new DbUserSecurityStore(),
        );
    }
}
