<?php

/**
 * Base64 decoding that keeps base64_decode()'s non-strict behavior, for input
 * that has not yet been checked to be canonical.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

/**
 * Prefer ParagonIE\ConstantTime\Base64::decode($s, true), which throws on bad
 * input. Each call here marks a decode whose input still needs that check.
 */
final class LenientBase64
{
    /**
     * Never fails. Drops every byte outside the base64 alphabet (whitespace
     * included), ignores misplaced padding, and drops a trailing partial
     * quantum, so malformed input decodes to wrong bytes rather than an error.
     * Null decodes to an empty string, as base64_decode(null) did, because
     * untyped legacy callers can pass a missing field.
     */
    public static function decode(?string $encoded): string
    {
        return $encoded === null ? '' : base64_decode($encoded);
    }
}
