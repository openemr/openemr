<?php

/**
 * Isolated tests for ClaimStatusController: which encounter, payer level and patient it
 * checks, and what it hands the template when the check is made or fails.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Billing;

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
use OpenEMR\Common\Utils\Json;
use OpenEMR\Controllers\Interface\Billing\ClaimStatusController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[Group('isolated')]
final class ClaimStatusControllerTest extends TestCase
{
    private ClaimStatusRepository&MockObject $repository;
    private LoggerInterface&MockObject $logger;
    private MockHandler $responses;
    private Session $session;
    private ClaimStatusController $controller;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ClaimStatusRepository::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->responses = new MockHandler();

        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('csrf_private_key', 'controller-test-key');
        $this->session->set('pid', '15');

        $twig = new Environment(new ArrayLoader([
            ClaimStatusController::TEMPLATE => '{{ encounter }}|{{ target ? target.payerName : "" }}'
                . '|{{ statuses|map(s => s.categoryCode ~ "/" ~ s.statusCode)|join(",") }}|{{ errors|join(",") }}'
                . '|{{ httpStatus }}|{{ failure }}|{{ csrfToken is empty ? "" : "token" }}',
        ]));

        $this->controller = new ClaimStatusController(
            $this->repository,
            new ClaimStatusClient(new Client(['handler' => HandlerStack::create($this->responses)])),
            $twig,
            $this->session,
            $this->logger,
        );
    }

    private static function target(): ClaimStatusTarget
    {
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
            2,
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

    #[Test]
    public function checksTheEncounterOfTheCurrentPatient(): void
    {
        $this->repository->expects(self::once())->method('forEncounter')->with(42, null, 15)->willReturn(self::target());
        $this->queue(200, ['claims' => [['claimStatus' => ['statusCategoryCode' => 'F1', 'statusCode' => '65']]]]);

        $response = $this->controller->show(Request::create('/', 'GET', ['encounter' => '42']));

        self::assertSame('42|Example Blue|F1/65||200||token', $response->getContent());
        self::assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
    }

    #[Test]
    public function asksThePayerLevelChosen(): void
    {
        $this->repository->expects(self::once())->method('forEncounter')->with(42, 3, 15)->willReturn(self::target());
        $this->queue(400, ['errors' => [['code' => '72']]]);

        $response = $this->controller->show(Request::create('/', 'GET', ['encounter' => '42', 'payer_level' => '3']));

        self::assertSame('42|Example Blue||72|400||token', $response->getContent());
    }

    #[Test]
    public function aLevelThePageDoesNotHaveAsksTheLevelBeingBilled(): void
    {
        $this->repository->expects(self::once())->method('forEncounter')->with(42, null, 15)->willReturn(self::target());
        $this->queue(200, ['claims' => []]);

        $this->controller->show(Request::create('/', 'GET', ['encounter' => '42', 'payer_level' => '4']));
    }

    #[Test]
    public function aFailedCheckIsShownAndLogged(): void
    {
        $failure = new ClaimStatusException('The policy number is missing');
        $this->repository->method('forEncounter')->willThrowException($failure);
        $this->logger->expects(self::once())
            ->method('warning')
            ->with('Claim status check failed', ['encounter' => 42, 'exception' => $failure]);

        $response = $this->controller->show(Request::create('/', 'GET', ['encounter' => '42']));

        self::assertSame('42||||0|The policy number is missing|token', $response->getContent());
    }

    #[Test]
    public function anEncounterThatIsNotANumberIsNotChecked(): void
    {
        $this->repository->expects(self::never())->method('forEncounter');

        $response = $this->controller->show(Request::create('/', 'GET', ['encounter' => '42 OR 1']));

        self::assertSame('0||||0|Choose an encounter of the current patient|token', $response->getContent());
    }

    #[Test]
    public function withNoPatientChosenNothingIsChecked(): void
    {
        $this->session->remove('pid');
        $this->repository->expects(self::never())->method('forEncounter');

        $response = $this->controller->show(Request::create('/', 'GET', ['encounter' => '42']));

        self::assertSame('42||||0|Choose an encounter of the current patient|token', $response->getContent());
    }
}
