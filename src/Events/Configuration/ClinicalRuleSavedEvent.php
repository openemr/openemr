<?php

/**
 * Dispatched after an administrator saves a clinical decision rule: in the rules
 * editor (Administration > Rules: summary, reminder intervals, filter and target
 * criteria, actions) or in the alerts manager, where a rule's active, passive and
 * patient reminder flags and access control are set. One event per rule saved per
 * request, after the write. The rules editor sends it for every save, so the rule
 * may be unchanged (a summary submitted as it was, or a delete that matched no
 * row); a listener that needs to know compares the rule itself. The alerts manager
 * sends it only for rules whose settings it changed.
 *
 *     $dispatcher->addListener(
 *         ClinicalRuleSavedEvent::EVENT_NAME,
 *         function (ClinicalRuleSavedEvent $event): void {
 *             $changedRule = $event->ruleId; // clinical_rules.id, e.g. 'rule_htn_bp_measure'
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

final class ClinicalRuleSavedEvent extends Event
{
    public const EVENT_NAME = 'configuration.clinical_rule_saved';

    /**
     * @param string $ruleId clinical_rules.id of the rule
     * @param ?int   $userId users.id of who saved, null when unknown
     */
    public function __construct(
        public readonly string $ruleId,
        public readonly ?int $userId,
    ) {
    }
}
