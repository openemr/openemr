<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Qdm\Services;

use OpenEMR\Cqm\Qdm\DiagnosticStudyPerformed;
use OpenEMR\Services\Qdm\Interfaces\QdmServiceInterface;

class DiagnosticStudyService extends AbstractObservationService implements QdmServiceInterface
{
    public function getObservationType(): string
    {
        return parent::OB_TYPE_DIAGNOSTIC_STUDY;
    }

    public function getModelClass(): string
    {
        return DiagnosticStudyPerformed::class;
    }
}
