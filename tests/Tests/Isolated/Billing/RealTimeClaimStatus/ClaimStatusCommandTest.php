<?php

/**
 * Isolated tests for the billing:claim-status console command
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\RealTimeClaimStatus;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusClient;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusInquiry;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPartner;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusPerson;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusTarget;
use OpenEMR\Common\Command\ClaimStatusCommand;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ClaimStatusCommandTest extends TestCase
{
    private MockHandler $responses;

    /** @var list<array{int, ?int}> encounter and payer level of each lookup */
    private array $lookups = [];

    private ?ClaimStatusException $lookupFailure = null;

    private function tester(): CommandTester
    {
        $this->responses = new MockHandler();
        $client = new ClaimStatusClient(new Client(['handler' => HandlerStack::create($this->responses)]));

        $test = $this;
        $repository = new readonly class ($this->createStub(CryptoInterface::class), $test) extends ClaimStatusRepository {
            public function __construct(CryptoInterface $crypto, private ClaimStatusCommandTest $test)
            {
                parent::__construct($crypto);
            }

            public function forEncounter(int $encounterId, ?int $payerLevel = null): ClaimStatusTarget
            {
                return $this->test->lookup($encounterId, $payerLevel);
            }
        };

        return new CommandTester(new ClaimStatusCommand($repository, $client));
    }

    /**
     * @internal called by the repository stub
     */
    public function lookup(int $encounterId, ?int $payerLevel): ClaimStatusTarget
    {
        $this->lookups[] = [$encounterId, $payerLevel];
        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }
        return new ClaimStatusTarget(
            new ClaimStatusPartner('https://api.example.com/token', 'https://api.example.com/claimstatus', 'id', 'secret'),
            new ClaimStatusInquiry(
                controlNumber: '000000101',
                tradingPartnerServiceId: 'BCVTC',
                providerOrganizationName: 'Example Clinic',
                providerTaxId: '123456789',
                providerNpi: '1234567893',
                memberId: 'W123456789',
                groupNumber: null,
                subscriber: new ClaimStatusPerson('Jane', 'Doe', new \DateTimeImmutable('1960-02-29'), 'F'),
                dependent: null,
                dateOfService: new \DateTimeImmutable('2026-11-03'),
                trackingNumber: '000000102',
            ),
            'Example Blue',
            1,
        );
    }

    /**
     * @param array<mixed> $body
     */
    private function queue(int $status, array $body): void
    {
        $this->responses->append(new Response(200, [], Json::encode(['access_token' => 'tok'])));
        $this->responses->append(new Response($status, [], Json::encode($body)));
    }

    public function testPaidClaimIsShownAsATable(): void
    {
        $tester = $this->tester();
        $this->queue(200, ['claims' => [['claimStatus' => [
            'statusCategoryCode' => 'F1',
            'statusCategoryCodeValue' => 'Finalized/Payment',
            'statusCode' => '65',
            'amountPaid' => '98.50',
            'checkNumber' => 'EFT123',
        ]]]]);

        $exitCode = $tester->execute(['encounter' => '42']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([[42, null]], $this->lookups);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Encounter 42, primary payer Example Blue, date of service 2026-11-03, tracking number 000000102', $display);
        self::assertStringContainsString('F1 Finalized/Payment', $display);
        self::assertStringContainsString('EFT123', $display);
    }

    public function testJsonOptionPrintsTheWholeResponse(): void
    {
        $tester = $this->tester();
        $this->queue(200, ['claims' => [], 'payer' => ['name' => 'Example Blue']]);

        $exitCode = $tester->execute(['encounter' => '42', '--json' => true, '--payer-level' => '2']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([[42, 2]], $this->lookups);
        self::assertSame(['claims' => [], 'payer' => ['name' => 'Example Blue']], Json::decode($tester->getDisplay()));
    }

    public function testPayerErrorsFailTheCommand(): void
    {
        $tester = $this->tester();
        $this->queue(400, ['errors' => [['code' => '72', 'description' => 'Invalid Subscriber ID']]]);

        self::assertSame(Command::FAILURE, $tester->execute(['encounter' => '42']));
        self::assertStringContainsString('72 - Invalid Subscriber ID', $tester->getDisplay());
    }

    public function testResponseWithNoStatusPointsToJson(): void
    {
        $tester = $this->tester();
        $this->queue(500, ['message' => 'upstream timeout']);

        self::assertSame(Command::FAILURE, $tester->execute(['encounter' => '42']));
        self::assertStringContainsString('HTTP 500 with no claim status; rerun with --json', $tester->getDisplay());
    }

    public function testLookupFailureIsShown(): void
    {
        $tester = $this->tester();
        $this->lookupFailure = new ClaimStatusException('Encounter 42 was not found');

        self::assertSame(Command::FAILURE, $tester->execute(['encounter' => '42']));
        self::assertStringContainsString('Encounter 42 was not found', $tester->getDisplay());
    }

    public function testEncounterMustBeANumber(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['encounter' => '42x']));
        self::assertSame([], $this->lookups);
    }

    public function testPayerLevelMustBeOneToThree(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['encounter' => '42', '--payer-level' => '4']));
        self::assertStringContainsString('The payer level must be 1, 2 or 3.', $tester->getDisplay());
        self::assertSame([], $this->lookups);
    }
}
