<?php

/**
 * Encounter implementation of LogIF interface, which is used to
 * display the signature log.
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

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/LogIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Viewer.php';

class EncounterLog implements LogIF
{
    protected $_viewer;

    /**
     * Create a new instance of EncounterLog.
     *
     * We pass custom variables needed to render log through
     * the constructor because they aren't necessarily available
     * through the SignableIF interface when render() function is called.
     *
     * @param int|string $encounterId
     */
    public function __construct($encounterId)
    {
        $this->_viewer = new Viewer();
        $this->_viewer->encounterId = $encounterId;
        $this->_viewer->logId = "encounter-" . $encounterId;
    }

    public function render(SignableIF $signable)
    {
        $this->_viewer->signatures = $signable->getSignatures();
        $this->_viewer->verified = $signable->verify();
        return $this->_viewer->render($this);
    }

    public function getHtml(SignableIF $signable)
    {
        $this->_viewer->verified = $signable->verify();
        $this->_viewer->signatures = $signable->getSignatures();
        return $this->_viewer->getHtml($this);
    }

    public function getViewScript(): string
    {
        return OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/views/default/esign_signature_log.php';
    }

    /**
     * Check if the log is viewable.
     *
     * @return bool
     */
    public function isViewable()
    {
        $viewable = false;
        if (OEGlobalsBag::getInstance()->getBoolean('esign_all')) {
            $viewable = true;
        }

        return $viewable;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(EncounterLog::class, 'ESign\\Encounter_Log');
