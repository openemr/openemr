<?php

/**
 * Dispatched after an administrator saves a layout in the layout editor
 * (interface/super/edit_layout.php or its properties dialog,
 * interface/super/edit_layout_props.php): saving fields, adding, moving, copying or
 * deleting fields, and adding, moving, renaming or deleting groups or changing the
 * layout's or a group's properties. One event per layout written to per request,
 * after the write. It is sent for every save, so the layout may be unchanged (Save
 * clicked with no edits); a listener that needs to know compares the layout itself.
 *
 *     $dispatcher->addListener(
 *         LayoutSavedEvent::EVENT_NAME,
 *         function (LayoutSavedEvent $event): void {
 *             $changedForm = $event->formId; // e.g. 'DEM' or 'LBFvitals'
 *         }
 *     );
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Configuration;

use Symfony\Contracts\EventDispatcher\Event;

final class LayoutSavedEvent extends Event
{
    public const EVENT_NAME = 'configuration.layout_saved';

    /**
     * @param string $formId layout_options.form_id (layout_group_properties.grp_form_id) of the layout
     * @param ?int   $userId users.id of who saved, null when unknown
     */
    public function __construct(
        public readonly string $formId,
        public readonly ?int $userId,
    ) {
    }
}
