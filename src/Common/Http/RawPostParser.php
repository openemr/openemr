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
    private static int $arraysCreated = 0;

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

        // Native $_POST splits on '&' even when arg_separator.input is ';'.
        return $this->cache = self::parseBodyWithSeparators($raw, '&');
    }

    /**
     * One pair at a time. `parse_str()` stops at `max_input_vars`, which is
     * the limit this parser exists to get past.
     *
     * @internal Exposed for isolated testing of non-default arg_separator.input values.
     *
     * @return array<array-key, mixed>
     */
    public static function parseBodyWithSeparators(string $raw, ?string $argSeparatorInput = null): array
    {
        // Browsers send NUL as %00. Stopping at a raw one would save only part of the form.
        if (str_contains($raw, "\0")) {
            throw new RawPostParserException('Raw POST body contains a NUL byte.');
        }
        $conversion = self::resolveHttpInputConversion($raw);
        $parsed = [];
        self::$arraysCreated = 0;
        foreach (self::pairs($raw, $argSeparatorInput) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $key = urldecode($parts[0]);
            $value = urldecode($parts[1] ?? '');
            if ($conversion !== null) {
                [$toEncoding, $fromEncoding] = $conversion;
                $key = self::convertInputEncoding($key, $toEncoding, $fromEncoding);
                $value = self::convertInputEncoding($value, $toEncoding, $fromEncoding);
            }
            $nul = strpos($key, "\0");
            if ($nul !== false) {
                $key = substr($key, 0, $nul);
            }
            if (self::nestingExceeds($key)) {
                continue;
            }
            self::assign($parsed, $key, $value);
        }

        return $parsed;
    }

    /**
     * When PHP's mbstring.encoding_translation is enabled, native POST decoding
     * converts field names and values from the configured HTTP input encoding
     * to the internal encoding. Mirror that conversion so replacing $_POST preserves it.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function resolveHttpInputConversion(string $raw): ?array
    {
        if (!extension_loaded('mbstring')) {
            return null;
        }
        $enabled = ini_get('mbstring.encoding_translation');
        if ($enabled === false || !filter_var($enabled, FILTER_VALIDATE_BOOL)) {
            return null;
        }
        $to = mb_internal_encoding();
        $detected = mb_http_input('P');
        if (is_string($detected) && $detected !== '') {
            if (strcasecmp($detected, 'pass') === 0 || strcasecmp($detected, $to) === 0) {
                return null;
            }
            return [$to, $detected];
        }
        $from = '';
        foreach (['mbstring.http_input', 'input_encoding', 'default_charset'] as $iniKey) {
            $val = ini_get($iniKey);
            if (is_string($val) && trim($val) !== '') {
                $from = trim($val);
                break;
            }
        }
        if ($from === '') {
            $from = 'UTF-8';
        }
        if (strcasecmp($from, 'pass') === 0 || strcasecmp($from, $to) === 0) {
            return null;
        }
        if (strcasecmp($from, 'auto') === 0 || str_contains($from, ',')) {
            $candidates = strcasecmp($from, 'auto') === 0
                ? mb_detect_order()
                : array_values(array_filter(array_map(trim(...), explode(',', $from)), static fn (string $c): bool => $c !== ''));
            try {
                $resolved = mb_detect_encoding(urldecode($raw), $candidates, true);
            } catch (\ValueError $e) {
                throw new RawPostParserException('Invalid mbstring HTTP input encoding configuration.', 0, $e);
            }
            if (!is_string($resolved) || strcasecmp($resolved, $to) === 0) {
                return null;
            }
            return [$to, $resolved];
        }
        return [$to, $from];
    }

    private static function convertInputEncoding(string $text, string $toEncoding, string $fromEncoding): string
    {
        try {
            $converted = mb_convert_encoding($text, $toEncoding, $fromEncoding);
        } catch (\ValueError $e) {
            throw new RawPostParserException('Invalid mbstring HTTP input encoding configuration.', 0, $e);
        }
        if (!is_string($converted)) {
            throw new RawPostParserException('Raw POST field could not be converted from configured input encoding.');
        }
        return $converted;
    }

    /**
     * `parse_str()` splits on every character of `arg_separator.input`.
     * The usual value is `&`. A site that adds `;` in php.ini is honored.
     * The setting cannot be changed from inside a request.
     *
     * Yields one pair at a time so the body is not copied into an array of pairs.
     *
     * @return \Generator<int, string>
     */
    private static function pairs(string $raw, ?string $configuredSeparators = null): \Generator
    {
        $separators = $configuredSeparators ?? ini_get('arg_separator.input');
        if (!is_string($separators) || $separators === '') {
            $separators = '&';
        }
        // A restored patient form can be large, but a body made of separators
        // must not allocate one pair per byte and exhaust memory.
        $separatorCount = 0;
        $sepLen = strlen($separators);
        for ($j = 0; $j < $sepLen; $j++) {
            $separatorCount += substr_count($raw, $separators[$j]);
        }
        if ($separatorCount > self::pairBudget()) {
            throw new RawPostParserException('Raw POST body has too many field separators.');
        }
        // strpos finds the next separator in C. A byte-by-byte loop in PHP
        // is much slower on a large demographics post.
        $start = 0;
        $length = strlen($raw);
        while ($start <= $length) {
            $next = $length;
            $sepLen = strlen($separators);
            for ($s = 0; $s < $sepLen; $s++) {
                $found = strpos($raw, $separators[$s], $start);
                if ($found !== false && $found < $next) {
                    $next = $found;
                }
            }
            // substr() copies a pair that is not the whole body. Refuse a pair
            // that cannot fit before that copy, and before explode() and urldecode().
            self::guardDecodedSize($next - $start);
            yield substr($raw, $start, $next - $start);
            if ($next === $length) {
                break;
            }
            $start = $next + 1;
        }
    }



    /**
     * urldecode copies the field. A single huge key or value can otherwise
     * exhaust memory and abort the request instead of failing cleanly.
     */
    private static function guardDecodedSize(int $encodedLength): void
    {
        $limitRaw = ini_get('memory_limit');
        if ($limitRaw === '' || $limitRaw === '-1') {
            return;
        }
        // A small field fits in memory the allocator already reserved.
        // Checking it against reserved usage rejects a restored form after earlier work.
        if ($encodedLength < 1024 * 1024) {
            return;
        }
        // The pair copy, explode(), and urldecode() can each hold the field.
        $needed = $encodedLength * 3;
        if ((memory_get_usage(true) + $needed) > self::memoryLimitBytes()) {
            throw new RawPostParserException('Raw POST field is too large for the available memory.');
        }
    }

    private static function noteArray(): void
    {
        self::$arraysCreated++;
        if (self::$arraysCreated > self::arrayBudget()) {
            throw new RawPostParserException('Raw POST body nests too many arrays.');
        }
    }

    private static function arrayBudget(): int
    {
        $limit = min(256 * 1024 * 1024, self::memoryLimitBytes());
        return max(1000, intdiv($limit, 4096));
    }

    private static function pairBudget(): int
    {
        // Each pair becomes strings and array entries, and the request rebuild copies them.
        // Use the configured limit, not the memory still free. Earlier work in the
        // same process, including coverage, must not reject a restored patient form.
        $limit = min(256 * 1024 * 1024, self::memoryLimitBytes());
        return max(1000, intdiv($limit, 2048));
    }

    private static function memoryLimitBytes(): int
    {
        $raw = ini_get('memory_limit');
        if (trim($raw) === '' || trim($raw) === '-1') {
            return 256 * 1024 * 1024;
        }
        $bytes = ini_parse_quantity($raw);
        if ($bytes < 0) {
            return 256 * 1024 * 1024;
        }
        return max($bytes, 1);
    }

    /**
     * A run of `[...]` pairs past `max_input_nesting_level` drops that
     * field. A `[` inside an index, or an unclosed `[`, is not another
     * level. The rest of the body is kept, and an earlier field of the
     * same name is kept too.
     */
    private static function nestingExceeds(string $key): bool
    {
        $configured = ini_get('max_input_nesting_level');
        $limit = is_string($configured) && ctype_digit($configured) ? (int) $configured : 64;
        $start = strpos($key, '[');
        if ($start === false) {
            return false;
        }
        $depth = 0;
        $offset = $start;
        $length = strlen($key);
        while ($offset < $length && $key[$offset] === '[') {
            $end = strpos($key, ']', $offset + 1);
            $depth++;
            if ($end === false || $depth > $limit) {
                break;
            }
            $offset = $end + 1;
        }

        return $depth > $limit;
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
            self::noteArray();
        }
        self::assignRest($parsed[$name], $trimmed, $value, $bracket);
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
    private static function assignRest(array &$node, string $key, string $value, int $offset): void
    {
        $length = strlen($key);
        $onlyEmpty = false;
        if ($offset + 2 === $length) {
            $onlyEmpty = $key[$offset] === '[' && $key[$offset + 1] === ']';
        }
        if ($offset >= $length || $onlyEmpty) {
            self::appendValue($node, $value);
            return;
        }
        if ($key[$offset] !== '[') {
            self::appendValue($node, $value);
            return;
        }
        $end = strpos($key, ']', $offset + 1);
        if ($end === false) {
            self::appendValue($node, $value);
            return;
        }
        $index = substr($key, $offset + 1, $end - $offset - 1);
        $next = $end + 1;
        $hasNext = $next < $length && $key[$next] === '[' && strpos($key, ']', $next + 1) !== false;
        if ($index === '' || self::blankIndex($index)) {
            if (!$hasNext) {
                self::appendValue($node, $value);
                return;
            }
            if (!self::appendValue($node, [])) {
                return;
            }
            self::noteArray();
            $slot = array_key_last($node);
            if (!is_int($slot) || !is_array($node[$slot])) {
                return;
            }
            self::assignRest($node[$slot], $key, $value, $next);
            return;
        }
        $stored = self::indexKey($index);
        if (!$hasNext) {
            $node[$stored] = $value;
            return;
        }
        if (!isset($node[$stored]) || !is_array($node[$stored])) {
            $node[$stored] = [];
            self::noteArray();
        }
        self::assignRest($node[$stored], $key, $value, $next);
    }

    /**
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

    /**
     * A one-character space, tab, or other ASCII space is an empty index.
     * Two spaces stay a literal key. That is what `parse_str()` does.
     */
    private static function blankIndex(string $index): bool
    {
        return strlen($index) === 1 && ctype_space($index);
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
