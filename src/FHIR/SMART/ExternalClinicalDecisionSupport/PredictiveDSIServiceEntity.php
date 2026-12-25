<?php

/**
 * Predictive decision support intervention service
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\FHIR\SMART\ExternalClinicalDecisionSupport;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;

class PredictiveDSIServiceEntity extends DecisionSupportInterventionEntity
{
    const TYPE = 'predictive';
    public function __construct(?ClientEntity $clientEntity = null)
    {
        parent::__construct(self::TYPE, $clientEntity);
    }

    public function populateServiceWithFhirQuestionnaire(string $questionnaire, ?string $response = null): void
    {

        $this->populateServiceWithFhirQuestionnaireForType(self::TYPE, $questionnaire, $response);
    }
}
