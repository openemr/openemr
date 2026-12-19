<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\RestApiExtend;

use OpenEMR\Common\Http\HttpRestRequest;
use Symfony\Contracts\EventDispatcher\Event;

class RestApiCreateEvent extends Event
{
    const EVENT_HANDLE = 'restConfig.route_map.create';

    /**
     * RestApiCreateEvent constructor.
     *
     * @param $route_map
     * @param $fhir_route_map
     * @param HttpRestRequest $restRequest
     */
    public function __construct(private $route_map, private $fhir_route_map, private $portal_route_map, private $restRequest = null)
    {
    }

    /**
     * @return mixed
     */
    public function getRouteMap()
    {
        return $this->route_map;
    }

    /**
     * @return mixed
     */
    public function getFHIRRouteMap()
    {
        return $this->fhir_route_map;
    }

    /**
     * @return mixed
     */
    public function getPortalRouteMap()
    {
        return $this->portal_route_map;
    }

    /**
     * @param $route
     * @param $action
     */
    public function addToRouteMap($route, $action)
    {
        $this->route_map[$route] = $action;
    }

    /**
     * @param $route
     * @param $action
     */
    public function addToFHIRRouteMap($route, $action)
    {
        $this->fhir_route_map[$route] = $action;
    }

    /**
     * @param $route
     * @param $action
     */
    public function addToPortalRouteMap($route, $action)
    {
        $this->portal_route_map[$route] = $action;
    }

    /**
     * @return HttpRestRequest
     */
    public function getRestRequest(): HttpRestRequest
    {
        return $this->restRequest;
    }

    /**
     * @param HttpRestRequest $restRequest
     */
    public function setRestRequest(HttpRestRequest $restRequest): void
    {
        $this->restRequest = $restRequest;
    }
}
