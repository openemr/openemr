<?php

/**
 * One entry in a region of a layout page: a registry card, the cards modules add to a
 * SectionEvent section, or the Dashboard's fixed cards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

final readonly class LayoutEntry
{
    /** How a layout file names the Dashboard's fixed cards. */
    public const FIXED = '@fixed';

    /** How a layout file names a SectionEvent section: "section:<name>". */
    public const SECTION_PREFIX = 'section:';

    private function __construct(
        public LayoutEntryKind $kind,
        public string $name,
    ) {
    }

    /**
     * A registry card, by its id.
     */
    public static function card(string $cardId): self
    {
        return new self(LayoutEntryKind::Card, $cardId);
    }

    /**
     * The cards modules add through SectionEvent to this section.
     */
    public static function section(string $section): self
    {
        return new self(LayoutEntryKind::Section, $section);
    }

    /**
     * The Dashboard cards that are not in the registry yet (Labs, Vitals, Clinical
     * Reminders, Appointments, ...), in their usual order. Only on the Dashboard, once in
     * its wide column and once in its narrow one.
     */
    public static function fixed(): self
    {
        return new self(LayoutEntryKind::Fixed, self::FIXED);
    }

    /**
     * The entry a layout file's string names: "@fixed", "section:<name>", or a card id.
     * Null when the string names nothing.
     */
    public static function parse(string $text): ?self
    {
        $text = trim($text);
        if ($text === self::FIXED) {
            return self::fixed();
        }
        if (str_starts_with($text, self::SECTION_PREFIX)) {
            $section = trim(substr($text, strlen(self::SECTION_PREFIX)));

            return $section === '' ? null : self::section($section);
        }
        if (preg_match('/^[a-z][a-z0-9_]*$/', $text) !== 1) {
            return null;
        }

        return self::card($text);
    }

    /**
     * The string a layout file uses for this entry; two entries with the same key are the
     * same entry.
     */
    public function key(): string
    {
        return match ($this->kind) {
            LayoutEntryKind::Card => $this->name,
            LayoutEntryKind::Section => self::SECTION_PREFIX . $this->name,
            LayoutEntryKind::Fixed => self::FIXED,
        };
    }
}
