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
use OpenEMR\Services\PatientFlags\FlagDefinitionId;
use OpenEMR\Services\PatientFlags\PatientFlagHistoryEntry;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Tests\Isolated\Services\PatientFlags\FakePatientFlagService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
class PatientFlagsViewCardTest extends TestCase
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
            new PatientFlagHistoryEntry(new FlagDefinitionId(1), null, 'Yes', 'Signed', 'Pat Staff', new \DateTimeImmutable('2026-03-01 09:00:00'), 'staff'),
        ];

        $vars = self::card($service, ['flag_saved' => '1'])->getTemplateVariables();

        $this->assertSame(1, $vars['savedFlagId']);
        $this->assertNull($vars['error']);
        $this->assertTrue($vars['canSet']);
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
    public function everyErrorCodeHasAMessageAndUnknownOnesAreIgnored(): void
    {
        foreach (PatientFlagRefusal::cases() as $refusal) {
            $this->assertNotEmpty(PatientFlagsViewCard::errorMessage($refusal->name), $refusal->name);
        }
        $this->assertNotEmpty(PatientFlagsViewCard::errorMessage(PatientFlagsViewCard::ERROR_SAVE_FAILED));
        $this->assertNull(PatientFlagsViewCard::errorMessage(''));
        $this->assertNull(PatientFlagsViewCard::errorMessage('<script>'));
    }

    /**
     * @param array<string, string> $query
     */
    private static function card(FakePatientFlagService $service, array $query): PatientFlagsViewCard
    {
        return new PatientFlagsViewCard(5, $service, true, 'token', Request::create('/', 'GET', $query)->query, false, new EventDispatcher());
    }
}
