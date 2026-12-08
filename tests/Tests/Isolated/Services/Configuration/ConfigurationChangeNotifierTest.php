<?php

/**
 * Isolated tests for ConfigurationChangeNotifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Configuration;

use OpenEMR\Events\Configuration\ClinicalRuleSavedEvent;
use OpenEMR\Events\Configuration\GlobalsSavedEvent;
use OpenEMR\Events\Configuration\LayoutSavedEvent;
use OpenEMR\Events\Configuration\ListOptionsSavedEvent;
use OpenEMR\Services\Configuration\ConfigurationChangeNotifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ConfigurationChangeNotifierTest extends TestCase
{
    /**
     * With no listener nothing is listening, and dispatching does nothing.
     */
    public function testNoListener(): void
    {
        $notifier = new ConfigurationChangeNotifier(new EventDispatcher(), 4, new NullLogger());

        $this->assertFalse($notifier->isListening(LayoutSavedEvent::EVENT_NAME));
        $notifier->layoutSaved('DEM');
        $notifier->clinicalRuleSaved('rule_x');
        $notifier->globalsSaved(['a' => ['old' => '1', 'new' => '2']]);
        $notifier->listOptionsSaved('yesno', [], []);
        $this->addToAssertionCount(1);
    }

    /**
     * Without a dispatcher nothing is listening.
     */
    public function testNoDispatcher(): void
    {
        $notifier = new ConfigurationChangeNotifier(null, 4, new NullLogger());

        $this->assertFalse($notifier->isListening(LayoutSavedEvent::EVENT_NAME));
        $notifier->layoutSaved('DEM');
    }

    /**
     * Each method dispatches its event, attributed to the notifier's user.
     */
    public function testDispatchesEachEvent(): void
    {
        $dispatcher = new EventDispatcher();
        $received = [];
        foreach (
            [
                ListOptionsSavedEvent::EVENT_NAME,
                GlobalsSavedEvent::EVENT_NAME,
                LayoutSavedEvent::EVENT_NAME,
                ClinicalRuleSavedEvent::EVENT_NAME,
            ] as $eventName
        ) {
            $dispatcher->addListener($eventName, static function (object $event) use (&$received): void {
                $received[] = $event;
            });
        }
        $notifier = new ConfigurationChangeNotifier($dispatcher, 12, new NullLogger());
        $before = [['option_id' => 'a', 'title' => 'A']];

        $this->assertTrue($notifier->isListening(LayoutSavedEvent::EVENT_NAME));
        $notifier->listOptionsSaved('yesno', $before, []);
        $notifier->globalsSaved(['x' => ['old' => '1', 'new' => '0']]);
        $notifier->layoutSaved('LBFvitals');
        $notifier->clinicalRuleSaved('rule_x');

        $this->assertCount(4, $received);
        [$list, $globals, $layout, $rule] = $received;
        $this->assertInstanceOf(ListOptionsSavedEvent::class, $list);
        $this->assertSame('yesno', $list->listId);
        $this->assertSame($before, $list->before);
        $this->assertSame([], $list->after);
        $this->assertSame(12, $list->userId);
        $this->assertInstanceOf(GlobalsSavedEvent::class, $globals);
        $this->assertSame(['x' => ['old' => '1', 'new' => '0']], $globals->changes);
        $this->assertSame(12, $globals->userId);
        $this->assertInstanceOf(LayoutSavedEvent::class, $layout);
        $this->assertSame('LBFvitals', $layout->formId);
        $this->assertSame(12, $layout->userId);
        $this->assertInstanceOf(ClinicalRuleSavedEvent::class, $rule);
        $this->assertSame('rule_x', $rule->ruleId);
        $this->assertSame(12, $rule->userId);
    }

    /**
     * A globals save that changed nothing dispatches nothing.
     */
    public function testGlobalsSavedWithoutChangesDispatchesNothing(): void
    {
        $dispatcher = new EventDispatcher();
        $count = 0;
        $dispatcher->addListener(GlobalsSavedEvent::EVENT_NAME, static function () use (&$count): void {
            ++$count;
        });

        (new ConfigurationChangeNotifier($dispatcher, 1, new NullLogger()))->globalsSaved([]);

        $this->assertSame(0, $count);
    }

    /**
     * A listener that fails at run time after the save was written is logged, and
     * the save carries on.
     */
    public function testListenerRuntimeFailureIsLogged(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LayoutSavedEvent::EVENT_NAME, static function (): void {
            throw new \RuntimeException('listener failed');
        });
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            /**
             * Keep the record.
             *
             * @param array<mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        (new ConfigurationChangeNotifier($dispatcher, 1, $logger))->layoutSaved('LBFvitals');

        $this->assertCount(1, $logger->records);
        [$level, , $context] = $logger->records[0];
        $this->assertSame('error', $level);
        $this->assertSame(LayoutSavedEvent::EVENT_NAME, $context['event'] ?? null);
        $this->assertInstanceOf(\RuntimeException::class, $context['exception'] ?? null);
    }

    /**
     * A defect in a listener (here a LogicException) is not swallowed.
     */
    public function testListenerDefectPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LayoutSavedEvent::EVENT_NAME, static function (): void {
            throw new \LogicException('listener bug');
        });

        $this->expectException(\LogicException::class);
        (new ConfigurationChangeNotifier($dispatcher, 1, new NullLogger()))->layoutSaved('LBFvitals');
    }

    /**
     * userIdFromSession() accepts a positive whole number, as an int or digit string.
     */
    #[DataProvider('sessionUserIdProvider')]
    public function testUserIdFromSession(mixed $authUserId, ?int $expected): void
    {
        $this->assertSame($expected, ConfigurationChangeNotifier::userIdFromSession($authUserId));
    }

    /**
     * @return array<string, array{mixed, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sessionUserIdProvider(): array
    {
        return [
            'int' => [5, 5],
            'digit string' => ['17', 17],
            'zero' => [0, null],
            'zero string' => ['0', null],
            'negative' => [-3, null],
            'negative string' => ['-3', null],
            'not a number' => ['abc', null],
            'empty string' => ['', null],
            'null' => [null, null],
            'float' => [2.0, null],
        ];
    }
}
