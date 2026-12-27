<?php

/**
 * Declarative HTTP route contributed by core or a plugin.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Plugin;

use InvalidArgumentException;

/**
 * Immutable route descriptor. Paths should use the core-owned `/_oe/...`
 * prefix so mobile and UI clients never depend on custom_modules filesystem URLs.
 */
final readonly class RouteDefinition
{
    public const ATTR_CONTROLLER = '_controller';

    public const ATTR_AUTH = '_auth';

    public const ATTR_ACL = '_acl';

    public const ATTR_CSRF = '_csrf';

    public const ATTR_PLUGIN = '_plugin';

    /**
     * @param non-empty-string $name Symfony route name
     * @param non-empty-string $path Path pattern (e.g. /_oe/derm-ai/health)
     * @param list<non-empty-string> $methods Uppercase HTTP methods
     * @param class-string $controller Invokable controller class or container id
     * @param string|null $acl Optional ACL section/value pair encoded "section:value"
     */
    public function __construct(
        public string $name,
        public string $path,
        public array $methods,
        public string $controller,
        public PluginAuth $auth = PluginAuth::Session,
        public bool $csrf = true,
        public ?string $acl = null,
        public ?string $pluginId = null,
    ) {
        if ($this->name === '') {
            throw new InvalidArgumentException('Route name must be non-empty');
        }
        if ($this->path === '' || !str_starts_with($this->path, '/')) {
            throw new InvalidArgumentException('Route path must be an absolute path starting with /');
        }
        if ($this->methods === []) {
            throw new InvalidArgumentException('Route must declare at least one HTTP method');
        }
        if ($this->controller === '') {
            throw new InvalidArgumentException('Route controller must be non-empty');
        }
    }

    /**
     * @param array{
     *     name: string,
     *     path: string,
     *     methods?: list<string>|string,
     *     controller: class-string|string,
     *     auth?: string|PluginAuth,
     *     csrf?: bool,
     *     acl?: string|null,
     *     plugin?: string|null
     * } $data
     */
    public static function fromArray(array $data, ?string $defaultPluginId = null): self
    {
        $methods = $data['methods'] ?? ['GET'];
        if (is_string($methods)) {
            $methods = [$methods];
        }
        $normalizedMethods = [];
        foreach ($methods as $method) {
            $normalizedMethods[] = strtoupper((string) $method);
        }

        $auth = $data['auth'] ?? PluginAuth::Session;
        if (is_string($auth)) {
            $auth = PluginAuth::from(strtolower($auth));
        }

        return new self(
            name: (string) $data['name'],
            path: (string) $data['path'],
            methods: $normalizedMethods,
            controller: (string) $data['controller'],
            auth: $auth,
            csrf: (bool) ($data['csrf'] ?? ($auth !== PluginAuth::None)),
            acl: isset($data['acl']) ? (string) $data['acl'] : null,
            pluginId: isset($data['plugin']) ? (string) $data['plugin'] : $defaultPluginId,
        );
    }

    /**
     * Defaults stored on the Symfony Route for middleware and the controller resolver.
     *
     * @return array<string, scalar|null>
     */
    public function routeDefaults(): array
    {
        return [
            self::ATTR_CONTROLLER => $this->controller,
            self::ATTR_AUTH => $this->auth->value,
            self::ATTR_CSRF => $this->csrf ? '1' : '0',
            self::ATTR_ACL => $this->acl,
            self::ATTR_PLUGIN => $this->pluginId,
        ];
    }
}
