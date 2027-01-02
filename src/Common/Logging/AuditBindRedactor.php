<?php

/**
 * Hide a social security number in an audit comment.
 *
 * When a statement names ss, ssn, or subscriber_ss:
 * - a read replaces every quoted literal, nine-digit run, and bind with [redacted];
 * - a write joins adjacent string literals and encrypts every nine-digit run
 *   (allowing up to four separator characters between digits) and any
 *   hex-encoded literal whose decoded bytes contain one, in the statement and
 *   in every bind, wrapped in {ssn}...{/ssn} markers.
 * When a bind carries a JSON or PHP-serialized ss, ssn, or subscriber_ss key
 * (such as portal profile review payloads), it is treated the same way even if
 * the SQL does not name those columns.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use Composer\Pcre\Preg;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Utils\Json;
use Psr\Log\LoggerInterface;

final class AuditBindRedactor
{
    private const START = '{ssn}';
    private const END = '{/ssn}';
    private const PREFIX = 'audit-ssn:';

    /**
     * Nine digits with up to four separator characters between adjacent digits.
     * Excludes SQL/JSON delimiters so separate values are not merged.
     * The separator repetition is atomic/possessive to prevent PCRE backtracking
     * DoS on repeated backslashes or slashes. Binary (non-UTF-8) inputs use the
     * byte-mode variant so PCRE never throws on raw UUID binds.
     */
    private const DIGIT_STEP = '\d(?>\x5c/|\x5c\x5c|[^\dA-Za-z\r\n\x27",();{}\[\]:]){0,4}+';
    private const NINE_DIGIT_RUN = '(?<!\d)(?:' . self::DIGIT_STEP . '){8}\d(?!\d)';

    /**
     * When a second run starts inside the first, match only up to that start, so the
     * next match covers the second run in full. In "1980 123-45-6789", the first run
     * is "1980 123-45"; matching all of it would leave "-6789" readable.
     */
    private const NINE_DIGIT_CORE = '(?:(?=' . self::NINE_DIGIT_RUN . ')(?:' . self::DIGIT_STEP . '){1,8}?(?=' . self::NINE_DIGIT_RUN . ')|' . self::NINE_DIGIT_RUN . ')';
    private const NINE_DIGIT_PATTERN_BYTES = '#' . self::NINE_DIGIT_CORE . '#';
    private const NINE_DIGIT_PATTERN_UTF8 = '#' . self::NINE_DIGIT_CORE . '#u';
    private const HEX_LITERAL_CORE = '(?<![A-Za-z0-9_])(?:[Xx]\x27([0-9A-Fa-f]{2,})\x27|0x([0-9A-Fa-f]{2,})(?![A-Za-z0-9_]))';
    private const WRITE_TOKEN_PATTERN_BYTES = '#(?:' . self::HEX_LITERAL_CORE . '|' . self::NINE_DIGIT_CORE . ')#';
    private const WRITE_TOKEN_PATTERN_UTF8 = '#(?:' . self::HEX_LITERAL_CORE . '|' . self::NINE_DIGIT_CORE . ')#u';
    private const UNQUOTED_HEX_PATTERN = '/(?<![A-Za-z0-9_])0x[0-9A-Fa-f]+(?![A-Za-z0-9_])/';

    /**
     * @param array<int|string, mixed> $binds
     */
    public static function comment(
        string $statement,
        array $binds,
        ?CryptoInterface $crypto = null,
        ?LoggerInterface $logger = null,
    ): string {
        $sqlSensitive = self::namesSensitiveColumn($statement);
        $hasSensitiveBind = false;
        if (!$sqlSensitive) {
            foreach ($binds as $value) {
                $text = self::asText($value);
                if ($text !== null && self::hasSensitiveStructuredKey($text)) {
                    $hasSensitiveBind = true;
                    break;
                }
            }
            if (!$hasSensitiveBind) {
                return self::withBinds($statement, $binds, static fn (mixed $value): string => self::quote($value));
            }
        }

        $write = self::isWrite($statement);

        if ($sqlSensitive) {
            $statement = $write
                ? self::encryptWriteStatement(self::joinAdjacentLiterals($statement), $crypto, $logger)
                : self::redactReadStatement($statement);
        }

        return self::withBinds(
            $statement,
            $binds,
            static function (mixed $value) use ($sqlSensitive, $write, $crypto, $logger): string {
                $text = self::decodeJsonEscapes(self::asText($value));
                if (!$sqlSensitive) {
                    if ($text === null || !self::hasSensitiveStructuredKey($text)) {
                        return self::quote($value);
                    }
                    if (!$write) {
                        return "'[redacted]'";
                    }

                    return "'" . self::encryptNineDigitRuns($text, $crypto, $logger) . "'";
                }

                if (!$write) {
                    return "'[redacted]'";
                }
                if ($text === null) {
                    return self::quote($value);
                }

                return "'" . self::encryptNineDigitRuns($text, $crypto, $logger) . "'";
            }
        );
    }

    /**
     * Show marked numbers to a viewer who may read them (admin/super).
     * Anyone else sees [redacted]. Uses a linear strpos() scan (no PCRE
     * backtracking) and shows only values with the audit-ssn: prefix, so
     * reveal() cannot act as a cross-context decryption oracle.
     */
    public static function reveal(string $comment, CryptoInterface $crypto, bool $allowed): string
    {
        $startLen = strlen(self::START);
        $endLen = strlen(self::END);
        $out = '';
        $pos = 0;
        $lastClose = -1;

        while (true) {
            $open = strpos($comment, self::START, $pos);
            if ($open === false) {
                $out .= substr($comment, $pos);
                break;
            }
            if ($lastClose < $open + $startLen) {
                $foundClose = strpos($comment, self::END, $open + $startLen);
                if ($foundClose === false) {
                    $out .= substr($comment, $pos);
                    break;
                }
                $lastClose = $foundClose;
            }
            $close = $lastClose;
            $nextOpen = strpos($comment, self::START, $open + $startLen);
            if ($nextOpen !== false && $nextOpen < $close) {
                $out .= substr($comment, $pos, $nextOpen - $pos);
                $pos = $nextOpen;
                continue;
            }

            $out .= substr($comment, $pos, $open - $pos);
            $payload = substr($comment, $open + $startLen, $close - ($open + $startLen));
            if (!$allowed) {
                $out .= '[redacted]';
            } else {
                try {
                    $decrypted = $crypto->decryptFromDatabase($payload);
                    if ($decrypted !== '' && $decrypted !== $payload && str_starts_with($decrypted, self::PREFIX)) {
                        $out .= substr($decrypted, strlen(self::PREFIX));
                    } else {
                        $out .= '[redacted]';
                    }
                } catch (CryptoGenException) {
                    $out .= '[redacted]';
                }
            }
            $pos = $close + $endLen;
        }

        return $out;
    }

    private static function namesSensitiveColumn(string $statement): bool
    {
        return Preg::isMatch('/\b(?:ss|ssn|subscriber_ss)\b/i', $statement);
    }

    private static function hasSensitiveStructuredKey(string $text): bool
    {
        return Preg::isMatch('/(?:"(?:ss|ssn|subscriber_ss)"\s*:|s:(?:2:"ss"|3:"ssn"|13:"subscriber_ss");)/i', $text);
    }

    private static function isWrite(string $statement): bool
    {
        $stripped = self::stripLeadingComments($statement);
        $verb = strtolower(strtok($stripped, " \t\n\r(") ?: '');
        if (in_array($verb, ['insert', 'replace', 'update', 'delete'], true)) {
            return true;
        }
        if ($verb !== 'with') {
            return false;
        }

        return Preg::isMatch('/\)\s*(?:insert|replace|update|delete)\b/i', $stripped);
    }

    private static function stripLeadingComments(string $sql): string
    {
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && str_contains(" \t\n\r\f\x0b", $sql[$i])) {
                $i++;
            }
            if ($i + 1 < $len && $sql[$i] === '/' && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    return '';
                }
                $i = $end + 2;
                continue;
            }
            if ($i + 1 < $len && $sql[$i] === '-' && $sql[$i + 1] === '-' && ($i + 2 === $len || str_contains(" \t\n\r", $sql[$i + 2]))) {
                $nl = strpos($sql, "\n", $i + 2);
                if ($nl === false) {
                    return '';
                }
                $i = $nl + 1;
                continue;
            }
            if ($i < $len && $sql[$i] === '#') {
                $nl = strpos($sql, "\n", $i + 1);
                if ($nl === false) {
                    return '';
                }
                $i = $nl + 1;
                continue;
            }
            break;
        }

        return substr($sql, $i);
    }

    /**
     * In a sensitive READ statement, replace every quoted string literal with
     * '[redacted]' and every remaining unquoted nine-digit run with [redacted].
     */
    private static function redactReadStatement(string $sql): string
    {
        $out = '';
        foreach (self::segments($sql) as $segment) {
            $out .= match ($segment[0]) {
                "'", '"' => $segment[0] . '[redacted]' . $segment[0],
                '`' => Preg::replace(self::nineDigitPatternFor($segment), '[redacted]', $segment),
                default => self::redactReadCode($segment),
            };
        }

        return $out;
    }

    /**
     * In a sensitive WRITE statement, look for hex literals only outside quotes,
     * so '0x123456789' is read as text holding nine digits, not as a hex number.
     */
    private static function encryptWriteStatement(
        string $sql,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
    ): string {
        $out = '';
        $code = '';
        foreach (self::segments($sql) as $segment) {
            $isHexLiteral = $segment[0] === "'" && Preg::isMatch('/(?<![A-Za-z0-9_])[Xx]$/D', substr($code, -2));
            if ($isHexLiteral || !in_array($segment[0], ["'", '"', '`'], true)) {
                $code .= $segment;
                continue;
            }
            $out .= self::encryptWriteTokens($code, true, $crypto, $logger);
            $out .= self::encryptNineDigitRuns($segment, $crypto, $logger);
            $code = '';
        }

        return $out . self::encryptWriteTokens($code, true, $crypto, $logger);
    }

    /**
     * Split SQL into quoted strings, backtick identifiers, and the code and
     * comments between them. A quote inside a comment does not open a string.
     *
     * @return list<non-empty-string>
     */
    private static function segments(string $sql): array
    {
        $len = strlen($sql);
        $segments = [];
        $start = 0;
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            if (substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                continue;
            }
            if ($ch === '#' || substr($sql, $i, 2) === '--') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if (!in_array($ch, ["'", '"', '`'], true)) {
                $i++;
                continue;
            }
            $end = self::scanQuoted($sql, $i, $ch);
            $segments[] = substr($sql, $start, $i - $start);
            $segments[] = substr($sql, $i, $end - $i);
            $start = $end;
            $i = $end;
        }
        $segments[] = substr($sql, $start);

        return array_values(array_filter($segments, static fn (string $segment): bool => $segment !== ''));
    }

    /**
     * Join adjacent MySQL string literals separated only by whitespace or block
     * comments, e.g. '123' '45' '6789' -> '123456789'.
     */
    private static function joinAdjacentLiterals(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $cEnd = strpos($sql, '*/', $i + 2);
                $chunk = $cEnd === false ? substr($sql, $i) : substr($sql, $i, $cEnd + 2 - $i);
                $out .= $chunk;
                $i += strlen($chunk);
                continue;
            }
            if (($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') || $ch === '#') {
                $nl = strpos($sql, "\n", $i);
                $chunk = $nl === false ? substr($sql, $i) : substr($sql, $i, $nl + 1 - $i);
                $out .= $chunk;
                $i += strlen($chunk);
                continue;
            }
            if ($ch === '`') {
                $bEnd = self::scanQuoted($sql, $i, '`');
                $out .= substr($sql, $i, $bEnd - $i);
                $i = $bEnd;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $end = self::scanQuoted($sql, $i, $ch);
                $closed = $end >= $i + 2 && $sql[$end - 1] === $ch;
                $content = $closed ? substr($sql, $i + 1, $end - $i - 2) : substr($sql, $i + 1);
                $i = $end;

                while ($i < $len) {
                    $j = $i;
                    while ($j < $len) {
                        if (str_contains(" \t\n\r\f\x0b", $sql[$j])) {
                            $j++;
                        } elseif ($j + 1 < $len && $sql[$j] === '/' && $sql[$j + 1] === '*') {
                            $cEnd = strpos($sql, '*/', $j + 2);
                            if ($cEnd === false) {
                                break;
                            }
                            $j = $cEnd + 2;
                        } else {
                            break;
                        }
                    }
                    if ($closed && $j > $i && $j < $len && $sql[$j] === $ch) {
                        $nextEnd = self::scanQuoted($sql, $j, $ch);
                        $closed = $nextEnd >= $j + 2 && $sql[$nextEnd - 1] === $ch;
                        $content .= $closed ? substr($sql, $j + 1, $nextEnd - $j - 2) : substr($sql, $j + 1);
                        $i = $nextEnd;
                        continue;
                    }
                    break;
                }
                $out .= $ch . $content . ($closed ? $ch : '');
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Return the index immediately after the closing quote of a quoted literal
     * starting at $start with delimiter $quote.
     */
    private static function scanQuoted(string $sql, int $start, string $quote): int
    {
        $len = strlen($sql);
        $i = $start + 1;
        while ($i < $len) {
            if ($sql[$i] === '\\' && $i + 1 < $len) {
                $i += 2;
                continue;
            }
            if ($sql[$i] === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $i += 2;
                    continue;
                }

                return $i + 1;
            }
            $i++;
        }

        return $len;
    }

    /**
     * @return non-empty-string
     */
    private static function nineDigitPatternFor(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8')
            ? self::NINE_DIGIT_PATTERN_UTF8
            : self::NINE_DIGIT_PATTERN_BYTES;
    }

    /**
     * @return non-empty-string
     */
    private static function writeTokenPatternFor(string $text, bool $allowHexLiterals): string
    {
        if (!$allowHexLiterals) {
            return self::nineDigitPatternFor($text);
        }

        return mb_check_encoding($text, 'UTF-8')
            ? self::WRITE_TOKEN_PATTERN_UTF8
            : self::WRITE_TOKEN_PATTERN_BYTES;
    }

    private static function redactReadCode(string $codeBuf): string
    {
        $redacted = Preg::replace(self::UNQUOTED_HEX_PATTERN, '[redacted]', $codeBuf);

        return Preg::replace(self::nineDigitPatternFor($redacted), '[redacted]', $redacted);
    }

    /**
     * Decode tabs and \uXXXX escapes in JSON with a sensitive key, for the log copy
     * only, so an escaped dash or space still counts as a separator. Escaped quotes,
     * backslashes, and other control characters stay escaped.
     */
    private static function decodeJsonEscapes(?string $text): ?string
    {
        if ($text === null || !Preg::isMatch('/"(?:ss|ssn|subscriber_ss)"\s*:/i', $text)) {
            return $text;
        }

        // The last branch steps over every other escape, so the u in \\u2010 is left alone.
        return Preg::replaceCallback(
            '/\x5c(?:t|u[Dd][89ABab][0-9A-Fa-f]{2}\x5cu[Dd][C-Fc-f][0-9A-Fa-f]{2}|u(?![Dd][89A-Fa-f])[0-9A-Fa-f]{4}|.(*SKIP)(*FAIL))/s',
            static function (array $match): string {
                $escape = $match[0] ?? '';
                $decoded = Json::decode('"' . $escape . '"');

                return is_string($decoded) && !Preg::isMatch('/[\x00-\x08\x0A-\x1F"\x5c]/', $decoded) ? $decoded : $escape;
            },
            $text,
        );
    }

    private static function encryptNineDigitRuns(
        string $text,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
    ): string {
        return self::encryptWriteTokens($text, false, $crypto, $logger);
    }

    /**
     * Encrypt nine-digit runs (and, for SQL statements, hex literals whose
     * decoded bytes contain a nine-digit run) in a single pass.
     */
    private static function encryptWriteTokens(
        string $text,
        bool $allowHexLiterals,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
    ): string {
        $pattern = self::writeTokenPatternFor($text, $allowHexLiterals);
        if (Preg::matchAllWithOffsets($pattern, $text, $matches) < 1) {
            return $text;
        }

        $len = strlen($text);
        $startLen = strlen(self::START);
        $endLen = strlen(self::END);
        $out = '';
        $cursor = 0;

        foreach ($matches[0] as $idx => $hit) {
            $digits = $hit[0];
            $offset = $hit[1];
            if (!is_string($digits) || $offset < $cursor) {
                continue;
            }
            if ($allowHexLiterals) {
                $hexQuoted = $matches[1][$idx][0] ?? '';
                $hexUnquoted = $matches[2][$idx][0] ?? '';
                $hex = $hexQuoted !== '' ? $hexQuoted : $hexUnquoted;
                if ($hex !== '') {
                    if ((strlen($hex) % 2) === 1) {
                        $hex = '0' . $hex;
                    }
                    $decoded = hex2bin($hex);
                    if ($decoded === false || !Preg::isMatch(self::nineDigitPatternFor($decoded), $decoded)) {
                        continue;
                    }
                }
            }

            // Matches that touch are overlapping runs: encrypt them as one value.
            for ($next = $idx + 1; ($matches[0][$next][1] ?? -1) === $offset + strlen($digits); $next++) {
                $digits .= $matches[0][$next][0] ?? '';
            }

            // Absorb any immediately surrounding {ssn} / {/ssn} markers so fake
            // markers cannot wrap or survive around encrypted values.
            $spanStart = $offset;
            while ($spanStart > $cursor) {
                $probe = $spanStart;
                while ($probe > $cursor && str_contains(" \t\n\r\f\x0b", $text[$probe - 1])) {
                    $probe--;
                }
                if ($probe >= $cursor + $startLen && substr($text, $probe - $startLen, $startLen) === self::START) {
                    $spanStart = $probe - $startLen;
                    continue;
                }
                break;
            }

            $spanEnd = $offset + strlen($digits);
            while ($spanEnd < $len) {
                $probe = $spanEnd;
                while ($probe < $len && str_contains(" \t\n\r\f\x0b", $text[$probe])) {
                    $probe++;
                }
                if ($probe + $endLen <= $len && substr($text, $probe, $endLen) === self::END) {
                    $spanEnd = $probe + $endLen;
                    continue;
                }
                break;
            }

            $out .= substr($text, $cursor, $spanStart - $cursor);
            $out .= self::encryptToken($digits, $crypto, $logger);
            $cursor = $spanEnd;
        }

        return $out . substr($text, $cursor);
    }

    private static function encryptToken(string $plain, ?CryptoInterface $crypto, ?LoggerInterface $logger): string
    {
        $plain = trim($plain);
        if ($crypto === null || $plain === '') {
            return '[redacted]';
        }
        $payload = self::PREFIX . $plain;
        try {
            $cipher = $crypto->encryptForDatabase($payload);
        } catch (CryptoGenException $exception) {
            $logger?->error('Could not encrypt a social security number for the audit comment', [
                'exception' => $exception,
            ]);

            return '[redacted]';
        }
        if (in_array($cipher, ['', $plain, $payload], true)) {
            $logger?->error('Could not encrypt a social security number for the audit comment');

            return '[redacted]';
        }

        return self::START . $cipher . self::END;
    }

    /**
     * @param array<int|string, mixed> $binds
     * @param callable(mixed): string $render
     */
    private static function withBinds(string $statement, array $binds, callable $render): string
    {
        if ($binds === []) {
            return $statement;
        }
        $parts = [];
        foreach ($binds as $value) {
            $parts[] = $render($value);
        }

        return $statement . ' (' . implode(',', $parts) . ')';
    }

    private static function asText(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return sprintf('%d', $value);
        }
        if (is_float($value)) {
            return sprintf('%s', $value);
        }
        if ($value instanceof \Stringable) {
            return $value->__toString();
        }

        return null;
    }

    private static function quote(mixed $value): string
    {
        if (is_string($value)) {
            $text = $value;
        } elseif (is_int($value) || is_float($value)) {
            $text = sprintf('%s', $value);
        } elseif ($value === null) {
            $text = '';
        } elseif (is_bool($value)) {
            $text = $value ? '1' : '';
        } elseif ($value instanceof \Stringable) {
            $text = $value->__toString();
        } else {
            $text = get_debug_type($value);
        }

        return "'" . $text . "'";
    }
}
