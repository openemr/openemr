<?php

/**
 * A tree of nodes, drawn by TreeMenuDhtml or TreeMenuListbox.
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

class TreeMenu
{
    /** @var list<TreeNode> the top-level nodes */
    public array $items = [];

    /**
     * Returns the node by reference so that callers can bind to it.
     */
    public function &addItem(TreeNode $node): TreeNode
    {
        $this->items[] = $node;
        return $this->items[count($this->items) - 1];
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TreeMenu::class, 'HTML_TreeMenu');
