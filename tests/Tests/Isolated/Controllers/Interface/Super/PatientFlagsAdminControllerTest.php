<?php

/**
 * Isolated tests for the Patient Flags admin screen's controller: which service calls a
 * submitted form turns into, and what the page shows. The service is an in-memory fake.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Super;

use OpenEMR\Controllers\Interface\Super\PatientFlagsAdminController;
use OpenEMR\Controllers\Interface\Super\PatientFlagsAdminEntryPoint;
use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Services\PatientFlags\FlagChangeRefusal;
use OpenEMR\Services\PatientFlags\FlagChangeRefusedException;
use OpenEMR\Services\PatientFlags\FlagOptionDraft;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
final class PatientFlagsAdminControllerTest extends TestCase
{
    private FakePatientFlagDefinitionService $service;

    private PatientFlagsAdminController $controller;

    protected function setUp(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf_private_key', 'patient-flags-test-key');

        $this->service = new FakePatientFlagDefinitionService();
        $this->controller = new PatientFlagsAdminController(
            $this->service,
            new Environment(new ArrayLoader()),
            $session,
            new NullLogger(),
            ['Patients' => ['patients|med' => 'Medical/History']],
            true,
        );
    }

    #[Test]
    public function aNewFlagStartsWithTheChosenAnswers(): void
    {
        $location = $this->controller->applyChange('save_definition', self::post([
            'title' => 'Flu Vaccine',
            'abbreviation' => 'FLU',
            'show_in_header' => '1',
            'valid_for_days' => '365',
            'preset' => 'yes_no_unknown',
        ]));

        $this->assertSame('patient_flags.php?saved=1#flag-1', $location);
        [$draft, $options] = $this->service->created[0];
        $this->assertSame('Flu Vaccine', $draft->title);
        $this->assertTrue($draft->showInHeader);
        $this->assertSame(365, $draft->validForDays);
        $this->assertSame(['Yes', 'No', 'Unknown'], array_map(static fn(FlagOptionDraft $o): string => $o->title, $options));
        $this->assertSame(['373066001', '373067005', '261665006'], array_map(static fn(FlagOptionDraft $o): ?string => $o->code, $options));
        $this->assertTrue($options[0]->showsBadge);
        $this->assertSame(BadgeStyle::Warning, $options[0]->badgeStyle);
    }

    #[Test]
    public function aNewFlagCanStartWithNoAnswers(): void
    {
        $this->controller->applyChange('save_definition', self::post(['title' => 'Need Table', 'abbreviation' => 'TBL', 'preset' => 'none']));

        $this->assertSame([], $this->service->created[0][1]);
    }

    #[Test]
    public function savingAnExistingFlagUpdatesIt(): void
    {
        $location = $this->controller->applyChange('save_definition', self::post([
            'definition_id' => '7',
            'title' => 'Controlled substance',
            'abbreviation' => 'CS',
            'seq' => '',
        ]));

        $this->assertSame('patient_flags.php?saved=1#flag-7', $location);
        $this->assertSame([], $this->service->created);
        $this->assertSame(7, $this->service->updated[0][0]->value);
        $this->assertSame(0, $this->service->updated[0][1]->seq, 'a blank order is 0');
    }

    #[Test]
    public function wordsWhereANumberBelongsAreRefused(): void
    {
        $this->assertRefused(
            FlagChangeRefusal::ValidForDaysInvalid,
            fn(): string => $this->controller->applyChange('save_definition', self::post(['title' => 'X', 'abbreviation' => 'X', 'valid_for_days' => 'a year']))
        );
        $this->assertRefused(
            FlagChangeRefusal::SeqInvalid,
            fn(): string => $this->controller->applyChange('save_option', self::post(['definition_id' => '1', 'title' => 'Yes', 'seq' => 'first']))
        );
    }

    #[Test]
    public function anAnswerIsAddedOrUpdatedOnItsFlag(): void
    {
        $this->controller->applyChange('save_option', self::post([
            'definition_id' => '3',
            'title' => 'Yes',
            'shows_badge' => '1',
            'badge_style' => 'danger',
            'action_text' => 'Check the PDMP',
        ]));
        $location = $this->controller->applyChange('save_option', self::post([
            'definition_id' => '3',
            'option_id' => '9',
            'title' => 'No',
            'badge_style' => 'not-a-color',
        ]));

        $this->assertSame('patient_flags.php?saved=1#flag-3', $location);
        $this->assertSame(3, $this->service->addedOptions[0][0]->value);
        $this->assertSame(BadgeStyle::Danger, $this->service->addedOptions[0][1]->badgeStyle);
        $this->assertSame(9, $this->service->updatedOptions[0][0]->value);
        $this->assertNull($this->service->updatedOptions[0][1]->badgeStyle);
    }

    #[Test]
    public function retireAndDeleteNeedAnId(): void
    {
        $this->assertRefused(
            FlagChangeRefusal::DefinitionNotFound,
            fn(): string => $this->controller->applyChange('delete_definition', self::post([]))
        );
        $this->assertRefused(
            FlagChangeRefusal::OptionNotFound,
            fn(): string => $this->controller->applyChange('set_option_active', self::post(['definition_id' => '2', 'active' => '0']))
        );

        $this->controller->applyChange('set_definition_active', self::post(['definition_id' => '2', 'active' => '0']));
        $this->assertSame([[2, false]], $this->service->activeChanges);
    }

    #[Test]
    public function anUnknownActionChangesNothing(): void
    {
        $this->assertSame('patient_flags.php', $this->controller->applyChange('drop_tables', self::post([])));
        $this->assertSame([], $this->service->created);
    }

    #[Test]
    public function theListShowsEachFlagsBadgeAnswersAndUse(): void
    {
        $view = $this->controller->buildView(Request::create('/', 'GET', ['def' => '1'])->query, null, null, null);

        $this->assertIsArray($view['definitions']);
        $this->assertSame([
            'id' => 1,
            'title' => 'Controlled substance',
            'abbreviation' => 'CS',
            'badgeStyle' => 'danger',
            'answers' => [
                ['id' => 1, 'title' => 'Yes', 'active' => true, 'editing' => false],
                ['id' => 2, 'title' => 'No', 'active' => true, 'editing' => false],
                ['id' => 3, 'title' => 'Maybe', 'active' => false, 'editing' => false],
            ],
            'showInHeader' => true,
            'patients' => 4,
            'active' => true,
            'inUse' => true,
            'selected' => true,
        ], $view['definitions'][0]);
        $this->assertIsArray($view['definitionForm']);
        $this->assertSame('Controlled substance', $view['definitionForm']['title']);
        $this->assertNull($view['optionForm'], 'the flag opens without any of its answers');
    }

    #[Test]
    public function aViewOnlyUserGetsTheListWithNoEditors(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf_private_key', 'patient-flags-test-key');
        $readOnly = new PatientFlagsAdminController(
            $this->service,
            new Environment(new ArrayLoader()),
            $session,
            new NullLogger(),
            ['Patients' => ['patients|med' => 'Medical/History']],
            false,
        );

        foreach ([['def' => '1'], ['def' => '1', 'option' => '2'], ['def' => '1', 'option' => 'new'], ['def' => 'new']] as $params) {
            $view = $readOnly->buildView(Request::create('/', 'GET', $params)->query, null, null, null);
            $this->assertFalse($view['canWrite']);
            $this->assertNull($view['definitionForm'], 'no flag editor for ' . http_build_query($params));
            $this->assertNull($view['optionForm'], 'no answer editor for ' . http_build_query($params));
            $this->assertIsArray($view['definitions']);
            $this->assertCount(1, $view['definitions'], 'the list still shows');
        }
    }

    #[Test]
    public function anAnswerOpensOnItsOwnWithoutTheFlagsSettings(): void
    {
        $view = $this->controller->buildView(Request::create('/', 'GET', ['def' => '1', 'option' => '3'])->query, null, null, null);

        $this->assertNull($view['definitionForm']);
        $this->assertIsArray($view['optionForm']);
        $this->assertSame('Maybe', $view['optionForm']['title']);
        $this->assertSame(['id' => 3, 'active' => false, 'inUse' => false], $view['editingAnswer']);
        $this->assertIsArray($view['definitions']);
        $this->assertIsArray($view['definitions'][0]);
        $this->assertIsArray($view['definitions'][0]['answers']);
        $this->assertSame(['id' => 3, 'title' => 'Maybe', 'active' => false, 'editing' => true], $view['definitions'][0]['answers'][2]);

        $new = $this->controller->buildView(Request::create('/', 'GET', ['def' => '1', 'option' => 'new'])->query, null, null, null);
        $this->assertNull($new['definitionForm']);
        $this->assertIsArray($new['optionForm']);
        $this->assertSame('', $new['optionForm']['title']);
        $this->assertNull($new['editingAnswer']);
    }

    #[Test]
    public function aRefusedFormKeepsWhatWasTyped(): void
    {
        $view = $this->controller->buildView(
            Request::create('/', 'GET', ['def' => 'new'])->query,
            self::post(['title' => '', 'abbreviation' => 'NEW', 'valid_for_days' => 'soon', 'preset' => 'none']),
            'save_definition',
            'Enter a name.'
        );

        $this->assertTrue($view['isNew']);
        $this->assertIsArray($view['definitionForm']);
        $this->assertSame('NEW', $view['definitionForm']['abbreviation']);
        $this->assertSame('soon', $view['definitionForm']['validForDays']);
        $this->assertSame('none', $view['definitionForm']['preset']);
        $this->assertSame('Enter a name.', $view['error']);
    }

    #[Test]
    public function anAccessRestrictionMustBeOneOfTheChoices(): void
    {
        $this->assertRefused(
            FlagChangeRefusal::AccessControlInvalid,
            fn(): string => $this->controller->applyChange('save_definition', self::post(['title' => 'X', 'abbreviation' => 'X', 'aco_spec' => 'admin|super']))
        );
        $this->assertRefused(
            FlagChangeRefusal::AccessControlInvalid,
            fn(): string => $this->controller->applyChange('save_definition', self::post(['definition_id' => '1', 'title' => 'X', 'abbreviation' => 'X', 'aco_spec' => 'admin|super']))
        );

        $this->controller->applyChange('save_definition', self::post(['title' => 'X', 'abbreviation' => 'X', 'aco_spec' => 'patients|med']));
        $this->assertSame('patients|med', $this->service->created[0][0]->acoSpec);
    }

    #[Test]
    public function aStoredRestrictionThatIsNoLongerAChoiceIsKeptAndOffered(): void
    {
        $this->service->storedAcoSpec = 'sensitivities|gone';

        $view = $this->controller->buildView(Request::create('/', 'GET', ['def' => '1'])->query, null, null, null);
        $this->assertSame('sensitivities|gone', $view['unavailableAcoSpec']);
        $this->assertIsArray($view['definitionForm']);
        $this->assertSame('sensitivities|gone', $view['definitionForm']['acoSpec']);

        $this->controller->applyChange('save_definition', self::post([
            'definition_id' => '1',
            'title' => 'Renamed',
            'abbreviation' => 'CS',
            'aco_spec' => 'sensitivities|gone',
        ]));
        $this->assertSame('sensitivities|gone', $this->service->updated[0][1]->acoSpec);
    }

    #[Test]
    public function accessChoicesAreGroupedBySection(): void
    {
        $this->assertSame(
            ['Patients' => ['patients|med' => 'Medical/History', 'patients|demo' => 'Demographics']],
            PatientFlagsAdminEntryPoint::accessChoices([
                'Patients' => [
                    5 => ['name' => 'Medical/History', 'value' => 'patients|med'],
                    6 => ['name' => 'Demographics', 'value' => 'patients|demo'],
                    7 => ['name' => 'Broken'],
                ],
                3 => 'not a section',
            ])
        );
    }

    #[Test]
    public function accessChoicesLeaveOutObjectsAFlagCannotBeSavedWith(): void
    {
        $this->assertSame(
            ['Modules' => ['mod_x|reports' => 'Reports']],
            PatientFlagsAdminEntryPoint::accessChoices([
                'Modules' => [
                    1 => ['name' => 'Reports', 'value' => 'mod_x|reports'],
                    2 => ['name' => 'Hyphenated', 'value' => 'mod-y|reports'],
                    3 => ['name' => 'No section', 'value' => 'reports'],
                ],
            ])
        );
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

    /**
     * @param array<string, string> $values
     * @return InputBag<string>
     */
    private static function post(array $values): InputBag
    {
        return Request::create('/', 'POST', $values)->request;
    }
}
