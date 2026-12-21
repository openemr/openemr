<?php

/**
 * Wires the Patient Flags admin screen (PatientFlagsAdminController) for its legacy entry
 * point, interface/super/patient_flags.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Super;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\PatientFlagDefinitionService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PatientFlagsAdminEntryPoint
{
    public function handle(Request $request): Response
    {
        return (new PatientFlagsAdminController(
            new PatientFlagDefinitionService(),
            ServiceContainer::getTwig(),
            SessionWrapperFactory::getInstance()->getActiveSession(),
            ServiceContainer::getLogger(),
            self::accessChoices(AclExtended::genAcoArray()),
            AclMain::aclCheckCore('admin', 'practice', '', 'write'),
        ))->dispatchAction($request);
    }

    /**
     * The access control objects a flag can be limited to, grouped by section. Objects whose
     * "section|value" FlagDefinitionDraft would refuse are left out.
     *
     * @param array<mixed> $acoArray AclExtended::genAcoArray(): section title => [aco id => [name, value]]
     * @return array<string, array<string, string>> section title => [section|value => object title]
     */
    public static function accessChoices(array $acoArray): array
    {
        $choices = [];
        foreach ($acoArray as $section => $objects) {
            if (!is_string($section) || !is_array($objects)) {
                continue;
            }
            foreach ($objects as $object) {
                if (!is_array($object)) {
                    continue;
                }
                $value = $object['value'] ?? null;
                $name = $object['name'] ?? null;
                // Only objects a flag can be saved with; a module's ACO may use other characters.
                if (is_string($value) && FlagDefinitionDraft::isValidAcoSpec($value) && is_string($name)) {
                    $choices[$section][$value] = $name;
                }
            }
        }

        return $choices;
    }
}
