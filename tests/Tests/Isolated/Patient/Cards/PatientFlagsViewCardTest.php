<?php

/**
 * Isolated tests for what the Patient Flags dashboard card hands its template.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Patient\Cards\PatientFlagsViewCard;
use OpenEMR\Services\PatientFlags\FlagChangeSource;
use OpenEMR\Services\PatientFlags\FlagDefinition;
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\FlagOption;
use OpenEMR\Services\PatientFlags\PatientFlagHistoryEntry;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Tests\Isolated\Services\PatientFlags\FakePatientFlagService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class PatientFlagsViewCardTest extends TestCase
{
    private bool $translationWas;

    protected function setUp(): void
    {
        // xl() would otherwise query the translation tables.
        $this->translationWas = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWas);
    }

    #[Test]
    public function eachFlagCarriesItsAnswerOptionsAndHistory(): void
    {
        $service = new FakePatientFlagService();
        $cs = FakePatientFlagService::definition(1, 'Controlled substance');
        $flu = FakePatientFlagService::definition(2, 'Flu Vaccine');
        $service->statuses = [FakePatientFlagService::status($cs, 'Yes'), FakePatientFlagService::status($flu, null)];
        $service->history = [
            new PatientFlagHistoryEntry(new FlagDefinitionId(1), null, 'Yes', 'Signed', 'Pat Staff', new \DateTimeImmutable('2026-03-01 09:00:00'), FlagChangeSource::Staff),
        ];

        $vars = self::card($service, ['flag_saved' => '1'])->getTemplateVariables();

        $this->assertSame(1, $vars['savedFlagId']);
        $this->assertNull($vars['error']);
        $this->assertTrue($vars['canSet']);
        $this->assertSame('/openemr/interface/super/patient_flags.php', $vars['settingsUrl']);
        $flags = $vars['flags'];
        $this->assertCount(2, $flags);

        $this->assertSame(
            ['title' => 'Yes', 'showsBadge' => true, 'badgeStyle' => 'danger', 'actionText' => 'Check it'],
            $flags[0]['answer']
        );
        $this->assertSame('2026-03-01 09:00:00', $flags[0]['updatedAt']);
        $this->assertSame([true, false], array_column($flags[0]['options'], 'selected'), 'the current answer is preselected');
        $this->assertCount(1, $flags[0]['history']);
        $this->assertSame([null, 'Yes'], [$flags[0]['history'][0]['oldAnswer'], $flags[0]['history'][0]['newAnswer']]);

        $this->assertNull($flags[1]['answer']);
        $this->assertSame([false, true], array_column($flags[1]['options'], 'selected'), 'an unanswered flag preselects the default');
        $this->assertSame([], $flags[1]['history']);
    }

    #[Test]
    public function aRefusalSentBackIsShownForItsFlag(): void
    {
        $vars = self::card(new FakePatientFlagService(), ['flag_error' => 'ReasonRequired', 'flag_def' => '3'])->getTemplateVariables();

        $this->assertSame(3, $vars['errorFlagId']);
        $this->assertIsString($vars['error']);
        $this->assertNull($vars['savedFlagId']);
    }

    #[Test]
    public function theCollapseTargetIsTheSettingTheDashboardSaves(): void
    {
        $vars = self::card(new FakePatientFlagService(), [])->getTemplateVariables();

        $this->assertSame(PatientFlagsViewCard::EXPAND_SETTING, $vars['id']);
        $this->assertStringEndsWith('_expand', $vars['id'], 'user_settings.php saves only _expand targets');
    }

    #[Test]
    public function aRetiredCurrentAnswerIsOfferedAndSelected(): void
    {
        $base = FakePatientFlagService::definition(1, 'Controlled substance');
        $yes = $base->options[0];
        $retiredYes = new FlagOption($yes->id, $yes->definitionId, $yes->title, $yes->seq, $yes->isDefault, $yes->showsBadge, $yes->badgeStyle, $yes->actionText, $yes->code, false);
        $definition = new FlagDefinition(
            $base->id,
            $base->uuid,
            $base->title,
            $base->description,
            $base->abbreviation,
            $base->codeSystem,
            $base->code,
            $base->acoSpec,
            $base->requiresReason,
            $base->validForDays,
            $base->showInHeader,
            $base->seq,
            $base->active,
            [$retiredYes, $base->options[1]],
        );
        $service = new FakePatientFlagService();
        $service->statuses = [FakePatientFlagService::status($definition, 'Yes')];

        $options = self::card($service, [])->getTemplateVariables()['flags'][0]['options'];

        $this->assertSame(['Yes', 'No'], array_column($options, 'title'));
        $this->assertSame([true, false], array_column($options, 'selected'), 'saving only a reason keeps the retired answer');
        $this->assertSame([true, false], array_column($options, 'retired'));
    }

    #[Test]
    public function aRefusedChangeReopensOnTheAnswerChosen(): void
    {
        $service = new FakePatientFlagService();
        $cs = FakePatientFlagService::definition(1, 'Controlled substance');
        $flu = FakePatientFlagService::definition(2, 'Flu Vaccine');
        $service->statuses = [FakePatientFlagService::status($cs, 'No'), FakePatientFlagService::status($flu, 'No')];

        $flags = self::card($service, ['flag_error' => 'ReasonRequired', 'flag_def' => '1', 'flag_option' => '11'])
            ->getTemplateVariables()['flags'];

        $this->assertSame([true, false], array_column($flags[0]['options'], 'selected'), 'the refused Yes, not the stored No');
        $this->assertSame([false, true], array_column($flags[1]['options'], 'selected'), 'other flags keep their stored answer');
    }

    #[Test]
    public function aRefusedClearReopensOnNotAnswered(): void
    {
        $service = new FakePatientFlagService();
        $service->statuses = [FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), 'Yes')];

        $flag = self::card($service, ['flag_error' => 'ReasonRequired', 'flag_def' => '1', 'flag_option' => '0'])
            ->getTemplateVariables()['flags'][0];

        $this->assertSame([false, false], array_column($flag['options'], 'selected'));
    }

    #[Test]
    public function anAnswerWithoutARecognizedErrorIsIgnored(): void
    {
        $service = new FakePatientFlagService();
        $service->statuses = [FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), 'No')];

        foreach ([['flag_option' => '11'], ['flag_def' => '1', 'flag_option' => '11'], ['flag_error' => 'Bogus', 'flag_def' => '1', 'flag_option' => '11']] as $query) {
            $vars = self::card($service, $query)->getTemplateVariables();
            $this->assertSame([false, true], array_column($vars['flags'][0]['options'], 'selected'), 'the stored No stays selected');
            $this->assertNull($vars['errorFlagId']);
        }
    }

    #[Test]
    public function aRefusedAnswerNoLongerOfferedFallsBackToTheStoredOne(): void
    {
        $service = new FakePatientFlagService();
        $service->statuses = [FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), 'No')];

        $flag = self::card($service, ['flag_error' => 'AnswerNotOffered', 'flag_def' => '1', 'flag_option' => '99'])
            ->getTemplateVariables()['flags'][0];

        $this->assertSame([false, true], array_column($flag['options'], 'selected'), 'saving unchanged keeps No instead of clearing it');

        $service->statuses = [FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), null)];
        $flag = self::card($service, ['flag_error' => 'AnswerNotOffered', 'flag_def' => '1', 'flag_option' => '99'])
            ->getTemplateVariables()['flags'][0];

        $this->assertSame([false, false], array_column($flag['options'], 'selected'), 'with no stored answer: Not answered, not the default No');
    }

    #[Test]
    public function everyErrorCodeHasAMessageAndUnknownOnesAreIgnored(): void
    {
        foreach (PatientFlagRefusal::cases() as $refusal) {
            $this->assertNotEmpty(PatientFlagsViewCard::errorMessage($refusal->name), $refusal->name);
        }
        $this->assertNotEmpty(PatientFlagsViewCard::errorMessage(PatientFlagsViewCard::ERROR_SAVE_FAILED));
        $this->assertNotEmpty(PatientFlagsViewCard::errorMessage(PatientFlagsViewCard::ERROR_NOT_ANNOUNCED));
        $this->assertNull(PatientFlagsViewCard::errorMessage(''));
        $this->assertNull(PatientFlagsViewCard::errorMessage('<script>'));
    }

    /**
     * @param array<string, string> $query
     */
    private static function card(FakePatientFlagService $service, array $query): PatientFlagsViewCard
    {
        return new PatientFlagsViewCard(5, $service, true, '/openemr/interface/super/patient_flags.php', 'token', Request::create('/', 'GET', $query)->query, false, new EventDispatcher());
    }
}
