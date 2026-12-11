<?php

/**
 * MedEx Onboarding Module bootstrap class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\MedExOnboarding;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Bootstrap
{
    public function __construct(private readonly EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(MenuEvent::MENU_UPDATE, $this->addMenuItem(...));
    }

    public function addMenuItem(MenuEvent $event): MenuEvent
    {
        $menu = $event->getMenu();
        $item = new \stdClass();
        $item->requirement = 0;
        $item->target = 'mod';
        $item->menu_id = 'medex_onboarding';
        $item->label = xlt('MedEx Onboarding');
        $item->url = OEGlobalsBag::getInstance()->getWebRoot() . '/interface/modules/custom_modules/oe-module-medex/public/index.php';
        $item->children = [];
        $item->acl_req = ['admin', 'super'];
        $item->global_req = [];

        foreach ($menu as $section) {
            if ($section instanceof \stdClass && ($section->menu_id ?? '') === 'modimg') {
                $children = $section->children ?? [];
                if (!is_array($children)) {
                    $children = [];
                }
                $children[] = $item;
                $section->children = $children;
                break;
            }
        }

        $event->setMenu($menu);
        return $event;
    }
}
