<?php

/**
 * Draws a TreeMenu as the options of a select box, indented by depth.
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

class TreeMenuListbox extends TreeMenuPresentation
{
    /** The text of an empty first option. */
    public ?string $promoText;
    /** HTML, not escaped. */
    public string $indentChar;
    /** How many of `$indentChar` to draw per level. */
    public int $indentNum;

    /**
     * @param array{promoText?: ?string, indentChar?: string, indentNum?: int} $options values for the properties above, by name
     */
    public function __construct(TreeMenu $menu, array $options = [])
    {
        parent::__construct($menu);
        $this->promoText = $options['promoText'] ?? null;
        $this->indentChar = $options['indentChar'] ?? '&nbsp;';
        $this->indentNum = $options['indentNum'] ?? 2;
    }

    public function toHTML(): string
    {
        $html = $this->promoText === null || $this->promoText === ''
            ? ''
            : sprintf('<option value="">%s</option>', text($this->promoText));

        foreach ($this->menu->items as $node) {
            $html .= $this->nodeToHTML($node, '');
        }

        return $html;
    }

    private function nodeToHTML(TreeNode $node, string $indent): string
    {
        $html = sprintf('<option value="%s">%s%s</option>', attr((string) $node->id), $indent, text($node->text));

        foreach ($node->items as $child) {
            $html .= $this->nodeToHTML($child, $indent . str_repeat($this->indentChar, $this->indentNum));
        }

        return $html;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TreeMenuListbox::class, 'HTML_TreeMenu_Listbox');
