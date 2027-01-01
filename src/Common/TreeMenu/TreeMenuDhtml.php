<?php

/**
 * Draws a TreeMenu as a collapsible tree, through DocumentTreeMenu.js or CategoryTreeMenu.js.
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

class TreeMenuDhtml extends TreeMenuPresentation
{
    /** Numbers each menu drawn on the page: objTreeMenu_1, objTreeMenu_2. Templates use these names. */
    private static int $count = 0;

    /** The folder the icons load from. */
    public string $images;
    public string $linkTarget;
    public string $defaultClass;
    /** Keeps branches open across page loads. */
    public bool $usePersistence;
    public bool $noTopLevelImages;
    /** Nodes below this depth line up with their parent instead of indenting. 0 means no limit. */
    public int $maxDepth;

    /**
     * @param array{
     *     images?: string,
     *     linkTarget?: string,
     *     defaultClass?: string,
     *     usePersistence?: bool,
     *     noTopLevelImages?: bool,
     *     maxDepth?: int,
     * } $options values for the properties above, by name
     */
    public function __construct(TreeMenu $menu, array $options = [], public bool $isDynamic = true)
    {
        parent::__construct($menu);
        $this->images = $options['images'] ?? 'public/images';
        $this->linkTarget = $options['linkTarget'] ?? '_self';
        $this->defaultClass = $options['defaultClass'] ?? '';
        $this->usePersistence = $options['usePersistence'] ?? true;
        $this->noTopLevelImages = $options['noTopLevelImages'] ?? false;
        $this->maxDepth = $options['maxDepth'] ?? 0;
    }

    public function toHTML(): string
    {
        $menuObj = 'objTreeMenu_' . ++self::$count;

        $html = sprintf(
            <<<'HTML'

            <script>
            	%s = new TreeMenu("%s", "%s", "%s", "%s", %s, %s);

            HTML,
            $menuObj,
            $this->images,
            $menuObj,
            $this->linkTarget,
            $this->defaultClass,
            $this->usePersistence ? 'true' : 'false',
            $this->noTopLevelImages ? 'true' : 'false'
        );

        foreach ($this->menu->items as $node) {
            $html .= $this->nodeToHTML($node, $menuObj, 'newNode');
        }

        $calls = ['drawMenu', 'writeOutput'];
        if ($this->usePersistence && $this->isDynamic) {
            $calls[] = 'resetBranches';
        }
        foreach ($calls as $call) {
            $html .= sprintf("\n\t%s.%s();", $menuObj, $call);
        }

        return $html . "\n</script>";
    }

    /**
     * @param string $parent the JavaScript variable that holds the parent node or menu
     * @param string $variable the JavaScript variable to hold this node
     */
    private function nodeToHTML(TreeNode $node, string $parent, string $variable, int $depth = 0): string
    {
        $expanded = !$this->isDynamic || $node->expanded;
        $isDynamic = $this->isDynamic && $node->isDynamic;

        $html = sprintf(
            "\t %s = %s.addItem(new TreeNode(jsAttr(%s), jsAttr(%s), jsAttr(%s), %s, %s, '%s', '%s', jsAttr(%s)));\n",
            $variable,
            $parent,
            js_escape($node->text),
            self::jsStringOrNull($node->icon),
            self::jsStringOrNull($node->link),
            $expanded ? 'true' : 'false',
            $isDynamic ? 'true' : 'false',
            $node->cssClass,
            $node->linkTarget,
            self::jsStringOrNull($node->expandedIcon)
        );

        foreach ($node->events as $event => $handler) {
            $html .= sprintf(
                "\t %s.setEvent('%s', '%s');\n",
                $variable,
                $event,
                str_replace(["\r", "\n", "'"], ['\r', '\n', "\'"], $handler)
            );
        }

        $childParent = $this->maxDepth > 0 && $depth >= $this->maxDepth ? $parent : $variable;
        foreach ($node->items as $i => $child) {
            $html .= $this->nodeToHTML($child, $childParent, $variable . '_' . ($i + 1), $depth + 1);
        }

        return $html;
    }

    private static function jsStringOrNull(?string $value): string
    {
        return $value === null || $value === '' ? 'null' : js_escape($value);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TreeMenuDhtml::class, 'HTML_TreeMenu_DHTML');
