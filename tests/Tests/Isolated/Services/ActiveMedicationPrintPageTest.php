<?php

/**
 * Isolated unit tests for ActiveMedicationPrintPage gating, script output, and row normalization.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\ActiveMedicationListService;
use OpenEMR\Services\ActiveMedicationPrintPage;
use PHPUnit\Framework\TestCase;

final class ActiveMedicationPrintPageTest extends TestCase
{
    public function testMayOpenWithRequiresAllPermissionsAndVisiblePrintFeature(): void
    {
        $allowAllCore = static fn (string $section, string $value): bool => true;
        $allowIssue = static fn (string $issue): bool => true;

        $this->assertTrue(ActiveMedicationPrintPage::mayOpenWith(0, $allowAllCore, $allowIssue));
        $this->assertFalse(ActiveMedicationPrintPage::mayOpenWith(1, $allowAllCore, $allowIssue));
        $this->assertFalse(ActiveMedicationPrintPage::mayOpenWith(
            0,
            static fn (string $section, string $value): bool => $section !== 'patients' || $value !== 'demo',
            $allowIssue,
        ));
        $this->assertFalse(ActiveMedicationPrintPage::mayOpenWith(
            0,
            static fn (string $section, string $value): bool => $section !== 'patients' || $value !== 'med',
            $allowIssue,
        ));
        $this->assertFalse(ActiveMedicationPrintPage::mayOpenWith(
            0,
            $allowAllCore,
            static fn (string $issue): bool => false,
        ));
    }

    public function testPrintScriptBindsAuthorizedPatientId(): void
    {
        $script = ActiveMedicationPrintPage::printScript('restoreSession();', 42);

        $this->assertStringContainsString('<script>', $script);
        $this->assertStringContainsString('restoreSession();', $script);
        $this->assertStringContainsString('window.printlog_pid = 42;', $script);
        $this->assertStringContainsString('printLogPrint(window);', $script);
    }

    public function testResponseIsNotStored(): void
    {
        $response = ActiveMedicationPrintPage::response('<p>list</p>');

        $this->assertSame('<p>list</p>', $response->getContent());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testNormalizePatientRowHandlesMissingAndMixedKeyRows(): void
    {
        $this->assertSame([], ActiveMedicationPrintPage::normalizePatientRow(false));
        $this->assertSame([], ActiveMedicationPrintPage::normalizePatientRow(null));
        $this->assertSame(
            ['title' => 'Ms', 'fname' => 'Ada', 'lname' => 'Lovelace'],
            ActiveMedicationPrintPage::normalizePatientRow([
                0 => 'ignored',
                'title' => 'Ms',
                'fname' => 'Ada',
                'lname' => 'Lovelace',
            ]),
        );
        $this->assertSame(
            'Ms Ada Lovelace',
            ActiveMedicationListService::patientName(ActiveMedicationPrintPage::normalizePatientRow([
                'title' => 'Ms',
                'fname' => 'Ada',
                'mname' => '',
                'lname' => 'Lovelace',
            ])),
        );
    }
}
