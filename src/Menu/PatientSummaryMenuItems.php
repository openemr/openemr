<?php

/**
 * Adds the Demographics and Notes items to a patient menu that lacks them.
 *
 * Those pages hold cards that used to be on the Dashboard (Demographics, Billing,
 * Insurance, Portal, Delete Patient, Messages and more). A site's custom patient menu
 * written before they existed would otherwise leave those cards unreachable.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Menu;

final class PatientSummaryMenuItems
{
    /**
     * The items, in menu order, as standard.json defines them.
     */
    private const ITEMS = [
        'demographics' => ['Demographics', 'interface/patient_file/summary/demographics.php?page=demographics'],
        'notes' => ['Notes', 'interface/patient_file/summary/demographics.php?page=notes'],
    ];

    /**
     * The menu with any missing item added after the Dashboard item (or at the start when
     * there is no Dashboard item). An item counts as present by its menu_id, at any depth.
     *
     * @param array<mixed> $menu the decoded patient menu JSON
     * @return array<mixed>
     */
    public static function ensure(array $menu): array
    {
        $missing = [];
        foreach (self::ITEMS as $menuId => [$label, $url]) {
            if (!self::contains($menu, $menuId)) {
                $missing[] = self::item($menuId, $label, $url);
            }
        }
        if ($missing === []) {
            return $menu;
        }

        $menu = array_values($menu);
        $position = 0;
        foreach ($menu as $index => $item) {
            if ($item instanceof \stdClass && ($item->menu_id ?? null) === 'dashboard') {
                $position = $index + 1;
                break;
            }
        }
        array_splice($menu, $position, 0, $missing);

        return $menu;
    }

    /**
     * @param array<mixed> $items
     */
    private static function contains(array $items, string $menuId): bool
    {
        foreach ($items as $item) {
            if (!$item instanceof \stdClass) {
                continue;
            }
            if (($item->menu_id ?? null) === $menuId) {
                return true;
            }
            $children = $item->children ?? null;
            if (is_array($children) && self::contains($children, $menuId)) {
                return true;
            }
        }

        return false;
    }

    private static function item(string $menuId, string $label, string $url): \stdClass
    {
        $item = new \stdClass();
        $item->label = $label;
        $item->menu_id = $menuId;
        $item->target = 'main';
        $item->on_click = 'top.restoreSession()';
        $item->url = $url;
        $item->pid = 'false';
        $item->children = [];
        $item->requirement = 0;
        $item->acl_req = ['patients', 'demo'];

        return $item;
    }
}
