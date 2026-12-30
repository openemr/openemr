<?php

/**
 * In-memory PortalSessionAccessor for tests. Stores everything in a plain array and
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Portal;

use OpenEMR\Controllers\Portal\PortalSessionAccessor;

/**
 * In-memory PortalSessionAccessor for tests. Stores everything in a plain array and
 * records mutations so tests can assert against the final state.
 */
final class InMemoryPortalSessionAccessor implements PortalSessionAccessor
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function setMany(array $kvs): void
    {
        foreach ($kvs as $key => $value) {
            $this->data[$key] = $value;
        }
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function removeMany(array $keys): void
    {
        foreach ($keys as $key) {
            unset($this->data[$key]);
        }
    }
}
