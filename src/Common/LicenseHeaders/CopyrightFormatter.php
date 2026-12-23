<?php

/**
 * Finds and rewrites header copyright lines into the standard form
 *
 * The standard form is `@copyright Copyright (c) <years> <holder>`. A
 * `@copyright` tag whose value starts with `Copyright`, a copyright symbol, or a
 * year, and an untagged line that starts with `Copyright` and a year, are
 * rewritten to it. The holder, years, and anything after them stay as written.
 * A tag holding anything else, such as a public-domain statement, is left alone.
 *
 * Only headers whose every `@license` value is exactly the project's standard
 * license are rewritten. A header with another `@license`, or with none, may
 * carry someone else's notices, and the license check judges it on its own.
 * Within a header, an untagged notice quoted inside prose, such as a
 * third-party notice kept with the code it covers, is left alone too: an
 * untagged line counts as a header credit only when it starts its comment or
 * follows a blank line, a tag, or another copyright line. A run of line
 * comments on consecutive lines counts as one comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\LicenseHeaders;

use Composer\Pcre\Preg;

final readonly class CopyrightFormatter
{
    private const STANDARD_PREFIX = '@copyright Copyright (c)';
    private const TAG = '/^@copyright:*(?:\s+(.*))?$/is';
    private const UNTAGGED = '/^copyright\s*(?:\(c\)\s*|©\s*|&copy;\s*)?\d{4}\b/i';
    private const NOTICE = '/^(?:copyright(?:\b|(?=\d))|\(c\)|©|&copy;|\d{4}\b)/i';
    private const NOTICE_PREFIX = '/^(?:copyright\s*)?(?:\(c\)|©|&copy;)?\s*/i';
    private const BARE_TAG = '/^@\S+$/';

    public function __construct(
        private HeaderExtractor $extractor,
        private string $standardLicense,
    ) {
    }

    /**
     * @return list<CopyrightLine>
     */
    public function find(FileType $type, string $source): array
    {
        // A line after `@license` joins its value, so a header whose license is
        // followed by any other line, even a copyright notice, is left alone and
        // only the license check flags it.
        $licenses = array_filter(
            $this->extractor->extract($type, $source),
            static fn(HeaderTag $tag): bool => $tag->name === 'license',
        );
        if ($licenses === [] || array_any($licenses, fn(HeaderTag $tag): bool => $tag->value !== $this->standardLicense)) {
            return [];
        }

        $lines = [];
        $previous = '';
        $nextLine = null;
        $previousIsLineComment = false;
        foreach ($this->extractor->comments($type, $source) as [$comment, $firstLine, $offset]) {
            // A run of line comments reads as one comment, so prose carries into the next one.
            $isLineComment = str_starts_with($comment, '//') || str_starts_with($comment, '#');
            if (!$isLineComment || !$previousIsLineComment || $firstLine !== $nextLine) {
                $previous = '';
            }
            $previousIsLineComment = $isLineComment;
            $comment = rtrim($comment, "\r\n");
            $nextLine = $firstLine + substr_count($comment, "\n") + 1;
            // HeaderExtractor joins the lines after a tag into its value until a
            // blank line or the next tag, within one comment. Lines that fill in
            // a tag with nothing after it stay that tag's value, so none of them
            // becomes a credit of its own.
            $inBareTag = false;
            foreach (explode("\n", $comment) as $index => $rawLine) {
                $text = $this->extractor->stripDecoration($rawLine);
                if ($text === '' || str_starts_with($text, '@')) {
                    $inBareTag = Preg::isMatch(self::BARE_TAG, $text);
                }
                $standard = $this->standardForm($text, !$inBareTag && $this->startsCredit($previous));
                if ($text !== '' && $standard !== null && $standard !== $text) {
                    $column = strlen(explode($text, $rawLine, 2)[0]);
                    $lines[] = new CopyrightLine($firstLine + $index, $text, $standard, $offset + $column);
                }
                $offset += strlen($rawLine) + 1;
                $previous = $text;
            }
        }
        return $lines;
    }

    /**
     * @param list<CopyrightLine> $lines from find() on the same source
     */
    public function fix(string $source, array $lines): string
    {
        // Replace from the end of the file so the offsets still ahead stay valid.
        usort($lines, static fn(CopyrightLine $a, CopyrightLine $b): int => $b->offset <=> $a->offset);
        foreach ($lines as $line) {
            $length = strlen($line->current);
            if (substr($source, $line->offset, $length) === $line->current) {
                $source = substr_replace($source, $line->standard, $line->offset, $length);
            }
        }
        return $source;
    }

    /**
     * @return ?string the line in the standard form, or null when it is not a copyright line
     */
    private function standardForm(string $text, bool $creditPosition): ?string
    {
        if (Preg::isMatch(self::TAG, $text, $matches)) {
            // A value such as "Public Domain for ..." is a statement, not a notice to reformat.
            $value = $matches[1] ?? '';
            return Preg::isMatch(self::NOTICE, $value) ? $this->withPrefix($value) : null;
        }
        return $creditPosition && Preg::isMatch(self::UNTAGGED, $text) ? $this->withPrefix($text) : null;
    }

    /**
     * Whether a line after `$previous` sits where a header credit can start.
     */
    private function startsCredit(string $previous): bool
    {
        return $previous === '' || str_starts_with($previous, '@') || Preg::isMatch(self::UNTAGGED, $previous);
    }

    private function withPrefix(string $notice): string
    {
        return rtrim(self::STANDARD_PREFIX . ' ' . Preg::replace(self::NOTICE_PREFIX, '', $notice, 1));
    }
}
