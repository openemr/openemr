<?php

/**
 * Abstract implementation of the ESign controller. Implement the
 * rest of me to create your own controller.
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

use OpenEMR\Common\ESign\ESignAction;
use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Viewer.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/ViewableIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Abstract/Request.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Abstract/Response.php';

abstract class AbstractController implements ViewableIF
{
    const STATUS_SUCCESS = 'success';
    const STATUS_FAILURE = 'failure';

    protected $_method;
    protected $_params;
    protected $_viewDir;
    protected $_viewScript;
    protected $_viewer;
    protected $_request;
    protected $_view;

    public function __construct(Request $request)
    {
        $this->_request = $request;
        $this->_method = $this->_request->getParam('method');
        $this->_viewDir = OEGlobalsBag::getInstance()->getSrcDir() . "/ESign/views";
        $this->_viewScript = 'esign_error.php';
        $this->_view = new Viewer();
    }

    /**
     * Triggered when the module's ESign/ButtonIF is clicked.
     * The controller method gets all the parameters that match
     * data-* within the button's attributes.
     */
    abstract public function esign_form_view();

    /**
     * Triggered when the module's form is saved (refresh
     * the log.)
     */
    abstract public function esign_log_view();

    /**
     * Triggered when the ESign Signature form is submitted
     */
    abstract public function esign_form_submit();

    protected function getRequest()
    {
        return $this->_request;
    }

    protected function setViewScript($viewScript)
    {
        $this->_viewScript = $viewScript;
    }

    public function getViewScript()
    {
        return $this->_viewDir . DIRECTORY_SEPARATOR . $this->_viewScript;
    }

    public function run()
    {
        $action = is_string($this->_method) ? ESignAction::tryFrom($this->_method) : null;
        // Only encounter controllers answer IsEncounterLocked.
        if ($action === null || !method_exists($this, $action->value)) {
            throw new \InvalidArgumentException('Unknown e-sign action requested');
        }

        $this->{$action->value}();
    }

    public function getHtml()
    {
        return $this->_view->getHtml($this);
    }

    public function render()
    {
        return $this->_view->render($this);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(AbstractController::class, 'ESign\\Abstract_Controller');
