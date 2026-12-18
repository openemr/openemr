<?php

/**
 * Isolated tests for the patient bar's flag badges.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs;

use OpenEMR\Services\PatientFlags\BadgeStyle;
use OpenEMR\Tabs\PatientFlagBadgesEndpoint;
use OpenEMR\Tests\Isolated\Services\PatientFlags\FakePatientFlagService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

#[Group('isolated')]
final class PatientFlagBadgesEndpointTest extends TestCase
{
    #[Test]
    public function onlyAnswersThatShowABadgeInTheHeaderAreListed(): void
    {
        $service = new FakePatientFlagService();
        $service->statuses = [
            FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), 'Yes'),
            FakePatientFlagService::status(FakePatientFlagService::definition(2, 'Fall risk', style: BadgeStyle::Warning), 'No'),
            FakePatientFlagService::status(FakePatientFlagService::definition(3, 'Interpreter', showInHeader: false), 'Yes'),
            FakePatientFlagService::status(FakePatientFlagService::definition(4, 'Wheelchair', style: BadgeStyle::Info), 'Yes'),
            FakePatientFlagService::status(FakePatientFlagService::definition(5, 'Flu Vaccine'), null),
        ];
        $endpoint = new PatientFlagBadgesEndpoint($service, static fn(string $text): string => '[' . $text . ']');

        $this->assertSame(
            [
                ['label' => 'CO', 'style' => 'danger', 'title' => "[Controlled substance]: [Yes]\nCheck it"],
                ['label' => 'WH', 'style' => 'info', 'title' => "[Wheelchair]: [Yes]\nCheck it"],
            ],
            $endpoint->badges(5)
        );
    }

    #[Test]
    public function theResponseIsJsonAndAMalformedPidGetsNoBadges(): void
    {
        $service = new FakePatientFlagService();
        $service->statuses = [FakePatientFlagService::status(FakePatientFlagService::definition(1, 'Controlled substance'), 'Yes')];
        $endpoint = new PatientFlagBadgesEndpoint($service, static fn(string $text): string => $text);

        $this->assertSame('{"badges":[]}', $endpoint->respond('5 OR 1=1')->getContent());
        $ok = $endpoint->respond('5');
        $this->assertSame(Response::HTTP_OK, $ok->getStatusCode());
        $this->assertStringContainsString('"label":"CO"', (string) $ok->getContent());
    }
}
