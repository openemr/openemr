<?php

/**
 * A short description of the user action being audited.
 *
 * The label is the page or command, not the SQL. Query values are left out.
 * A search term or a secret must not be written into the audit comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\Common\Http\CurrentRequest;

final readonly class AuditRequestLabel
{
    private const int LIMIT = 500;

    /** @var list<string> */
    private const array SECRET_NAMES = [
        'authpass',
        'clearpass',
        'client_secret',
        'csrf_token_form',
        'new_pass',
        'old_pass',
        'pass',
        'password',
        'secret',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'jwt',
        'api_key',
        'apikey',
    ];

    public function __construct(public string $label)
    {
    }

    public static function fromParts(?string $method, ?string $uri, ?string $script): self
    {
        if ($uri === null || $uri === '') {
            $base = ($script !== null && $script !== '') ? basename($script) : 'cli';

            return new self(self::cap('cli ' . $base));
        }

        $verb = ($method !== null && $method !== '') ? strtoupper($method) . ' ' : '';

        return new self(self::cap($verb . self::withoutSecrets($uri)));
    }

    /**
     * The current web request or command. This is the audit boundary, so the
     * server values are read here rather than passed through every caller.
     */
    public static function fromServer(): self
    {
        $request = CurrentRequest::get();

        return self::fromParts(
            $request->getMethod(),
            $request->getRequestUri(),
            $request->server->getString('SCRIPT_NAME'),
        );
    }

    private static function withoutSecrets(string $uri): string
    {
        $parts = parse_url($uri);
        if (!is_array($parts)) {
            $cut = strpos($uri, '?');

            return $cut === false ? $uri : substr($uri, 0, $cut);
        }

        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';
        if ($query === '') {
            return $path === '' ? $uri : $path;
        }

        $params = [];
        parse_str($query, $params);
        $names = [];
        foreach ($params as $name => $value) {
            if (!is_string($name) || self::isSecret($name) || !is_scalar($value)) {
                continue;
            }
            $names[] = $name;
        }
        if ($names === []) {
            return $path === '' ? '/' : $path;
        }

        return $path . '?' . implode('&', $names);
    }

    private static function isSecret(string $name): bool
    {
        $lower = strtolower($name);
        if (in_array($lower, self::SECRET_NAMES, true)) {
            return true;
        }

        return str_contains($lower, 'password')
            || str_contains($lower, 'passwd')
            || str_contains($lower, 'token')
            || str_contains($lower, 'secret')
            || str_contains($lower, 'jwt');
    }

    private static function cap(string $label): string
    {
        if (strlen($label) <= self::LIMIT) {
            return $label;
        }

        // Cut between characters so a multibyte name stays valid UTF-8.
        return mb_strcut($label, 0, self::LIMIT - 3, 'UTF-8') . '...';
    }
}
