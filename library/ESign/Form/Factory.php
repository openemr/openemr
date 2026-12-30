<?php

/**
 * Contains all the methods for creation of ESign object
 * components for the Form module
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

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/FactoryIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/Configuration.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/Signable.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/LBF/Signable.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/Button.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/Log.php';

class FormFactory implements FactoryIF
{
    public function __construct(protected $_formId, protected $_formDir, protected $_encounterId)
    {
    }

    public function createConfiguration(): ConfigurationIF
    {
        return new FormConfiguration();
    }

    public function createSignable(): SignableIF
    {
        if (str_starts_with((string) $this->_formDir, 'LBF')) {
            $signable = new FormLbfSignable($this->_formId, $this->_formDir, $this->_encounterId);
        } else {
            $signable = new FormSignable($this->_formId, $this->_formDir, $this->_encounterId);
        }

        return $signable;
    }

    public function createButton(): ButtonIF
    {
        return new FormButton($this->_formId, $this->_formDir, $this->_encounterId);
    }

    public function createLog(): LogIF
    {
        return new FormLog($this->_formId, $this->_formDir, $this->_encounterId);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(FormFactory::class, 'ESign\\Form_Factory');
