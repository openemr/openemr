<?php

/**
 * The base class of the tree menu presentations, kept for the deprecated printMenu().
 *
 * Ported from PEAR HTML_TreeMenu. Its license notice is in
 * src/Common/TreeMenu/LICENSE, beside the rest of the port.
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

namespace OpenEMR\Common\TreeMenu;

use OpenEMR\BC\Deprecation;

/**
 * Exists only for printMenu() and for code that names the old base class. It goes when printMenu() does.
 */
abstract class TreeMenuPresentation
{
    public function __construct(public TreeMenu $menu)
    {
    }

    /**
     * @return string
     */
    abstract public function toHTML();

    /**
     * @deprecated 8.7.0 Echo toHTML() instead. Scheduled for removal no earlier than 8.8.0.
     *
     * @param array<string, mixed> $options values for the presentation's properties, by name
     */
    public function printMenu(array $options = []): void
    {
        foreach ($options as $option => $value) {
            $this->$option = $value;
        }

        echo $this->toHTML();

        // Emit last: in error mode it throws, and the menu must already be drawn.
        Deprecation::emit('HTML_TreeMenu_Presentation::printMenu() is deprecated; echo toHTML() instead.');
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(TreeMenuPresentation::class, 'HTML_TreeMenu_Presentation');
