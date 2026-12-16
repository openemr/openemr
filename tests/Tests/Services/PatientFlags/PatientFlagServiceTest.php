<?php

/**
 * Database tests for setting, clearing and listing a patient's flags.
 *
 * Each test makes its own patient (a new pid) and flags titled with TITLE_PREFIX, and removes
 * them afterwards along with their patient_flag and patient_flag_history rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\PatientFlags;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;
use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeSource;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagChange;
use OpenEMR\Services\PatientFlags\PatientFlagChangeNotAnnouncedException;
use OpenEMR\Services\PatientFlags\PatientFlagDefinitionService;
use OpenEMR\Services\PatientFlags\PatientFlagHistoryEntry;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Services\PatientFlags\PatientFlagRefusedException;
use OpenEMR\Services\PatientFlags\PatientFlagService;
use OpenEMR\Services\PatientFlags\PatientFlagStatus;
use OpenEMR\Services\PatientFlags\PatientId;
use OpenEMR\Services\PatientFlags\UserId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class PatientFlagServiceTest extends TestCase
{
    private const TITLE_PREFIX = 'PFTEST ';
    private const USER_ID = 1;

    private PatientFlagDefinitionService $definitions;
    private FrozenClock $clock;
    private FakeFlagAccess $access;
    private EventDispatcher $dispatcher;
    /** @var list<PatientFlagChangedEvent> */
    private array $events = [];
    private PatientFlagService $service;
    private int $pid;
    private PatientId $patient;
    private UserId $user;

    protected function setUp(): void
    {
        self::cleanUp();
        $this->definitions = new PatientFlagDefinitionService();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-03-01 09:00:00'));
        $this->access = new FakeFlagAccess();
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener(PatientFlagChangedEvent::EVENT_NAME, function (PatientFlagChangedEvent $event): void {
            $this->events[] = $event;
        });
        $this->service = new PatientFlagService($this->definitions, $this->access, $this->clock, $this->dispatcher);

        $maxPid = QueryUtils::fetchSingleValue('SELECT MAX(`pid`) AS `max` FROM `patient_data`', 'max');
        $this->pid = (is_numeric($maxPid) ? (int) $maxPid : 0) + 1;
        $this->patient = new PatientId($this->pid);
        $this->user = new UserId(self::USER_ID);
        QueryUtils::sqlInsert(
            "INSERT INTO `patient_data` SET `pid` = ?, `uuid` = ?, `pubpid` = ?, `fname` = 'Flag', `lname` = 'Test', "
            . "`DOB` = '1980-01-01', `sex` = 'Female'",
            [$this->pid, UuidRegistry::getRegistryForTable('patient_data')->createUuid(), 'pftest-' . $this->pid]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [$this->pid]);
        self::cleanUp();
    }

    #[Test]
    public function anUnansweredFlagIsListedWithNoAnswer(): void
    {
        $this->flag('Controlled substance');

        $status = $this->statusOf('Controlled substance');
        $this->assertNull($status->answer);
        $this->assertNull($status->lapsedAnswer);
        $this->assertNull($status->updatedAt);
        $this->assertFalse($status->showsHeaderBadge());
    }

    #[Test]
    public function settingAFlagStoresTheAnswerAndRecordsHistory(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');

        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, ' Agreement signed '), $this->user);

        $status = $this->statusOf('Controlled substance');
        $this->assertSame('Yes', $status->answer?->title);
        $this->assertSame('Agreement signed', $status->note);
        $this->assertSame('2026-03-01 09:00:00', $status->updatedAt?->format('Y-m-d H:i:s'));
        $this->assertNull($status->expiresAt, 'a flag without days valid never lapses');
        $this->assertNotSame('', $status->updatedBy);
        $this->assertTrue($status->showsHeaderBadge());

        $history = $this->service->historyForPatient($this->patient);
        $this->assertCount(1, $history);
        $this->assertNull($history[0]->oldAnswer);
        $this->assertSame('Yes', $history[0]->newAnswer);
        $this->assertSame('Agreement signed', $history[0]->note);
        $this->assertSame(FlagChangeSource::Staff, $history[0]->source);

        $uuid = QueryUtils::fetchSingleValue('SELECT `uuid` FROM `patient_flag` WHERE `pid` = ?', 'uuid', [$this->pid]);
        $this->assertIsString($uuid);
        $this->assertSame(16, strlen($uuid));
    }

    #[Test]
    public function changingAndClearingAFlagRecordEachStep(): void
    {
        $id = $this->flag('Controlled substance');
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''), $this->user);
        $this->clock->setTo(new \DateTimeImmutable('2026-03-02 09:00:00'));
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'No'), 'Stopped'), $this->user);
        $this->clock->setTo(new \DateTimeImmutable('2026-03-03 09:00:00'));
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, null, 'Entered in error'), $this->user);

        $this->assertNull($this->statusOf('Controlled substance')->answer);
        $this->assertSame(0, self::rowCount('patient_flag', $this->pid));

        $history = $this->service->historyForPatient($this->patient);
        $this->assertSame(
            [['No', null, 'Entered in error'], ['Yes', 'No', 'Stopped'], [null, 'Yes', '']],
            array_map(static fn(PatientFlagHistoryEntry $entry): array => [$entry->oldAnswer, $entry->newAnswer, $entry->note], $history)
        );
    }

    #[Test]
    public function clearingAnUnansweredFlagRecordsNothing(): void
    {
        $id = $this->flag('Controlled substance');

        $this->service->setFlag(new PatientFlagChange($this->patient, $id, null, ''), $this->user);

        $this->assertSame([], $this->service->historyForPatient($this->patient));
        $this->assertSame([], $this->events, 'nothing changed, so nothing is announced');
    }

    #[Test]
    public function eachSavedChangeIsAnnouncedAfterItIsSaved(): void
    {
        $id = $this->flag('Controlled substance', validForDays: 30);
        $yes = $this->option($id, 'Yes');
        $no = $this->option($id, 'No');
        $saved = [];
        $this->dispatcher->addListener(PatientFlagChangedEvent::EVENT_NAME, function () use (&$saved): void {
            $saved[] = self::rowCount('patient_flag_history', $this->pid);
        });

        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, ''), $this->user);
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $no, ''), $this->user);
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, null, 'Entered in error'), $this->user);

        $this->assertSame([1, 2, 3], $saved, 'each event follows its history row');
        $this->assertCount(3, $this->events);
        [$set, $changed, $cleared] = $this->events;

        $this->assertSame($this->pid, $set->pid->value);
        $this->assertSame($id->value, $set->definitionId->value);
        $this->assertNull($set->oldOptionId);
        $this->assertSame($yes->value, $set->newOptionId?->value);
        $this->assertSame('PFYES', $set->newOptionCode);
        $this->assertSame(self::USER_ID, $set->userId->value);
        $this->assertSame(FlagChangeSource::Staff, $set->source);
        $this->assertNull($set->sourceId);
        $this->assertSame('2026-03-01 09:00:00', $set->changedAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-31 09:00:00', $set->expiresAt?->format('Y-m-d H:i:s'));

        $this->assertSame([$yes->value, $no->value], [$changed->oldOptionId?->value, $changed->newOptionId?->value]);
        $this->assertNull($changed->newOptionCode, 'the No answer has no code');

        $this->assertSame($no->value, $cleared->oldOptionId?->value);
        $this->assertNull($cleared->newOptionId);
        $this->assertNull($cleared->newOptionCode);
        $this->assertNull($cleared->expiresAt);
    }

    #[Test]
    public function aRefusedChangeIsNotAnnounced(): void
    {
        $id = $this->flag('Controlled substance', requiresReason: true);

        $this->assertRefused(PatientFlagRefusal::ReasonRequired, new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''));

        $this->assertSame([], $this->events);
    }

    #[Test]
    public function aListenerThatFailsDoesNotUndoTheChange(): void
    {
        $id = $this->flag('Controlled substance');
        $this->dispatcher->addListener(PatientFlagChangedEvent::EVENT_NAME, static function (): never {
            throw new \RuntimeException('listener failed');
        });

        $caught = null;
        try {
            $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''), $this->user);
        } catch (PatientFlagChangeNotAnnouncedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(PatientFlagChangeNotAnnouncedException::class, $caught, 'saved, so not a failed save');
        $this->assertSame('listener failed', $caught->getPrevious()?->getMessage());
        $this->assertSame($id->value, $caught->event->definitionId->value);

        $this->assertSame('Yes', $this->statusOf('Controlled substance')->answer?->title);
        $this->assertSame(1, self::rowCount('patient_flag_history', $this->pid));
    }

    #[Test]
    public function theCallerSaysWhatStartedTheChange(): void
    {
        $id = $this->flag('Controlled substance');

        $this->service->setFlag(
            new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), '', FlagChangeSource::Questionnaire, 42),
            $this->user
        );

        $history = $this->service->historyForPatient($this->patient);
        $this->assertSame(FlagChangeSource::Questionnaire, $history[0]->source);
        $this->assertSame(
            42,
            QueryUtils::fetchSingleValue('SELECT `source_id` FROM `patient_flag_history` WHERE `pid` = ?', 'source_id', [$this->pid])
        );
        $this->assertSame([FlagChangeSource::Questionnaire, 42], [$this->events[0]->source, $this->events[0]->sourceId]);
    }

    #[Test]
    public function aSourceThisVersionDoesNotKnowStillListsTheHistory(): void
    {
        $id = $this->flag('Controlled substance');
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''), $this->user);
        QueryUtils::sqlStatementThrowException("UPDATE `patient_flag_history` SET `source` = 'newer' WHERE `pid` = ?", [$this->pid]);

        $history = $this->service->historyForPatient($this->patient);

        $this->assertCount(1, $history);
        $this->assertNull($history[0]->source);
    }

    #[Test]
    public function aSourceIdMustBePositive(): void
    {
        $this->expectException(\DomainException::class);
        new PatientFlagChange($this->patient, new FlagDefinitionId(1), null, '', FlagChangeSource::Rule, 0);
    }

    #[Test]
    public function anAnswerLapsesAfterItsDaysValid(): void
    {
        $id = $this->flag('Flu Vaccine', validForDays: 30);
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''), $this->user);

        $status = $this->statusOf('Flu Vaccine');
        $this->assertSame('2026-03-31 09:00:00', $status->expiresAt?->format('Y-m-d H:i:s'));
        $this->assertSame('Yes', $status->answer?->title);

        $this->clock->setTo(new \DateTimeImmutable('2026-03-31 09:00:00'));
        $lapsed = $this->statusOf('Flu Vaccine');
        $this->assertNull($lapsed->answer);
        $this->assertSame('Yes', $lapsed->lapsedAnswer?->title);
        $this->assertSame([], $this->service->headerBadges($this->patient));
    }

    #[Test]
    public function headerBadgesOnlyIncludeBadgeAnswersOfHeaderFlags(): void
    {
        $shown = $this->flag('Controlled substance');
        $cardOnly = $this->flag('Interpreter', showInHeader: false);
        $noBadge = $this->flag('Fall risk');
        $this->service->setFlag(new PatientFlagChange($this->patient, $shown, $this->option($shown, 'Yes'), ''), $this->user);
        $this->service->setFlag(new PatientFlagChange($this->patient, $cardOnly, $this->option($cardOnly, 'Yes'), ''), $this->user);
        $this->service->setFlag(new PatientFlagChange($this->patient, $noBadge, $this->option($noBadge, 'No'), ''), $this->user);

        $badges = $this->service->headerBadges($this->patient);

        $this->assertSame(
            [self::TITLE_PREFIX . 'Controlled substance'],
            array_map(static fn(PatientFlagStatus $status): string => $status->definition->title, $badges)
        );
    }

    #[Test]
    public function aRestrictedFlagIsHiddenFromUsersWithoutItsAccessControl(): void
    {
        $id = $this->flag('Behavioral health', acoSpec: 'patients|med');
        $this->access->granted = ['patients|med'];
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''), $this->user);
        $this->assertSame('Yes', $this->statusOf('Behavioral health')->answer?->title);
        $this->assertCount(1, $this->service->historyForPatient($this->patient));

        $this->access->granted = [];

        $this->assertNull($this->findStatus('Behavioral health'));
        $this->assertSame([], $this->service->historyForPatient($this->patient));
        $this->assertRefused(
            PatientFlagRefusal::FlagNotFound,
            new PatientFlagChange($this->patient, $id, null, '')
        );
    }

    #[Test]
    public function aRetiredFlagIsNotListedOrChangeable(): void
    {
        $id = $this->flag('Controlled substance');
        $this->definitions->setDefinitionActive($id, false);

        $this->assertNull($this->findStatus('Controlled substance'));
        $this->assertRefused(PatientFlagRefusal::FlagNotFound, new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), ''));
    }

    #[Test]
    public function aRetiredAnswerStillShowsWhereSetAndCanOnlyBeKept(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, ''), $this->user);
        $this->definitions->setOptionActive($yes, false);

        $this->assertSame('Yes', $this->statusOf('Controlled substance')->answer?->title);

        // Saving a new reason keeps the retired answer the patient already has.
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, 'Renewed'), $this->user);
        $status = $this->statusOf('Controlled substance');
        $this->assertSame(['Yes', 'Renewed'], [$status->answer?->title, $status->note]);

        // It can't be chosen again once the patient has another answer.
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'No'), ''), $this->user);
        $this->assertRefused(PatientFlagRefusal::AnswerNotOffered, new PatientFlagChange($this->patient, $id, $yes, ''));
    }

    #[Test]
    public function historyIsLimitedPerFlag(): void
    {
        $busy = $this->flag('Controlled substance');
        $quiet = $this->flag('Fall risk');
        $this->service->setFlag(new PatientFlagChange($this->patient, $quiet, $this->option($quiet, 'Yes'), 'Once'), $this->user);
        foreach (['Yes', 'No', 'Yes'] as $day => $answer) {
            $this->clock->setTo(new \DateTimeImmutable('2026-03-0' . ($day + 2) . ' 09:00:00'));
            $this->service->setFlag(new PatientFlagChange($this->patient, $busy, $this->option($busy, $answer), ''), $this->user);
        }

        $history = $this->service->historyForPatient($this->patient, 2);

        $this->assertSame(
            [[$busy->value, 'No', 'Yes'], [$busy->value, 'Yes', 'No'], [$quiet->value, null, 'Yes']],
            array_map(static fn(PatientFlagHistoryEntry $entry): array => [$entry->definitionId->value, $entry->oldAnswer, $entry->newAnswer], $history),
            'the busy flag keeps its newest two; the quiet flag keeps its one'
        );
    }

    #[Test]
    public function anAnswerFromAnotherFlagIsRefused(): void
    {
        $id = $this->flag('Controlled substance');
        $other = $this->flag('Fall risk');

        $this->assertRefused(
            PatientFlagRefusal::AnswerNotOffered,
            new PatientFlagChange($this->patient, $id, $this->option($other, 'Yes'), '')
        );
    }

    #[Test]
    public function anAnswerDeletedAfterTheFlagWasReadIsRefused(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin deletes the unused answer before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        $this->definitions->deleteOption($yes);

        $this->assertRefused(PatientFlagRefusal::AnswerNotOffered, new PatientFlagChange($this->patient, $id, $yes, ''));
        $this->assertSame(0, self::rowCount('patient_flag', $this->pid));
    }

    #[Test]
    public function anAnswerRetiredAfterTheFlagWasReadIsRefused(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin retires the answer before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        $this->definitions->setOptionActive($yes, false);

        $this->assertRefused(PatientFlagRefusal::AnswerNotOffered, new PatientFlagChange($this->patient, $id, $yes, ''));
        $this->assertSame(0, self::rowCount('patient_flag', $this->pid));
        $this->assertSame(0, self::rowCount('patient_flag_history', $this->pid));
    }

    #[Test]
    public function aFlagRetiredAfterItWasReadIsRefused(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin retires it before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        QueryUtils::sqlStatementThrowException('UPDATE `patient_flag_definition` SET `active` = 0 WHERE `id` = ?', [$id->value]);

        $this->assertRefused(PatientFlagRefusal::FlagNotFound, new PatientFlagChange($this->patient, $id, $yes, ''));
        $this->assertSame(0, self::rowCount('patient_flag_history', $this->pid));
    }

    #[Test]
    public function aReasonRequiredAfterTheFlagWasReadIsEnforced(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin starts requiring a reason before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        QueryUtils::sqlStatementThrowException('UPDATE `patient_flag_definition` SET `requires_reason` = 1 WHERE `id` = ?', [$id->value]);

        $this->assertRefused(PatientFlagRefusal::ReasonRequired, new PatientFlagChange($this->patient, $id, $yes, ''));
        $this->assertSame(0, self::rowCount('patient_flag_history', $this->pid));
    }

    #[Test]
    public function theExpiryUsesTheDaysValidAsSaved(): void
    {
        $id = $this->flag('Controlled substance', validForDays: 30);
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin changes its days valid before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        QueryUtils::sqlStatementThrowException('UPDATE `patient_flag_definition` SET `valid_for_days` = 10 WHERE `id` = ?', [$id->value]);

        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, ''), $this->user);

        $this->assertSame('2026-03-11 09:00:00', $this->events[0]->expiresAt?->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function theEventReportsTheAnswerCodeAsSaved(): void
    {
        $id = $this->flag('Controlled substance');
        $yes = $this->option($id, 'Yes');
        // The service reads the flag, then an admin recodes the answer before it saves.
        $this->service = $this->serviceReading($this->definitions->listDefinitions());
        QueryUtils::sqlStatementThrowException('UPDATE `patient_flag_option` SET `code` = ? WHERE `id` = ?', ['PFNEW', $yes->value]);

        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $yes, ''), $this->user);

        $this->assertCount(1, $this->events);
        $this->assertSame('PFNEW', $this->events[0]->newOptionCode);
    }

    #[Test]
    public function aFlagThatNeedsAReasonRefusesAChangeWithoutOne(): void
    {
        $id = $this->flag('Controlled substance', requiresReason: true);

        $this->assertRefused(PatientFlagRefusal::ReasonRequired, new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), '   '));
        $this->service->setFlag(new PatientFlagChange($this->patient, $id, $this->option($id, 'Yes'), 'Signed'), $this->user);
        $this->assertSame('Yes', $this->statusOf('Controlled substance')->answer?->title);
    }

    #[Test]
    public function aMissingPatientIsRefused(): void
    {
        $id = $this->flag('Controlled substance');

        $this->assertRefused(PatientFlagRefusal::PatientNotFound, new PatientFlagChange(new PatientId($this->pid + 1000), $id, $this->option($id, 'Yes'), ''));
        $this->expectException(\DomainException::class);
        new PatientId(0);
    }

    /**
     * A service that keeps reading these definitions, as one that loaded the flag just before an
     * admin changed it would.
     *
     * @param list<FlagDefinition> $stale
     */
    private function serviceReading(array $stale): PatientFlagService
    {
        return new PatientFlagService(
            new class ($stale) extends PatientFlagDefinitionService {
                /** @param list<FlagDefinition> $stale */
                public function __construct(private readonly array $stale)
                {
                    parent::__construct();
                }

                public function listDefinitions(): array
                {
                    return $this->stale;
                }
            },
            $this->access,
            $this->clock,
            $this->dispatcher,
        );
    }

    private function assertRefused(PatientFlagRefusal $expected, PatientFlagChange $change): void
    {
        $refusal = null;
        try {
            $this->service->setFlag($change, $this->user);
        } catch (PatientFlagRefusedException $e) {
            $refusal = $e->refusal;
        }
        $this->assertSame($expected, $refusal);
    }

    private function flag(
        string $title,
        ?int $validForDays = null,
        bool $showInHeader = true,
        string $acoSpec = '',
        bool $requiresReason = false,
    ): FlagDefinitionId {
        return $this->definitions->createDefinition(
            new FlagDefinitionDraft(
                title: self::TITLE_PREFIX . $title,
                description: '',
                abbreviation: 'PF',
                codeSystem: null,
                code: null,
                acoSpec: $acoSpec,
                requiresReason: $requiresReason,
                validForDays: $validForDays,
                showInHeader: $showInHeader,
                seq: 0,
            ),
            [
                new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Warning, 'Check it', 'PFYES'),
                new FlagOptionDraft('No', 20, true, false, null, '', null),
            ]
        );
    }

    private function option(FlagDefinitionId $id, string $title): FlagOptionId
    {
        $definition = $this->definitions->findDefinition($id);
        $this->assertInstanceOf(FlagDefinition::class, $definition);
        foreach ($definition->options as $option) {
            if ($option->title === $title) {
                return $option->id;
            }
        }
        $this->fail("No answer {$title}");
    }

    private function statusOf(string $title): PatientFlagStatus
    {
        $status = $this->findStatus($title);
        $this->assertNotNull($status, "{$title} is listed");

        return $status;
    }

    private function findStatus(string $title): ?PatientFlagStatus
    {
        foreach ($this->service->flagsForPatient($this->patient) as $status) {
            if ($status->definition->title === self::TITLE_PREFIX . $title) {
                return $status;
            }
        }

        return null;
    }

    private static function rowCount(string $table, int $pid): int
    {
        $count = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS `n` FROM ' . QueryUtils::escapeTableName($table) . ' WHERE `pid` = ?',
            'n',
            [$pid]
        );

        return is_numeric($count) ? (int) $count : -1;
    }

    private static function cleanUp(): void
    {
        $ids = 'SELECT `id` FROM `patient_flag_definition` WHERE `title` LIKE ?';
        $like = [QueryUtils::escapeForLike(self::TITLE_PREFIX) . '%'];
        QueryUtils::sqlStatementThrowException("DELETE FROM `patient_flag` WHERE `flag_definition_id` IN ({$ids})", $like);
        QueryUtils::sqlStatementThrowException("DELETE FROM `patient_flag_history` WHERE `flag_definition_id` IN ({$ids})", $like);
        QueryUtils::sqlStatementThrowException("DELETE FROM `patient_flag_option` WHERE `flag_definition_id` IN ({$ids})", $like);
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_definition` WHERE `title` LIKE ?', $like);
    }
}
