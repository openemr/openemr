<?php

/**
 * Base controller for the Patientvalidation module
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016 matrix israel
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Patientvalidation\Controller;

use Application\Listener\Listener;
use Laminas\Mvc\Controller\AbstractActionController;
use OpenEMR\Common\Session\SessionWrapperFactory;

class BaseController extends AbstractActionController
{
    /**
     * path to file after base pass from ModuleconfigController
     *
     * @var array
     */
    protected $jsFiles = [
        // jquery
        '/jquery/dist/jquery.min.js',
        // bootstrap
        '/bootstrap/dist/js/bootstrap.bundle.min.js',

    ];

    protected Listener $translate;

    /**
     * path to file after base pass from ModuleconfigController
     *
     * @var array
     */
    protected $cssFiles = [
        // bootstrap
        '/bootstrap/dist/css/bootstrap.min.css',
    ];

    public function __construct()
    {
        // load translation class
        $this->translate = new Listener();
    }

    /**
     * Add js files per method.
     *
     * @param $method __METHOD__ magic constant
     * @return array
     */
    protected function getJsFiles()
    {

                $this->jsFiles[] = '/datatables.net/js/jquery.dataTables.js';
                $this->jsFiles[] = '/datatables.net-bs4/js/dataTables.bootstrap4.min.js';

        return $this->jsFiles;
    }

    /**
     * Add css files per method.
     *
     * @param $method __METHOD__ magic constant
     * @return array
     */
    protected function getCssFiles()
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // adding bootstrap rtl for rtl languages
        if ($session->get('language_direction') === 'rtl') {
            $this->cssFiles[] = '/bootstrap-v4-rtl/dist/css/bootstrap-rtl.min.css';
        }

        $this->cssFiles[] = '/datatables.net-bs4/css/dataTables.bootstrap4.min.css';

        return $this->cssFiles;
    }



    /**
     * @return mixed params object
     */
    protected function getRequestedParams()
    {

        return $this->getRequest()->getQuery() ;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getRequestedParamsArray(): array
    {

        return (array)$this->getRequest()->getQuery() ;
    }
    /**
     * Returns the post params as an array
     */
    protected function getPostParamsArray(): array
    {
        $putParams = [];
        parse_str((string) $this->getRequest()->getContent(), $putParams);
        return $putParams;
    }
    /**
     * return current user id
     *
     * @return int
     */
    protected function getUserId()
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return $session->get('authUserID');
    }

    /**
     * @param $data
     * @param bool $convertToJson
     * @param int $responsecode
     * @return \Laminas\Stdlib\ResponseInterface
     * @comment to use this function return this $response in your controller
     */
    public function responseWithNoLayout($data, $convertToJson = true, $responsecode = 200)
    {

        $response = $this->getResponse();
        $response->setStatusCode($responsecode);
        if ($convertToJson) {
            $response->setContent(json_encode($data));
        } else {
            $response->setContent($data);
        }

        return $response;
    }
}
