<?php

/**
 * Layout and field id checks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use Composer\Pcre\Preg;

final class Identifiers
{
    /**
     * True when $id is a field id (letters, digits, underscore, hyphen).
     */
    public static function isFieldId(string $id): bool
    {
        return $id !== '' && Preg::match('/^[A-Za-z0-9_-]+$/', $id) === 1;
    }

    /**
     * True when $id is a layout id. A layout may contain a dot. A field id may not.
     */
    public static function isLayoutId(string $id): bool
    {
        if ($id === '' || str_contains($id, '..') || str_contains($id, '/') || str_contains($id, '\\')) {
            return false;
        }

        return Preg::match('/^[A-Za-z0-9_.-]+$/', $id) === 1;
    }

    /**
     * Return $id, or throw when it is not a safe field id.
     */
    public static function assertFieldId(string $id): string
    {
        if (!self::isFieldId($id)) {
            throw new \InvalidArgumentException('Invalid identifier');
        }
        return $id;
    }

    /**
     * Return $id, or throw when it is not a safe layout id.
     */
    public static function assertLayoutId(string $id): string
    {
        if (!self::isLayoutId($id)) {
            throw new \InvalidArgumentException('Invalid identifier');
        }
        return $id;
    }

    /**
     * list_options.option_id may contain spaces or '+'.
     */
    public static function isSafeStoredOptionId(string $id): bool
    {
        return $id !== '' && !str_contains($id, '..') && !str_contains($id, '/') && !str_contains($id, '\\');
    }
}
