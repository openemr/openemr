<?php

/**
 * The EOB invoice and patient note pages take EOB data entry at write, as the EOB search page that
 * links to them does. Without it they show nothing of the patient and save nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class EobPostingPermissionTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const INVOICE = '/interface/billing/sl_eob_invoice.php';
    private const PATIENT_NOTE = '/interface/billing/sl_eob_patient_note.php';
    private const EOB = 'EOB Data Entry';
    private const FINANCIAL_REPORTS = 'Financial Reporting - my encounters';

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Saves a billing note through one of the pages, as its form does.
     *
     * @param array<string, string> $query
     */
    private function saveNote(Client $http, string $token, string $page, array $query, string $note): ResponseInterface
    {
        $fields = $page === self::INVOICE
            ? ['form_save' => '', 'form_cancel' => '', 'isLastClosed' => '', 'enc_billing_note' => $note]
            : ['form_save' => '1', 'form_note' => $note];
        return $http->post($this->baseUrl . $page, [
            'query' => $query,
            'form_params' => $fields + ['csrf_token_form' => $token],
        ]);
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function permissions(): array
    {
        return [
            'invoice, no EOB permission' => [self::INVOICE, 'write', self::FINANCIAL_REPORTS, false],
            'invoice, EOB at view' => [self::INVOICE, 'view', self::EOB, false],
            'invoice, EOB at write' => [self::INVOICE, 'write', self::EOB, true],
            'patient note, no EOB permission' => [self::PATIENT_NOTE, 'write', self::FINANCIAL_REPORTS, false],
            'patient note, EOB at view' => [self::PATIENT_NOTE, 'view', self::EOB, false],
            'patient note, EOB at write' => [self::PATIENT_NOTE, 'write', self::EOB, true],
        ];
    }

    #[Test]
    #[DataProvider('permissions')]
    public function readingAndSavingTakeEobAtWrite(
        string $page,
        string $returnValue,
        string $permission,
        bool $allowed,
    ): void {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $adminToken);
        $encounter = $this->addEncounter($admin, $adminToken, 'normal');
        $query = $page === self::INVOICE
            ? ['id' => $this->encounterFormId($admin, $adminToken, $pid, $encounter)]
            : ['patient_id' => $pid];
        $original = 'Original ' . self::letters();
        $this->saveNote($admin, $adminToken, $page, $query, $original);
        $this->assertShows($admin->get($this->baseUrl . $page, ['query' => $query]), $original, 'note as saved by admin');

        $username = $this->addUserHolding($admin, $adminToken, $returnValue, [$permission]);
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $read = $http->get($this->baseUrl . $page, ['query' => $query]);
        $changed = 'Changed ' . self::letters();
        $save = $this->saveNote($http, $token, $page, $query, $changed);

        if ($allowed) {
            $this->assertShows($read, $original, 'read');
        } else {
            $this->assertRefused($read, 403, $original, 'read');
            $this->assertSame(403, $save->getStatusCode(), 'save');
        }
        $this->assertShows(
            $admin->get($this->baseUrl . $page, ['query' => $query]),
            $allowed ? $changed : $original,
            'note after the save',
        );
    }
}
