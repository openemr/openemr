<?php

/**
 * Isolated tests for the configuration-saved events: their names, and that
 * GlobalsSavedEvent, LayoutSavedEvent and ClinicalRuleSavedEvent keep what they are
 * given.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\Configuration;

use OpenEMR\Events\Configuration\ClinicalRuleSavedEvent;
use OpenEMR\Events\Configuration\GlobalsSavedEvent;
use OpenEMR\Events\Configuration\LayoutSavedEvent;
use OpenEMR\Events\Configuration\ListOptionsSavedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurationSavedEventsTest extends TestCase
{
    /**
     * Each event keeps the name modules subscribe to.
     *
     * @param class-string $eventClass
     */
    #[DataProvider('eventNameProvider')]
    public function testEventName(string $eventClass, string $expected): void
    {
        $this->assertSame($expected, constant($eventClass . '::EVENT_NAME'));
    }

    /**
     * @return array<string, array{class-string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function eventNameProvider(): array
    {
        return [
            'list options' => [ListOptionsSavedEvent::class, 'configuration.list_options_saved'],
            'globals' => [GlobalsSavedEvent::class, 'configuration.globals_saved'],
            'layout' => [LayoutSavedEvent::class, 'configuration.layout_saved'],
            'clinical rule' => [ClinicalRuleSavedEvent::class, 'configuration.clinical_rule_saved'],
        ];
    }

    /**
     * GlobalsSavedEvent keeps the changes and the user.
     */
    public function testGlobalsSavedEvent(): void
    {
        $changes = [
            'enable_cdr' => ['old' => '1', 'new' => '0'],
            'new_setting' => ['old' => null, 'new' => 'x'],
        ];

        $event = new GlobalsSavedEvent($changes, 3);

        $this->assertSame($changes, $event->changes);
        $this->assertSame(3, $event->userId);
        $this->assertNull((new GlobalsSavedEvent($changes, null))->userId);
    }

    /**
     * LayoutSavedEvent keeps the form id and the user.
     */
    public function testLayoutSavedEvent(): void
    {
        $event = new LayoutSavedEvent('LBFvitals', 5);

        $this->assertSame('LBFvitals', $event->formId);
        $this->assertSame(5, $event->userId);
        $this->assertNull((new LayoutSavedEvent('DEM', null))->userId);
    }

    /**
     * ClinicalRuleSavedEvent keeps the rule id and the user.
     */
    public function testClinicalRuleSavedEvent(): void
    {
        $event = new ClinicalRuleSavedEvent('rule_htn_bp_measure', 9);

        $this->assertSame('rule_htn_bp_measure', $event->ruleId);
        $this->assertSame(9, $event->userId);
        $this->assertNull((new ClinicalRuleSavedEvent('rule_x', null))->userId);
    }
}
