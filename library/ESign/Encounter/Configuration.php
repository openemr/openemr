<?php

/**
 * Implementation of form configuration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Medical Information Integration, LLC
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace ESign;

use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Abstract/Configuration.php';

class EncounterConfiguration extends AbstractConfiguration implements ConfigurationIF
{
    public function getModule(): string
    {
        return "encounter";
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(EncounterConfiguration::class, 'ESign\\Encounter_Configuration');
