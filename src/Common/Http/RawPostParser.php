<?php

/**
 * RawPostParser — re-parses the raw POST body, sidestepping the
 * `max_input_vars` truncation that drops fields from `$_POST` when a form
 * posts more variables than the PHP configured ceiling.
 *
 * The browser sends the full body for an `application/x-www-form-urlencoded`
 * POST; PHP just refuses to expose more than `max_input_vars` of it through
 * `$_POST`. `parse_str()` is bound by the same limit, so this parser reads
 * each pair itself.
 *
 * `post_max_size` still caps how much of the body PHP ever exposes via
 * `php://input`. If the body exceeds that ceiling PHP silently discards the
 * tail and `parse_str()` would happily parse the truncated bytes; the parser
 * compares the bytes it read against the request's `Content-Length` and
 * throws when they diverge, so post_max_size truncation never reaches the
 * caller as a quiet partial result.
 *
 * Use only for `application/x-www-form-urlencoded` POSTs. Multipart bodies
 * (file uploads) cannot be re-parsed this way: PHP consumes them before
 * `php://input` is populated. The constructor enforces this.
 *
 * Designed as an instance class so each request gets its own cache and tests
 * get fresh state per test method. Inject at the controller boundary; do not
 * call from inside services.
 *
 * `fromGlobals()` reads the `Content-Type` and `Content-Length` headers from
 * `CurrentRequest::get()`, a transitional seam for the legacy scripts that
 * call it.
 *
 * A browser percent-encodes a bracket, so a multiple select arrives as
 * `name%5B%5D=`. The body is parsed one pair at a time, the same way
 * PHP parses `name[]`, so the list is not cut off at `max_input_vars`
 * and a later pair cannot collapse an earlier one. An explicit index
 * stays on that index.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Andrew Alanis <progradedteam@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use OpenEMR\Common\Utils\ValidationUtils;

final class RawPostParser
{
    /**
     * Cached parsed result. `array-key` because `parse_str()` coerces numeric
     * top-level keys to integers (e.g. a body containing `42=foo` yields
     * `[42 => 'foo']`), matching the shape `$_POST` would have had.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $cache = null;

    public function __construct(
        private readonly RawRequestBodyReader $reader,
        private readonly string $contentType,
        private readonly ?int $contentLength = null,
    ) {
    }

    /**
     * Factory using the request's Content-Type / Content-Length headers and
     * the default php://input stream — the production path. Tests of the
     * parsing itself should construct directly.
     */
    public static function fromGlobals(): self
    {
        // The body itself must stay raw: the whole point of this class is
        // that $_POST, and therefore $request->request, is already truncated.
        $headers = CurrentRequest::get()->headers;
        // Ignore a malformed Content-Length rather than guess at it. A length
        // of 0 can never flag truncation, so treating it as absent is safe.
        $contentLength = ValidationUtils::parsePositiveInt($headers->get('Content-Length'));
        return new self(
            new RawRequestBodyReader(),
            $headers->get('Content-Type') ?? '',
            $contentLength,
        );
    }

    /**
     * Returns the POST body re-parsed without max_input_vars truncation.
     * Result is cached per instance.
     *
     * @return array<array-key, mixed>
     *
     * @throws RawPostParserException if the request is multipart/form-data
     *                                (php://input is not populated by PHP),
     *                                if the raw body cannot be read, if the
     *                                bytes read are shorter than the request's
     *                                Content-Length (post_max_size truncation).
     */
    public function parse(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        if (stripos($this->contentType, 'multipart/form-data') !== false) {
            throw new RawPostParserException(
                'RawPostParser cannot read multipart/form-data bodies; PHP consumes them before php://input is available.',
            );
        }

        $raw = $this->reader->read();

        // post_max_size truncation guard. PHP silently discards body bytes
        // past post_max_size before php://input is populated; parse_str
        // would then happily parse the truncated bytes and we'd produce a
        // partial-but-plausible $_POST. Compare bytes read against the
        // request's advertised length so the failure surfaces loudly.
        if ($this->contentLength !== null && strlen($raw) < $this->contentLength) {
            throw new RawPostParserException(
                sprintf(
                    'Raw body truncated: read %d bytes, Content-Length %d (likely exceeds post_max_size)',
                    strlen($raw),
                    $this->contentLength,
                ),
            );
        }

        if ($raw === '') {
            return $this->cache = [];
        }

        return $this->cache = self::parseBody($raw);
    }

    /**
     * One pair at a time. `parse_str()` stops at `max_input_vars`, which is
     * the limit this parser exists to get past.
     *
     * @return array<array-key, mixed>
     */
    private static function parseBody(string $raw): array
    {
        $parsed = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $key = urldecode($parts[0]);
            $value = urldecode($parts[1] ?? '');
            self::assign($parsed, $key, $value);
        }

        return $parsed;
    }

    /**
     * @param array<array-key, mixed> $parsed
     */
    private static function assign(array &$parsed, string $key, string $value): void
    {
        $trimmed = ltrim($key, ' ');
        if ($trimmed === '' || str_starts_with($trimmed, '[')) {
            return;
        }
        $bracket = strpos($trimmed, '[');
        if ($bracket === false || strpos($trimmed, ']', $bracket) === false) {
            $parsed[str_replace([' ', '.', '['], '_', $trimmed)] = $value;
            return;
        }
        $name = self::topLevelName(substr($trimmed, 0, $bracket));
        if (!isset($parsed[$name]) || !is_array($parsed[$name])) {
            $parsed[$name] = [];
        }
        self::assignRest($parsed[$name], substr($trimmed, $bracket), $value);
    }

    /**
     * PHP turns a space or a dot in the top-level name into an underscore
     * and drops leading spaces. Text inside brackets is left as it was.
     */
    private static function topLevelName(string $name): string
    {
        return str_replace([' ', '.'], '_', ltrim($name, ' '));
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function assignRest(array &$node, string $rest, string $value): void
    {
        if ($rest === '' || $rest === '[]') {
            self::appendValue($node, $value);
            return;
        }
        if (!str_starts_with($rest, '[')) {
            self::appendValue($node, $value);
            return;
        }
        $end = strpos($rest, ']');
        if ($end === false) {
            self::appendValue($node, $value);
            return;
        }
        $index = substr($rest, 1, $end - 1);
        $after = substr($rest, $end + 1);
        $hasNext = str_starts_with($after, '[') && strpos($after, ']') !== false;
        if ($index === '') {
            if (!$hasNext) {
                self::appendValue($node, $value);
                return;
            }
            if (!self::appendValue($node, [])) {
                return;
            }
            $slot = array_key_last($node);
            if (!is_int($slot) || !is_array($node[$slot])) {
                return;
            }
            self::assignRest($node[$slot], $after, $value);
            return;
        }
        $key = self::indexKey($index);
        if (!$hasNext) {
            $node[$key] = $value;
            return;
        }
        if (!isset($node[$key]) || !is_array($node[$key])) {
            $node[$key] = [];
        }
        self::assignRest($node[$key], $after, $value);
    }

    /**
     * The next integer index after the platform maximum cannot be stored.
     * Skip that one value and keep the fields that follow it.
     *
     * @param array<array-key, mixed> $node
     */
    private static function appendValue(array &$node, mixed $value): bool
    {
        if (array_key_exists(PHP_INT_MAX, $node)) {
            return false;
        }
        $node[] = $value;

        return true;
    }

    private static function indexKey(string $index): int|string
    {
        if ($index !== '' && ctype_digit($index) && (string) (int) $index === $index) {
            return (int) $index;
        }

        return $index;
    }

    /**
     * A restored field. filter_input still reads the truncated input, so the save has to read this array.
     *
     * @param array<array-key, mixed> $post
     */
    public static function postedString(array $post, string $key): ?string
    {
        if (!array_key_exists($key, $post)) {
            return null;
        }
        $value = $post[$key];

        return is_string($value) ? $value : null;
    }

    /**
     * Boundary helper for legacy scripts: parse the raw body and write the
     * result into `$_POST` so the downstream code's existing reads
     * (`$_POST[...]`, `formData()`, `trimPost()`) see the full body. Also
     * rebuilds `$_REQUEST` from `$_GET`, the new `$_POST`, and `$_COOKIE`
     * because PHP builds `$_REQUEST` once at request start from the
     * (truncated) `$_POST` and never re-derives it; legacy handlers that
     * read loop bounds or money-disposition fields out of `$_REQUEST` would
     * otherwise still see the pre-truncation values.
     *
     * Refuses to overwrite a non-empty `$_POST` with an empty parsed array,
     * which would happen if `php://input` was already consumed by another
     * layer in the request lifecycle. That branch returns the existing
     * `$_POST` unchanged rather than wiping the user's submission.
     *
     * @return array<array-key, mixed>
     *
     * @throws RawPostParserException — see parse().
     */
    public function applyToGlobals(): array
    {
        $parsed = $this->parse();

        if ($parsed === [] && $_POST !== []) {
            // php://input was already consumed by some earlier layer and
            // we'd be silently clobbering PHP's truncated $_POST with
            // nothing. That is strictly worse than the truncation bug; bail.
            return $_POST;
        }

        $_POST = $parsed;

        // Re-derive $_REQUEST from the new $_POST plus existing $_GET and
        // $_COOKIE. PHP's request_order ini setting governs the order; the
        // default "GP" is honoured by walking GET first, then POST. We
        // intentionally do not include $_COOKIE here unless request_order
        // mentions 'C', matching PHP's own builder.
        $order = ini_get('request_order') ?: ini_get('variables_order') ?: 'GP';
        $request = [];
        for ($i = 0, $n = strlen($order); $i < $n; $i++) {
            $source = match ($order[$i]) {
                'G' => $_GET,
                'P' => $_POST,
                'C' => $_COOKIE,
                default => null,
            };
            if (is_array($source)) {
                $request = array_replace($request, $source);
            }
        }
        $_REQUEST = $request;

        return $parsed;
    }
}
