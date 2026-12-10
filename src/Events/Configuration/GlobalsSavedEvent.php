<?php

/**
 * Dispatched after an administrator saves the global settings (Administration >
 * Config, interface/super/edit_globals.php), once the save has committed. It carries
 * only the settings whose value changed, and is not dispatched when nothing changed
 * or for the per-user settings page.
 *
 *     $dispatcher->addListener(
 *         GlobalsSavedEvent::EVENT_NAME,
 *         function (GlobalsSavedEvent $event): void {
 *             if (isset($event->changes['enable_cdr'])) {
 *                 $wasOn = $event->changes['enable_cdr']['old'] === '1';
 *             }
 *         }
 *     );
 *
 * A setting with several values (a multiple-choice setting) is given as its values
 * joined with commas in stored order. Changes are found by comparing the stored
 * rows, so one value 'x,y' becoming two values 'x' and 'y' is reported even though
 * old and new read the same. An encrypted setting that changed is listed
 * with null old and new values, so its secret never reaches a listener. A null old
 * value can also mean the setting had no stored row before the save.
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

final class GlobalsSavedEvent extends Event
{
    public const EVENT_NAME = 'configuration.globals_saved';

    /**
     * @param array<string, array{old: ?string, new: ?string}> $changes the changed settings by
     *                                                               globals.gl_name
     * @param ?int                                             $userId  users.id of who saved, null
     *                                                               when unknown
     */
    public function __construct(
        public readonly array $changes,
        public readonly ?int $userId,
    ) {
    }
}
