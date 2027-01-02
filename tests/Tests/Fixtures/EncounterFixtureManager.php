<?php

/**
 * EncounterFixtureManager.php
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Fixtures;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

class EncounterFixtureManager extends BaseFixtureManager
{
    private $facilityFixture;
    private $patientFixtureManager;

    public function __construct(?FacilityFixtureManager $facilityFixtureManager = null, ?FixtureManager $patientFixtureManager = null)
    {
        parent::__construct("encounters.php", "form_encounter");
        if (isset($facilityFixtureManager)) {
            $this->facilityFixture = $facilityFixtureManager;
        } else {
            $this->facilityFixture = new FacilityFixtureManager();
        }
        if (isset($patientFixtureManager)) {
            $this->patientFixtureManager = $patientFixtureManager;
        } else {
            $this->patientFixtureManager = new FixtureManager();
        }
    }

    public function installFixtures()
    {
        $this->patientFixtureManager->installPatientFixtures();
        $this->facilityFixture->installFacilityFixtures();
        return parent::installFixtures();
    }

    protected function removeInstalledFixtures()
    {
        $encounterIds = $this->getInstalledFixtureIds('form_encounter');
        try {
            if ($encounterIds !== []) {
                $placeholders = implode(',', array_fill(0, count($encounterIds), '?'));
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM uuid_registry WHERE table_name = 'form_encounter' AND uuid IN "
                        . "(SELECT uuid FROM form_encounter WHERE id IN ($placeholders))",
                    $encounterIds
                );
                QueryUtils::sqlStatementThrowException(
                    "DELETE f FROM forms f JOIN form_encounter fe ON fe.encounter = f.encounter "
                        . "WHERE fe.id IN ($placeholders) AND f.formdir = 'newpatient'",
                    $encounterIds
                );
                QueryUtils::sqlStatementThrowException(
                    "DELETE FROM form_encounter WHERE id IN ($placeholders)",
                    $encounterIds
                );
            }
        } catch (SqlQueryException $exception) {
            ServiceContainer::getLogger()->error("Failed to delete form_encounter data ", ['message' => $exception, 'trace' => $exception->getTraceAsString()]);
            throw $exception;
        } finally {
            $this->patientFixtureManager->removePatientFixtures();
            $this->facilityFixture->removeFixtures();
        }
    }
}
