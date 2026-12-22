<?php

/**
 * Isolated tests for BillingManagerLink
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use DomainException;
use OpenEMR\Billing\BillingManagerLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillingManagerLinkTest extends TestCase
{
    public function testForEncounterOpensTheBillingManagerOnThatEncounterAlone(): void
    {
        $link = BillingManagerLink::forEncounter(4217, 'Encounter');

        [$script, $queryString] = explode('?', $link, 2);
        self::assertSame('billing/billing_report.php', $script);
        parse_str($queryString, $query);
        self::assertSame([
            // Any "mode" stops the Billing Manager adding today's date and Unbilled.
            'mode' => 'encounter',
            // The form BillingReport::generateTheQueryPart() matches an encounter filter on.
            'final_this_page_criteria' => ['form_encounter.encounter|=|4217'],
            'final_this_page_criteria_text' => ['Encounter = 4217'],
            // Fills the Encounter box of the criteria form.
            'text_master_form_encounter_encounter' => '4217',
        ], $query);
    }

    public function testTheCriterionLabelIsTheCallersTranslation(): void
    {
        parse_str(explode('?', BillingManagerLink::forEncounter(9, 'Consulta & visita'), 2)[1], $query);

        self::assertSame(['Consulta & visita = 9'], $query['final_this_page_criteria_text'] ?? null);
    }

    #[DataProvider('invalidEncounterProvider')]
    public function testForEncounterRefusesANumberThatIsNoEncounter(int $encounter): void
    {
        $this->expectException(DomainException::class);

        BillingManagerLink::forEncounter($encounter, 'Encounter');
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidEncounterProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-3],
        ];
    }
}
