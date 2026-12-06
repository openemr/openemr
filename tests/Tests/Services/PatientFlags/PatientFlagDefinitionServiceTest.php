<?php

/**
 * Database tests for patient flag definitions and their answers.
 *
 * Every row a test makes carries the TITLE_PREFIX and is removed afterwards, along with any
 * patient_flag or patient_flag_history rows pointing at it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\PatientFlags;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeRefusal;
use OpenEMR\Services\PatientFlags\FlagChangeRefusedException;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionDraft;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use OpenEMR\Services\PatientFlags\FlagOptionId;
use OpenEMR\Services\PatientFlags\PatientFlagDefinitionService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PatientFlagDefinitionServiceTest extends TestCase
{
    private const TITLE_PREFIX = 'PFTEST ';
    private const TEST_PID = 999_999_001;

    private PatientFlagDefinitionService $service;

    protected function setUp(): void
    {
        $this->service = new PatientFlagDefinitionService();
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
    }

    #[Test]
    public function aNewFlagIsStoredWithItsAnswersAndAUuid(): void
    {
        $id = $this->service->createDefinition(
            self::definitionDraft('Controlled substance', codeSystem: 'urn:pftest', code: 'cs'),
            [
                new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Danger, 'Check the PDMP', 'y'),
                new FlagOptionDraft('No', 20, true, false, null, '', 'n'),
            ]
        );

        $flag = $this->definition($id);
        $this->assertSame(self::TITLE_PREFIX . 'Controlled substance', $flag->title);
        $this->assertSame('urn:pftest', $flag->codeSystem);
        $this->assertSame('cs', $flag->code);
        $this->assertTrue($flag->active);
        $this->assertNotNull($flag->uuid);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $flag->uuid);
        $this->assertSame(['Yes', 'No'], self::titles($flag->options));
        $this->assertSame(BadgeStyle::Danger, $flag->options[0]->badgeStyle);
        $this->assertSame('Check the PDMP', $flag->options[0]->actionText);
        $this->assertNull($flag->options[1]->badgeStyle);
        $this->assertTrue($flag->options[1]->isDefault);
    }

    #[Test]
    public function editingAFlagChangesItsSettings(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Flu Vaccine'));

        $this->service->updateDefinition($id, new FlagDefinitionDraft(
            title: self::TITLE_PREFIX . 'Flu vaccine',
            description: 'Offer during flu season',
            abbreviation: 'FLU',
            codeSystem: null,
            code: null,
            acoSpec: 'patients|med',
            requiresReason: true,
            validForDays: 365,
            showInHeader: false,
            showOnFlowBoard: true,
            seq: 5,
        ));

        $flag = $this->definition($id);
        $this->assertSame(self::TITLE_PREFIX . 'Flu vaccine', $flag->title);
        $this->assertSame('Offer during flu season', $flag->description);
        $this->assertSame('FLU', $flag->abbreviation);
        $this->assertSame('patients|med', $flag->acoSpec);
        $this->assertTrue($flag->requiresReason);
        $this->assertSame(365, $flag->validForDays);
        $this->assertFalse($flag->showInHeader);
        $this->assertTrue($flag->showOnFlowBoard);
        $this->assertSame(5, $flag->seq);
    }

    #[Test]
    public function twoFlagsCannotShareACode(): void
    {
        $this->service->createDefinition(self::definitionDraft('First', codeSystem: 'urn:pftest', code: 'same'));
        $second = $this->service->createDefinition(self::definitionDraft('Second'));

        $this->assertRefused(
            FlagChangeRefusal::CodeInUse,
            fn(): FlagDefinitionId => $this->service->createDefinition(self::definitionDraft('Third', codeSystem: 'urn:pftest', code: 'same'))
        );
        $this->assertRefused(
            FlagChangeRefusal::CodeInUse,
            fn() => $this->service->updateDefinition($second, self::definitionDraft('Second', codeSystem: 'urn:pftest', code: 'same'))
        );
    }

    #[Test]
    public function aFlagMayKeepItsOwnCodeWhenSaved(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Coded', codeSystem: 'urn:pftest', code: 'own'));

        $this->service->updateDefinition($id, self::definitionDraft('Coded again', codeSystem: 'urn:pftest', code: 'own'));

        $this->assertSame(self::TITLE_PREFIX . 'Coded again', $this->definition($id)->title);
    }

    #[Test]
    public function anAnswerAddedWithoutAPositionGoesLast(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Need Table'), [
            new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Info, '', null),
            new FlagOptionDraft('No', 20, false, false, null, '', null),
        ]);

        $this->service->addOption($id, new FlagOptionDraft('Unknown', null, false, false, null, '', null));

        $options = $this->definition($id)->options;
        $this->assertSame(['Yes', 'No', 'Unknown'], self::titles($options));
        $this->assertSame(30, $options[2]->seq);
    }

    #[Test]
    public function onlyOneAnswerIsPreselected(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Able to Weigh'), [
            new FlagOptionDraft('Yes', 10, true, false, null, '', null),
            new FlagOptionDraft('No', 20, false, true, BadgeStyle::Warning, 'Skip the weight', null),
        ]);
        $no = $this->definition($id)->options[1];

        $this->service->updateOption($no->id, new FlagOptionDraft('No', null, true, true, BadgeStyle::Warning, 'Skip the weight', null));

        $options = $this->definition($id)->options;
        $this->assertFalse($options[0]->isDefault);
        $this->assertTrue($options[1]->isDefault);
        $this->assertSame(20, $options[1]->seq, 'a blank position keeps the stored one');
    }

    #[Test]
    public function twoAnswersOfOneFlagCannotShareACode(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('B12'), [
            new FlagOptionDraft('Yes', 10, false, false, null, '', 'y'),
        ]);

        $this->assertRefused(
            FlagChangeRefusal::OptionCodeInUse,
            fn(): FlagOptionId => $this->service->addOption($id, new FlagOptionDraft('Also yes', null, false, false, null, '', 'y'))
        );
    }

    #[Test]
    public function anUnusedFlagIsDeletedWithItsAnswers(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Temporary'), [
            new FlagOptionDraft('Yes', 10, false, false, null, '', null),
        ]);

        $this->assertFalse($this->service->isDefinitionInUse($id));
        $this->service->deleteDefinition($id);

        $this->assertNull($this->service->findDefinition($id));
        $this->assertSame(0, self::optionCount($id));
    }

    #[Test]
    public function aFlagAPatientHasIsRetiredNotDeleted(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Hospice'), [
            new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Dark, '', null),
        ]);
        $yes = $this->definition($id)->options[0];
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag` (`pid`, `flag_definition_id`, `flag_option_id`, `updated_by`, `updated_at`) VALUES (?, ?, ?, 1, NOW())',
            [self::TEST_PID, $id->value, $yes->id->value]
        );

        $this->assertTrue($this->service->isDefinitionInUse($id));
        $this->assertTrue($this->service->isOptionInUse($yes->id));
        $this->assertSame(1, $this->service->patientCountsByDefinition()[$id->value] ?? 0);
        $this->assertRefused(FlagChangeRefusal::DefinitionInUse, fn() => $this->service->deleteDefinition($id));
        $this->assertRefused(FlagChangeRefusal::OptionInUse, fn() => $this->service->deleteOption($yes->id));

        $this->service->setDefinitionActive($id, false);
        $this->assertFalse($this->definition($id)->active);
        $this->service->setDefinitionActive($id, true);
        $this->assertTrue($this->definition($id)->active);
    }

    #[Test]
    public function aFlagOnlyInHistoryIsStillInUse(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Pregnancy'), [
            new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Primary, '', null),
            new FlagOptionDraft('No', 20, false, false, null, '', null),
        ]);
        $no = $this->definition($id)->options[1];
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag_history` (`pid`, `flag_definition_id`, `old_option_id`, `new_option_id`, `changed_by`, `changed_at`)
             VALUES (?, ?, NULL, ?, 1, NOW())',
            [self::TEST_PID, $id->value, $no->id->value]
        );

        $this->assertTrue($this->service->isDefinitionInUse($id));
        $this->assertTrue($this->service->isOptionInUse($no->id));
        $this->assertFalse($this->service->isOptionInUse($this->definition($id)->options[0]->id));
    }

    #[Test]
    public function aRetiredAnswerIsNoLongerOfferedOrPreselected(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Testosterone'), [
            new FlagOptionDraft('Yes', 10, true, true, BadgeStyle::Success, 'Give the injection', null),
            new FlagOptionDraft('No', 20, false, false, null, '', null),
        ]);
        $yes = $this->definition($id)->options[0];

        $this->service->setOptionActive($yes->id, false);

        $flag = $this->definition($id);
        $this->assertFalse($flag->options[0]->active);
        $this->assertFalse($flag->options[0]->isDefault);
        $this->assertSame(['No'], self::titles($flag->activeOptions()));
    }

    #[Test]
    public function editingARetiredAnswerKeepsItNonDefaultAndLeavesTheCurrentDefault(): void
    {
        $id = $this->service->createDefinition(self::definitionDraft('Vitamin B12'), [
            new FlagOptionDraft('Yes', 10, false, true, BadgeStyle::Info, '', null),
            new FlagOptionDraft('No', 20, true, false, null, '', null),
        ]);
        [$yes, $no] = $this->definition($id)->options;
        $this->service->setOptionActive($yes->id, false);

        $this->service->updateOption($yes->id, new FlagOptionDraft('Yes', 10, true, true, BadgeStyle::Info, '', null));

        $flag = $this->definition($id);
        $this->assertFalse($flag->options[0]->isDefault);
        $this->assertSame($no->id->value, $flag->options[1]->id->value);
        $this->assertTrue($flag->options[1]->isDefault);
    }

    #[Test]
    public function changesToAMissingFlagOrAnswerAreRefused(): void
    {
        $gone = new FlagDefinitionId(PHP_INT_MAX);

        $this->assertRefused(FlagChangeRefusal::DefinitionNotFound, fn() => $this->service->updateDefinition($gone, self::definitionDraft('Gone')));
        $this->assertRefused(
            FlagChangeRefusal::DefinitionNotFound,
            fn(): FlagOptionId => $this->service->addOption($gone, new FlagOptionDraft('Yes', null, false, false, null, '', null))
        );
        $this->assertRefused(
            FlagChangeRefusal::OptionNotFound,
            fn() => $this->service->setOptionActive(new FlagOptionId(PHP_INT_MAX), false)
        );
    }

    #[Test]
    public function theListPutsActiveFlagsFirstInOrder(): void
    {
        $later = $this->service->createDefinition(self::definitionDraft('Later', seq: 20));
        $earlier = $this->service->createDefinition(self::definitionDraft('Earlier', seq: 10));
        $retired = $this->service->createDefinition(self::definitionDraft('Retired', seq: 1));
        $this->service->setDefinitionActive($retired, false);

        $ours = array_values(array_filter(
            $this->service->listDefinitions(),
            static fn(FlagDefinition $flag): bool => str_starts_with($flag->title, self::TITLE_PREFIX)
        ));

        $this->assertSame(
            [$earlier->value, $later->value, $retired->value],
            array_map(static fn(FlagDefinition $flag): int => $flag->id->value, $ours)
        );
    }

    private function definition(FlagDefinitionId $id): FlagDefinition
    {
        $flag = $this->service->findDefinition($id);
        $this->assertNotNull($flag);

        return $flag;
    }

    private function assertRefused(FlagChangeRefusal $expected, callable $change): void
    {
        $refusal = null;
        try {
            $change();
        } catch (FlagChangeRefusedException $e) {
            $refusal = $e->refusal;
        }

        $this->assertSame($expected, $refusal);
    }

    private static function definitionDraft(string $title, ?string $codeSystem = null, ?string $code = null, int $seq = 0): FlagDefinitionDraft
    {
        return new FlagDefinitionDraft(
            title: self::TITLE_PREFIX . $title,
            description: '',
            abbreviation: 'PF',
            codeSystem: $codeSystem,
            code: $code,
            acoSpec: '',
            requiresReason: false,
            validForDays: null,
            showInHeader: true,
            showOnFlowBoard: true,
            seq: $seq,
        );
    }

    /**
     * @param list<FlagOption> $options
     * @return list<string>
     */
    private static function titles(array $options): array
    {
        return array_map(static fn(FlagOption $option): string => $option->title, $options);
    }

    private static function optionCount(FlagDefinitionId $id): int
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT COUNT(*) AS `n` FROM `patient_flag_option` WHERE `flag_definition_id` = ?',
            [$id->value]
        );
        $count = $rows[0]['n'] ?? null;
        self::assertIsNumeric($count);

        return (int) $count;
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
