<?php

/**
 * Reads a layout file.
 *
 * A layout file is a JSON object:
 *
 *     {
 *         "label": "Classic",
 *         "pages": [
 *             {
 *                 "id": "dashboard",
 *                 "top": [],
 *                 "main": ["section:primary", "demographics", "billing", "@fixed"],
 *                 "side": ["section:secondary", "photos", "@fixed", "delete_patient"],
 *                 "bottom": []
 *             },
 *             {"id": "notes", "label": "Notes", "menu_after": "dashboard", "main": ["messages"]}
 *         ]
 *     }
 *
 * Every layout has the "dashboard" page. Each region lists, in order, registry card ids,
 * "section:<name>" for the cards modules add to that SectionEvent section, and, on the
 * Dashboard only, "@fixed" once in "main" and once in "side" for the Dashboard cards that
 * can't be placed yet. A card or section is placed once in a whole layout. Other pages
 * need a label; "menu_after" names the patient menu item they follow (default "dashboard").
 * Unknown keys are ignored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

final class PageLayoutParser
{
    private const ID_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * @param string $id the layout's id, its file name without .json
     * @throws InvalidPageLayoutException when the file can't be used
     */
    public function parse(string $id, string $json): PageLayout
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidPageLayoutException("Layout id '$id' must be lowercase letters, digits and underscores");
        }
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidPageLayoutException("Layout '$id' is not valid JSON", 0, $e);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidPageLayoutException("Layout '$id' must be a JSON object");
        }

        $label = self::optionalString($data, 'label', "Layout '$id'") ?? $id;
        $pagesData = $data['pages'] ?? null;
        if (!is_array($pagesData) || !array_is_list($pagesData) || $pagesData === []) {
            throw new InvalidPageLayoutException("Layout '$id' needs a non-empty \"pages\" list");
        }

        $dashboard = null;
        $otherPages = [];
        $placed = [];
        $pageIds = [];
        foreach ($pagesData as $pageData) {
            $page = $this->page($id, $pageData, $pageIds, $placed);
            if ($page->isDashboard()) {
                $dashboard = $page;
            } else {
                $otherPages[] = $page;
            }
        }
        if ($dashboard === null) {
            throw new InvalidPageLayoutException("Layout '$id' has no dashboard page");
        }

        return new PageLayout($id, $label, $dashboard, $otherPages);
    }

    /**
     * @param array<string, true> $pageIds the ids of earlier pages, updated
     * @param array<string, true> $placed the entry keys earlier pages placed, updated
     */
    private function page(string $layoutId, mixed $data, array &$pageIds, array &$placed): LayoutPage
    {
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidPageLayoutException("Layout '$layoutId': each page must be a JSON object");
        }
        $pageId = $data['id'] ?? null;
        if (!is_string($pageId) || preg_match(self::ID_PATTERN, $pageId) !== 1) {
            throw new InvalidPageLayoutException("Layout '$layoutId': each page needs an id of lowercase letters, digits and underscores");
        }
        if (isset($pageIds[$pageId])) {
            throw new InvalidPageLayoutException("Layout '$layoutId' has page '$pageId' twice");
        }
        $pageIds[$pageId] = true;
        $where = "Layout '$layoutId', page '$pageId'";
        $isDashboard = $pageId === LayoutPage::DASHBOARD;

        $label = self::optionalString($data, 'label', $where);
        if ($label === null) {
            if (!$isDashboard) {
                throw new InvalidPageLayoutException("$where needs a label");
            }
            $label = 'Dashboard';
        }
        $menuAfter = null;
        if (!$isDashboard) {
            $menuAfter = self::optionalString($data, 'menu_after', $where) ?? LayoutPage::DASHBOARD;
        }

        $regions = [];
        foreach (LayoutRegion::cases() as $region) {
            $regions[$region->value] = $this->entries($where, $region, $data[$region->value] ?? [], $isDashboard, $placed);
        }
        if ($isDashboard) {
            foreach ([LayoutRegion::Main, LayoutRegion::Side] as $region) {
                if (!in_array(LayoutEntry::FIXED, array_map(static fn(LayoutEntry $e): string => $e->key(), $regions[$region->value]), true)) {
                    throw new InvalidPageLayoutException("$where needs \"" . LayoutEntry::FIXED . "\" in \"{$region->value}\"");
                }
            }
        }

        return new LayoutPage($pageId, $label, $menuAfter, $regions);
    }

    /**
     * @param array<string, true> $placed the entry keys placed so far, updated
     * @return list<LayoutEntry>
     */
    private function entries(string $where, LayoutRegion $region, mixed $data, bool $isDashboard, array &$placed): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new InvalidPageLayoutException("$where: \"{$region->value}\" must be a list");
        }

        $fixedAllowed = $isDashboard && ($region === LayoutRegion::Main || $region === LayoutRegion::Side);
        $entries = [];
        foreach ($data as $text) {
            $entry = is_string($text) ? LayoutEntry::parse($text) : null;
            if ($entry === null) {
                throw new InvalidPageLayoutException("$where: \"{$region->value}\" has an entry that is not a card id, \"section:<name>\" or \"" . LayoutEntry::FIXED . '"');
            }
            if ($entry->kind === LayoutEntryKind::Fixed) {
                if (!$fixedAllowed) {
                    throw new InvalidPageLayoutException("$where: \"" . LayoutEntry::FIXED . "\" belongs only in the dashboard's \"main\" and \"side\"");
                }
                $key = $region->value . ':' . LayoutEntry::FIXED;
            } else {
                $key = $entry->key();
            }
            if (isset($placed[$key])) {
                throw new InvalidPageLayoutException("$where: \"{$entry->key()}\" is placed more than once");
            }
            $placed[$key] = true;
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * A key's non-empty string value, or null when the key is missing.
     *
     * @param array<mixed> $data
     */
    private static function optionalString(array $data, string $key, string $where): ?string
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        $value = $data[$key];
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidPageLayoutException("$where: \"$key\" must be a non-empty string");
        }

        return trim($value);
    }
}
