<?php

/**
 * Hide a social security number in an audit comment.
 *
 * A write stores the number encrypted, between markers, so a later reader
 * can tell which value changed. A search stores [redacted]. The statement
 * is still recorded. A statement that does not name ss, ssn, or
 * subscriber_ss is left alone.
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
use Psr\Log\LoggerInterface;

final class AuditBindRedactor
{
    private const START = '{ssn}';
    private const END = '{/ssn}';

    /** A single-quoted SQL literal, including a backslash-escaped quote. */
    private const QUOTED_BODY = "/'((?:\\\\.|[^'\\\\])*)'/";
    private const QUOTED_TOKEN = "/('(?:\\\\.|[^'\\\\])*')/";

    /**
     * @param array<int|string, mixed> $binds
     */
    public static function comment(
        string $statement,
        array $binds,
        ?CryptoInterface $crypto = null,
        ?LoggerInterface $logger = null,
    ): string {
        if (!self::namesSensitiveColumn($statement)) {
            return self::withBinds($statement, $binds, self::quote(...));
        }

        $write = self::isWrite($statement);
        $statement = self::hideLiterals($statement, $write, $crypto, $logger);
        $statement = self::hideUnquoted($statement, $write, $crypto, $logger);

        return self::withBinds(
            $statement,
            $binds,
            static function (mixed $value) use ($write, $crypto, $logger): string {
                $text = self::asText($value);
                if ($text === null || !self::isSsnShape($text)) {
                    return $write ? self::quote($value) : "'[redacted]'";
                }
                if (!$write) {
                    return "'[redacted]'";
                }

                return self::encrypt($text, $crypto, $logger);
            }
        );
    }

    /**
     * Show marked numbers to a viewer who may read them. Anyone else sees
     * [redacted]. The log page already requires admin/users; that is the
     * check passed in here.
     */
    public static function reveal(string $comment, CryptoInterface $crypto, bool $allowed): string
    {
        return Preg::replaceCallbackStrictGroups(
            '/\{ssn\}(.*?)\{\/ssn\}/',
            /**
             * @param array<int|string, string> $match
             */
            static function (array $match) use ($crypto, $allowed): string {
                if (!$allowed) {
                    return '[redacted]';
                }
                try {
                    return $crypto->decryptFromDatabase($match[1]);
                } catch (CryptoGenException) {
                    return '[redacted]';
                }
            },
            $comment
        );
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

    private static function namesSensitiveColumn(string $statement): bool
    {
        return Preg::isMatch('/\b(?:ss|ssn|subscriber_ss)\b/i', $statement);
    }

    private static function isWrite(string $statement): bool
    {
        $stripped = Preg::replace(
            '/^\s*(?:\/\*.*?\*\/\s*|--[^\n]*\n\s*|#[^\n]*\n\s*)+/s',
            '',
            $statement
        );
        $verb = strtolower(strtok(ltrim($stripped), " \t\n\r") ?: '');
        if ($verb === 'with') {
            return Preg::isMatch('/\b(?:insert|replace|update|delete)\b/i', $stripped);
        }

        return in_array($verb, ['insert', 'replace', 'update', 'delete'], true);
    }

    private static function hideLiterals(
        string $statement,
        bool $write,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
    ): string {
        return Preg::replaceCallbackStrictGroups(
            self::QUOTED_BODY,
            /**
             * @param array<int|string, string> $match
             */
            static function (array $match) use ($write, $crypto, $logger): string {
                if (!self::isSsnShape($match[1])) {
                    return $match[0];
                }
                if (!$write) {
                    return "'[redacted]'";
                }

                return self::encrypt($match[1], $crypto, $logger);
            },
            $statement
        );
    }

    private static function hideUnquoted(
        string $statement,
        bool $write,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
    ): string {
        $parts = Preg::split(self::QUOTED_TOKEN, $statement, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $part) {
            if (str_starts_with($part, "'")) {
                $out .= $part;
                continue;
            }
            $out .= Preg::replaceCallbackStrictGroups(
                '/\b(\d{3}[ .-]?\d{2}[ .-]?\d{4})\b/',
                /**
                 * @param array<int|string, string> $match
                 */
                static function (array $match) use ($write, $crypto, $logger): string {
                    if (!self::isSsnShape($match[1])) {
                        return $match[0];
                    }
                    if (!$write) {
                        return "'[redacted]'";
                    }

                    return self::encrypt($match[1], $crypto, $logger);
                },
                $part
            );
        }

        return $out;
    }

    private static function encrypt(string $plain, ?CryptoInterface $crypto, ?LoggerInterface $logger): string
    {
        $plain = self::ssnText($plain);
        if ($crypto === null) {
            return "'[redacted]'";
        }
        try {
            $cipher = $crypto->encryptForDatabase($plain);
        } catch (CryptoGenException $cryptoGenException) {
            $logger?->error('Could not encrypt a social security number for the audit comment', [
                'exception' => $cryptoGenException,
            ]);

            return "'[redacted]'";
        }
        if ($cipher === '' || $cipher === $plain) {
            $logger?->error('Could not encrypt a social security number for the audit comment');

            return "'[redacted]'";
        }

        return "'" . self::START . $cipher . self::END . "'";
    }

    private static function isSsnShape(string $value): bool
    {
        return Preg::isMatch('/\A\d{3}[ .-]?\d{2}[ .-]?\d{4}\z/', self::ssnText($value));
    }

    /** The digits inside one pair of markers, or the text itself. */
    private static function ssnText(string $value): string
    {
        $trimmed = trim($value);
        if (str_starts_with($trimmed, self::START) && str_ends_with($trimmed, self::END)) {
            return trim(substr($trimmed, strlen(self::START), -strlen(self::END)));
        }

        return $trimmed;
    }

    private static function asText(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return sprintf('%d', $value);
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
