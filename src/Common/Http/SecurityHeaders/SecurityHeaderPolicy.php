<?php

/**
 * The security headers to send with every response
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http\SecurityHeaders;

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Defaults, not mandates: a header the page already set always wins, so a
 * page can be stricter (the login pages) or looser than the site.
 */
final readonly class SecurityHeaderPolicy
{
    /** The environment value that stops OpenEMR sending a header. */
    private const OFF = 'off';

    /** @param array<string, string> $headers value by header name */
    private function __construct(private array $headers, private bool $hasDefaultContentSecurityPolicy)
    {
    }

    /** An unset or blank variable keeps the default. */
    public static function fromEnvironment(ParameterBag $environment): self
    {
        $headers = [];
        foreach (SecurityHeader::cases() as $header) {
            $configured = trim($environment->getString($header->environmentVariable()));
            $value = $configured === '' ? $header->defaultValue() : $configured;
            if ($value !== null && strtolower($value) !== self::OFF) {
                $headers[$header->value] = $value;
            }
        }

        $configuredPolicy = $environment->getString(SecurityHeader::ContentSecurityPolicy->environmentVariable());

        return new self($headers, trim($configuredPolicy) === '');
    }

    /** @return array<string, string> value by header name */
    public function missingFrom(HeaderBag $headers): array
    {
        $missing = array_filter(
            $this->headers,
            static fn(string $name): bool => !$headers->has($name),
            ARRAY_FILTER_USE_KEY,
        );

        $policy = SecurityHeader::ContentSecurityPolicy->value;
        if ($this->hasDefaultContentSecurityPolicy && isset($missing[$policy]) && $this->deniesFraming($headers)) {
            $missing[$policy] = "frame-ancestors 'none'";
        }

        return $missing;
    }

    /**
     * Browsers ignore X-Frame-Options when frame-ancestors is present, so the
     * default policy would otherwise loosen a DENY.
     */
    private function deniesFraming(HeaderBag $headers): bool
    {
        $name = SecurityHeader::FrameOptions->value;

        return strtoupper($headers->get($name) ?? $this->headers[$name] ?? '') === 'DENY';
    }
}
