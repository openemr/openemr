<?php

/**
 * Contract for front-controller plugins (contribution packages).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Plugin;

/**
 * A plugin contributes services, routes, and event subscribers — it is not a
 * private HTTP kernel. Core never hard-depends on a concrete plugin class;
 * discovery goes through {@see PluginRegistry} and the site enable file.
 */
interface PluginInterface
{
    /**
     * Stable slug used in URLs under `/_oe/{id}/...` (e.g. "derm-ai").
     */
    public function id(): string;

    /**
     * Absolute path to a Firehed-style `services.php` definition file, or null
     * when the plugin has no container definitions yet.
     */
    public function servicesPath(): ?string;

    /**
     * Absolute path to a `routes.php` returning list of route arrays, or null.
     *
     * @see RouteDefinition::fromArray()
     */
    public function routesPath(): ?string;

    /**
     * Event subscriber class names resolved from the container when available.
     *
     * @return list<class-string>
     */
    public function subscribers(): array;
}
