<?php

/**
 * Checks the script and the options that the tree menus render.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\TreeMenu;

use OpenEMR\Common\TreeMenu\TreeMenu;
use OpenEMR\Common\TreeMenu\TreeMenuDhtml;
use OpenEMR\Common\TreeMenu\TreeMenuListbox;
use OpenEMR\Common\TreeMenu\TreeNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TreeMenuTest extends TestCase
{
    public function testDhtmlDrawsNestedNodesAndEvents(): void
    {
        $root = new TreeNode(['text' => 'Lab "A"', 'link' => '/x?a=1&b=2', 'icon' => 'folder.gif', 'expandedIcon' => 'open.gif']);
        $root->addItem(new TreeNode(
            ['text' => 'child', 'expanded' => true, 'cssClass' => 'c', 'linkTarget' => '_blank'],
            ['onclick' => "alert('hi');"]
        ));

        $html = (new TreeMenuDhtml($this->menu($root), ['images' => 'img', 'defaultClass' => 'plain']))->toHTML();

        // The number in the name depends on how many menus this process has drawn.
        self::assertMatchesRegularExpression('/^\n<script>\n\t(objTreeMenu_\d+) = new TreeMenu\("img", "\1", "_self", "plain", true, false\);\n/', $html);
        self::assertStringContainsString(
            '.addItem(new TreeNode(jsAttr("Lab \"A\""), jsAttr("folder.gif"), jsAttr("\/x?a=1&b=2"), false, true, \'\', \'\', jsAttr("open.gif")));',
            $html
        );
        self::assertStringContainsString(
            <<<'JS'
             newNode_1 = newNode.addItem(new TreeNode(jsAttr("child"), jsAttr(null), jsAttr(null), true, true, 'c', '_blank', jsAttr(null)));
            JS,
            $html
        );
        self::assertStringContainsString(<<<'JS'
             newNode_1.setEvent('onclick', 'alert(\'hi\');');
            JS, $html);
        self::assertMatchesRegularExpression('/\n\t(objTreeMenu_\d+)\.drawMenu\(\);\n\t\1\.writeOutput\(\);\n\t\1\.resetBranches\(\);\n<\/script>$/', $html);
    }

    public function testEachDhtmlMenuGetsItsOwnName(): void
    {
        $menu = new TreeMenuDhtml($this->menu());

        self::assertNotSame($menu->toHTML(), $menu->toHTML());
    }

    public function testStaticDhtmlExpandsEveryNodeAndKeepsNoBranchState(): void
    {
        $html = (new TreeMenuDhtml($this->menu(new TreeNode(['text' => 'a'])), isDynamic: false))->toHTML();

        self::assertStringContainsString("jsAttr(null), true, false, ''", $html);
        self::assertStringNotContainsString('resetBranches', $html);
    }

    public function testListboxIndentsByDepthAndEscapes(): void
    {
        $root = new TreeNode(['id' => 1, 'text' => 'Categories']);
        $child = &$root->addItem(new TreeNode(['id' => '2', 'text' => 'A & B']));
        $child->addItem(new TreeNode(['text' => 'leaf']));

        self::assertSame(
            '<option value="">Move &lt;to&gt;</option>'
            . '<option value="1">Categories</option>'
            . '<option value="2">&nbsp;&nbsp;A &amp; B</option>'
            . '<option value="">&nbsp;&nbsp;&nbsp;&nbsp;leaf</option>',
            (new TreeMenuListbox($this->menu($root), ['promoText' => 'Move <to>']))->toHTML()
        );
    }

    public function testMaxDepthAttachesDeeperNodesToTheSameParent(): void
    {
        $root = new TreeNode(['text' => 'root']);
        $child = $root->addItem(new TreeNode(['text' => 'child']));
        $grandchild = $child->addItem(new TreeNode(['text' => 'grandchild']));
        $grandchild->addItem(new TreeNode(['text' => 'leaf']));

        $html = (new TreeMenuDhtml($this->menu($root), ['maxDepth' => 1]))->toHTML();

        self::assertStringContainsString(' newNode_1 = newNode.addItem(', $html);
        self::assertStringContainsString(' newNode_1_1 = newNode.addItem(', $html);
        self::assertStringContainsString(' newNode_1_1_1 = newNode.addItem(', $html);
    }

    public function testListboxIndentCanChange(): void
    {
        $root = new TreeNode(['id' => 1, 'text' => 'a']);
        $root->addItem(new TreeNode(['id' => 2, 'text' => 'b']));

        self::assertSame(
            '<option value="1">a</option><option value="2">---b</option>',
            (new TreeMenuListbox($this->menu($root), ['indentChar' => '-', 'indentNum' => 3]))->toHTML()
        );
    }

    /** @deprecated since 8.7.0; delete this test with TreeMenuPresentation::printMenu(). */
    public function testPrintMenuPrintsWithItsOptionsBeforeItReportsTheDeprecation(): void
    {
        $listbox = new TreeMenuListbox($this->menu(new TreeNode(['id' => 1, 'text' => 'a'])));

        // The test bootstrap makes deprecations throw.
        $this->expectException(\ErrorException::class);
        $this->expectExceptionMessage('printMenu() is deprecated');
        $this->expectOutputString('<option value="">Pick</option><option value="1">a</option>');
        $listbox->printMenu(['promoText' => 'Pick']);
    }

    public function testListboxWithoutPromoTextOrNodesIsEmpty(): void
    {
        self::assertSame('', (new TreeMenuListbox($this->menu()))->toHTML());
    }

    public function testEnsureVisibleExpandsEveryAncestor(): void
    {
        $root = new TreeNode();
        $middle = $root->addItem(new TreeNode());
        $sibling = $root->addItem(new TreeNode());
        $middle->addItem(new TreeNode(['ensureVisible' => true]));

        self::assertTrue($root->expanded);
        self::assertTrue($middle->expanded);
        self::assertFalse($sibling->expanded);
    }

    public function testUnknownOptionsAreIgnoredAndNonStringsAreConverted(): void
    {
        $node = new TreeNode(['text' => 5, 'link' => ['not', 'text'], 'noSuchOption' => 'x']);

        self::assertSame('5', $node->text);
        self::assertNull($node->link);
    }

    /**
     * The provider leaves out the HTML_ prefix because static analysis would load
     * a complete old name and trigger its deprecation.
     */
    #[DataProvider('oldNameProvider')]
    public function testOldNamesStillResolve(string $suffix, string $new): void
    {
        self::assertTrue(class_exists($new));
        self::assertTrue(is_a($new, 'HTML_' . $suffix, true));
    }

    /**
     * @return array<string, array{string, class-string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function oldNameProvider(): array
    {
        return [
            'menu' => ['TreeMenu', TreeMenu::class],
            'node' => ['TreeNode', TreeNode::class],
            'dhtml' => ['TreeMenu_DHTML', TreeMenuDhtml::class],
            'listbox' => ['TreeMenu_Listbox', TreeMenuListbox::class],
            'base class' => ['TreeMenu_Presentation', TreeMenuListbox::class],
        ];
    }

    private function menu(TreeNode ...$nodes): TreeMenu
    {
        $menu = new TreeMenu();
        foreach ($nodes as $node) {
            $menu->addItem($node);
        }

        return $menu;
    }
}
