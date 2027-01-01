<?php

/**
 * One node of a TreeMenu.
 *
 * Ported from PEAR HTML_TreeMenu. Its license notice is in the LICENSE file in
 * this directory.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Richard Heyes <richard@phpguru.org>
 * @author    Harald Radi <harald.radi@nme.at>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2002-2003 Richard Heyes, Harald Radi
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://opensource.org/licenses/BSD-3-Clause BSD-3-Clause
 */

declare(strict_types=1);

namespace OpenEMR\Common\TreeMenu;

class TreeNode
{
    public string $text = '';
    public ?string $link = '';
    public ?string $icon = '';
    /** Shown in place of `$icon` while the node is expanded. */
    public ?string $expandedIcon = '';
    public ?string $cssClass = '';
    public ?string $linkTarget = null;
    public bool $expanded = false;
    /** False draws the node without a control to collapse it. */
    public bool $isDynamic = true;
    /** Expands every ancestor so that this node shows. */
    public bool $ensureVisible = false;
    public int|string|null $id = null;
    public ?TreeNode $parent = null;
    /** @var list<TreeNode> */
    public array $items = [];

    /**
     * @param array<string, mixed> $options values for the properties above, by name; other keys are ignored
     * @param array<string, string> $events JavaScript handlers by event name, such as `onClick`
     */
    public function __construct(array $options = [], public array $events = [])
    {
        foreach ($options as $option => $value) {
            $this->setOption($option, $value);
        }
    }

    public function setOption(string $option, mixed $value): void
    {
        match ($option) {
            'text' => $this->text = self::nullableString($value) ?? '',
            'link' => $this->link = self::nullableString($value),
            'icon' => $this->icon = self::nullableString($value),
            'expandedIcon' => $this->expandedIcon = self::nullableString($value),
            'cssClass' => $this->cssClass = self::nullableString($value),
            'linkTarget' => $this->linkTarget = self::nullableString($value),
            'expanded' => $this->expanded = (bool) $value,
            'isDynamic' => $this->isDynamic = (bool) $value,
            'ensureVisible' => $this->ensureVisible = (bool) $value,
            'id' => $this->id = is_int($value) ? $value : self::nullableString($value),
            default => null,
        };
    }

    /**
     * Returns the node by reference so that callers can bind to it.
     */
    public function &addItem(TreeNode $node): TreeNode
    {
        $node->parent = $this;
        $this->items[] = $node;

        if ($node->ensureVisible) {
            $this->showWithAncestors();
        }

        return $this->items[count($this->items) - 1];
    }

    private function showWithAncestors(): void
    {
        $this->ensureVisible = true;
        $this->expanded = true;
        $this->parent?->showWithAncestors();
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : null;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TreeNode::class, 'HTML_TreeNode');
