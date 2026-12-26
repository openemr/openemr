<?php

/**
 * PatientTransactionService Integration Tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Lavoy <david@p.industries>
 * @copyright Copyright (c) 2026 P Industries
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientTransactionService;
use OpenEMR\Services\ReferralFormLoaded;
use OpenEMR\Services\ReferralTaskService;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PatientTransactionServiceTest extends TestCase
{
    private const TEST_PID = 9876502;

    private PatientTransactionService $service;

    private SessionInterface $session;

    protected function setUp(): void
    {
        $this->service = new PatientTransactionService();
        $this->session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->session->set('authUser', 'admin');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE `lbt_data` FROM `lbt_data` JOIN `transactions` ON `transactions`.`id` = `lbt_data`.`form_id` WHERE `transactions`.`pid` = ?",
            [self::TEST_PID]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM `transactions` WHERE `pid` = ?", [self::TEST_PID]);
        $this->session->clear();
    }

    #[Test]
    public function insertSavesTheReferralForm(): void
    {
        $result = $this->service->insert(self::TEST_PID, [
            'type' => 'LBTref',
            'groupname' => 'Default',
            'body' => 'test-fixture referral body',
            'referralDate' => '2026-01-15',
            'referDiagnosis' => 'ICD10:E11.9',
            'referByNpi' => '',
            'referToNpi' => '',
            'riskLevel' => 'Low',
            'includeVitals' => '1',
            'authorization' => '',
            'visits' => '',
            'validFrom' => '',
            'validThrough' => '',
        ]);

        $this->assertIsArray($result);
        $this->assertIsNumeric($result['id']);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame($result['id'], $result['form_id']);

        $body = QueryUtils::fetchSingleValue(
            "SELECT `field_value` FROM `lbt_data` WHERE `form_id` = ? AND `field_id` = 'body'",
            'field_value',
            [$result['id']]
        );
        $this->assertSame('test-fixture referral body', $body);
    }

    /**
     * A saved referral goes to the referral Task service the service was given, with the user of
     * the session it was given (#14710).
     */
    #[Test]
    public function aSavedReferralGoesToItsReferralTaskService(): void
    {
        $tasks = new class (new UserService()) extends ReferralTaskService {
            /** @var list<array{int, ?int}> */
            public array $calls = [];

            public function afterSave(int $transactionId, ?int $userId, ?ReferralFormLoaded $loaded = null): ?string
            {
                $this->calls[] = [$transactionId, $userId];
                return null;
            }
        };
        $service = new PatientTransactionService($tasks);
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', 7);
        $service->setSession($session);
        $referral = [
            'type' => 'LBTref', 'groupname' => 'Default', 'body' => 'test-fixture referral body', 'referralDate' => '2026-01-15',
            'referDiagnosis' => '', 'referByNpi' => '', 'referToNpi' => '', 'riskLevel' => 'Low', 'includeVitals' => '0',
            'authorization' => '', 'visits' => '', 'validFrom' => '', 'validThrough' => '',
        ];

        $saved = $service->insert(self::TEST_PID, $referral);
        $this->assertIsArray($saved);
        $this->assertIsNumeric($saved['id']);
        $service->update($saved['id'], $referral);

        $this->assertSame([[(int)$saved['id'], 7], [(int)$saved['id'], 7]], $tasks->calls, 'once when saved, once when updated');
    }
}
