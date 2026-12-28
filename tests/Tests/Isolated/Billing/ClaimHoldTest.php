<?php

/**
 * prepareClaims() leaves a denying 837P claim out of the batch when the hold is on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use League\Flysystem\FilesystemOperator;
use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingLogger;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\Claim;
use OpenEMR\Billing\FacilityZipDenial;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Storage\ManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

class ClaimHoldTest extends TestCase
{
    private const DENYING_ID = '10-20';

    private const KEPT_ID = '11-21';

    private const SECOND_SHORT_ID = '13-23';

    private const HOLD_SETTING = 'gbl_hold_claims_that_will_deny';

    private const TRANSLATION_SETTING = 'disable_translation';

    private ?SessionInterface $priorSession = null;

    private ?SessionStorageInterface $priorStorage = null;

    private bool $sessionReplaced = false;

    private bool $globalWasSet = false;

    private mixed $globalBefore = null;

    private bool $translationWasSet = false;

    private mixed $translationBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $globals = OEGlobalsBag::getInstance();
        $this->translationWasSet = $globals->has(self::TRANSLATION_SETTING);
        $this->translationBefore = $this->translationWasSet ? $globals->get(self::TRANSLATION_SETTING) : null;
        $globals->set(self::TRANSLATION_SETTING, true);
        $factory = SessionWrapperFactory::getInstance();
        if ($factory->isSessionActive()) {
            $this->priorSession = $factory->getActiveSession();
            $this->priorStorage = $factory->getActiveStorage();
        }
        $storage = new MockArraySessionStorage();
        $session = new Session($storage);
        $session->set('bn_x12', true);
        $factory->setActiveSession($session, $storage);
        $this->sessionReplaced = true;

        $globals = OEGlobalsBag::getInstance();
        // Keep the stored value. getBoolean() turns a saved '0' into false,
        // and tearDown would write that back.
        $this->globalWasSet = $globals->has(self::HOLD_SETTING);
        $this->globalBefore = $this->globalWasSet ? $globals->get(self::HOLD_SETTING) : false;
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->globalWasSet) {
            $globals->set(self::HOLD_SETTING, $this->globalBefore);
        } else {
            $globals->remove(self::HOLD_SETTING);
        }
        if ($this->sessionReplaced) {
            $factory = SessionWrapperFactory::getInstance();
            $sessionProperty = new \ReflectionProperty(SessionWrapperFactory::class, 'activeSession');
            $storageProperty = new \ReflectionProperty(SessionWrapperFactory::class, 'activeStorage');
            $sessionProperty->setValue($factory, $this->priorSession);
            $storageProperty->setValue($factory, $this->priorStorage);
        }
        if ($this->translationWasSet) {
            $globals->set(self::TRANSLATION_SETTING, $this->translationBefore);
        } else {
            $globals->remove(self::TRANSLATION_SETTING);
        }
        parent::tearDown();
    }

    public function testADenyingClaimIsSkippedWhenTheHoldIsOn(): void
    {
        $probe = $this->probe(true, ['bn_x12' => '1']);

        $claims = $probe->prepared(BillingProcessor::NORMAL);

        self::assertSame([self::KEPT_ID], $this->ids($claims));
        self::assertSame([self::heldLine()], $probe->screen());
        self::assertSame(self::heldLine() . "\n", $probe->log());
    }

    public function testADenyingClaimIsProcessedWhenTheHoldIsOff(): void
    {
        $probe = $this->probe(false, ['bn_x12' => '1']);

        $claims = $probe->prepared(BillingProcessor::NORMAL);

        self::assertSame([self::DENYING_ID, self::KEPT_ID], $this->ids($claims));
        self::assertSame([], $probe->screen());
    }

    public function testValidateOnlyNamesTheClaimByStillProcessingIt(): void
    {
        $probe = $this->probe(true, ['bn_x12' => '1']);

        $claims = $probe->prepared(BillingProcessor::VALIDATE_ONLY);

        self::assertSame([self::DENYING_ID, self::KEPT_ID], $this->ids($claims));
        self::assertSame([self::heldLine()], $probe->screen());
        self::assertSame(self::heldLine() . "\n", $probe->log());
    }

    public function testValidateOnlyNamesEachBillingZipForTheSamePartner(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, true);
        try {
            $probe = $this->probe(true, ['bn_x12' => '1'], '10101', self::SECOND_SHORT_ID);

            $claims = $probe->prepared(BillingProcessor::VALIDATE_ONLY);

            self::assertSame([self::DENYING_ID, self::SECOND_SHORT_ID], $this->ids($claims));
            self::assertSame([
                self::heldLine(),
                self::heldLineFor(self::SECOND_SHORT_ID),
            ], $probe->screen());
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    public function testAHeldClaimLogDropsALineBreakInTheId(): void
    {
        $probe = $this->probe(true, ['bn_x12' => '1'], '10101', "13-23\nforged");

        $probe->prepared(BillingProcessor::VALIDATE_ONLY);

        $screen = implode("\n", $probe->screen());
        $this->assertStringNotContainsString("13-23\n", $screen);
        $this->assertStringContainsString('13-23forged', $screen);
    }

    public function testAnInstitutionalBatchIsNotThisHold(): void
    {
        $probe = $this->probe(true, ['bn_ub04_x12' => '1']);

        $claims = $probe->prepared(BillingProcessor::NORMAL);

        self::assertSame([self::DENYING_ID, self::KEPT_ID], $this->ids($claims));
        self::assertSame([], $probe->screen());
    }


    public function testDirectGroupingRefusesPartnerGroupWhenFirstClaimIsHeld(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, true);
        try {
            OEGlobalsBag::getInstance()->set(self::HOLD_SETTING, true);
            $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
            $c2 = $this->billingClaimWithPartner('11-21', '11', '21', 3);
            $c3 = $this->billingClaimWithPartner('12-22', '12', '22', 3);
            $probe = $this->customProbe(
                ['bn_x12' => '1', 'claims' => [
                    '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '11-21' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '12-22' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                ]],
                ['10-20' => $c1, '11-21' => $c2, '12-22' => $c3],
                [
                    '10-20' => [$this->denial('10101')],
                    '11-21' => [$this->denial('123456789')],
                    '12-22' => [$this->denial('123456789')],
                ],
            );

            $claims = $probe->prepared(BillingProcessor::NORMAL);

            self::assertSame([], $this->ids($claims));
            self::assertCount(3, $probe->screen());
            self::assertStringContainsString('Claim held 10-20:', $probe->screen()[0]);
            self::assertStringContainsString('Claim held 11-21:', $probe->screen()[1]);
            self::assertStringContainsString('Claim held 12-22:', $probe->screen()[2]);
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    public function testALaterDirectClaimIsHeldOnItsOwnBillingZip(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, true);
        try {
            $globals->set(self::HOLD_SETTING, true);
            $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
            $c2 = $this->billingClaimWithPartner('11-21', '11', '21', 3);
            $probe = $this->customProbe(
                ['bn_x12' => '1', 'claims' => [
                    '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '11-21' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                ]],
                ['10-20' => $c1, '11-21' => $c2],
                [
                    '10-20' => [$this->denial('123456789')],
                    '11-21' => [$this->denial('10101')],
                ],
            );

            $claims = $probe->prepared(BillingProcessor::NORMAL);

            self::assertSame(['10-20'], $this->ids($claims));
            self::assertSame([self::heldLineFor('11-21')], $probe->screen());
            self::assertSame(self::heldLineFor('11-21') . "
", $probe->log());
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    public function testStandardBatchRefusedWhenHeldClaimSpansDifferentReceivers(): void
    {
        OEGlobalsBag::getInstance()->set(self::HOLD_SETTING, true);
        $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
        $c2 = $this->billingClaimWithPartner('11-21', '11', '21', 4);
        $c3 = $this->billingClaimWithPartner('12-22', '12', '22', 3);
        $probe = $this->customProbe(
            ['bn_x12' => '1', 'claims' => [
                '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                '11-21' => ['bill' => '1', 'partner' => 4, 'payer' => 'P2'],
                '12-22' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
            ]],
            ['10-20' => $c1, '11-21' => $c2, '12-22' => $c3],
            [
                '10-20' => [$this->denial('10101')],
                '11-21' => [$this->denial('123456789')],
                '12-22' => [$this->denial('123456789')],
            ],
        );

        $claims = $probe->prepared(BillingProcessor::NORMAL);

        self::assertSame([], $this->ids($claims));
        self::assertStringContainsString('different interchange receivers', implode("\n", $probe->screen()));
    }

    public function testClaimNotExecutedWhenFacilityZipMutatesBetweenPreflightAndProcess(): void
    {
        OEGlobalsBag::getInstance()->set(self::HOLD_SETTING, true);
        $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
        $probe = $this->customProbe(
            ['bn_x12' => '1', 'claims' => [
                '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
            ]],
            ['10-20' => $c1],
            [
                // Preflight sees a valid 9-digit ZIP; processClaims() re-check sees a short ZIP.
                '10-20' => [$this->denial('123456789'), $this->denial('10101')],
            ],
        );

        $claims = $probe->prepared(BillingProcessor::NORMAL);
        self::assertSame(['10-20'], $this->ids($claims));

        $executed = [];
        $task = new class ($executed) implements \OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface {
            /**
             * @param list<string> $executed
             */
            public function __construct(private array &$executed)
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function setup(array $context): void
            {
            }

            public function execute(BillingClaim $claim): void
            {
                $id = $claim->getId();
                $this->executed[] = is_string($id) ? $id : '';
            }

            /**
             * @param array<mixed> $context
             */
            public function complete(array $context): void
            {
            }

            public function getAction(): string
            {
                return BillingProcessor::NORMAL;
            }
        };

        $probe->runProcess($task, $claims);

        self::assertSame([], $executed);
        self::assertSame([self::heldLineFor('10-20')], $probe->screen());
    }

    public function testToctouDirectGroupingHoldsPartnerGroupWhenFirstClaimTurnsDenying(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, true);
        try {
            $globals->set(self::HOLD_SETTING, true);
            $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
            $c2 = $this->billingClaimWithPartner('11-21', '11', '21', 3);
            $probe = $this->customProbe(
                ['bn_x12' => '1', 'claims' => [
                    '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '11-21' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                ]],
                ['10-20' => $c1, '11-21' => $c2],
                [
                    '10-20' => [$this->denial('123456789'), $this->denial('10101')],
                    '11-21' => [$this->denial('123456789'), $this->denial('10101')],
                ],
            );

            $claims = $probe->prepared(BillingProcessor::NORMAL);
            self::assertSame(['10-20', '11-21'], $this->ids($claims));

            $executed = [];
            $task = $this->recordingTask($executed);
            $probe->runProcess($task, $claims);

            self::assertSame([], $executed);
            self::assertCount(2, $probe->screen());
            self::assertStringContainsString('Claim held 10-20:', $probe->screen()[0]);
            self::assertStringContainsString('Claim held 11-21:', $probe->screen()[1]);
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    public function testToctouMixedReceiverBatchProceedsWhenNextClaimHasSameReceiver(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, false);
        try {
            $globals->set(self::HOLD_SETTING, true);
            $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
            $c2 = $this->billingClaimWithPartner('10-21', '10', '21', 3);
            $c3 = $this->billingClaimWithPartner('11-22', '11', '22', 4);
            $probe = $this->customProbe(
                ['bn_x12' => '1', 'claims' => [
                    '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '10-21' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '11-22' => ['bill' => '1', 'partner' => 4, 'payer' => 'P2'],
                ]],
                ['10-20' => $c1, '10-21' => $c2, '11-22' => $c3],
                [
                    '10-20' => [$this->denial('123456789'), $this->denial('10101')],
                    '10-21' => [$this->denial('123456789'), $this->denial('123456789')],
                    '11-22' => [$this->denial('123456789'), $this->denial('123456789')],
                ],
            );

            $claims = $probe->prepared(BillingProcessor::NORMAL);
            self::assertSame(['10-20', '10-21', '11-22'], $this->ids($claims));

            $executed = [];
            $task = $this->recordingTask($executed);
            $probe->runProcess($task, $claims);

            self::assertSame(['10-21', '11-22'], $executed);
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    public function testToctouAllHeldSkipsComplete(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set(self::HOLD_SETTING, true);
        $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
        $probe = $this->customProbe(
            ['bn_x12' => '1', 'claims' => ['10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1']]],
            ['10-20' => $c1],
            ['10-20' => [$this->denial('123456789'), $this->denial('10101')]],
        );

        $claims = $probe->prepared(BillingProcessor::NORMAL);
        $completed = false;
        $task = new class ($completed) implements \OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface {
            public function __construct(private bool &$completed)
            {
            }

            /** @param array<mixed> $context */
            public function setup(array $context): void
            {
            }

            public function execute(BillingClaim $claim): void
            {
            }

            /** @param array<mixed> $context */
            public function complete(array $context): void
            {
                $this->completed = true;
            }
        };
        $probe->runProcess($task, $claims);

        self::assertFalse($completed);
    }

    public function testToctouMixedReceiverBatchAbortsWhenLeadingClaimTurnsDenying(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $key = 'gen_x12_based_on_ins_co';
        $had = $globals->has($key);
        $before = $had ? $globals->get($key) : null;
        $globals->set($key, false);
        try {
            $globals->set(self::HOLD_SETTING, true);
            $c1 = $this->billingClaimWithPartner('10-20', '10', '20', 3);
            $c2 = $this->billingClaimWithPartner('11-21', '11', '21', 4);
            $probe = $this->customProbe(
                ['bn_x12' => '1', 'claims' => [
                    '10-20' => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                    '11-21' => ['bill' => '1', 'partner' => 4, 'payer' => 'P2'],
                ]],
                ['10-20' => $c1, '11-21' => $c2],
                [
                    '10-20' => [$this->denial('123456789'), $this->denial('10101')],
                    '11-21' => [$this->denial('123456789'), $this->denial('123456789')],
                ],
            );

            $claims = $probe->prepared(BillingProcessor::NORMAL);
            self::assertSame(['10-20', '11-21'], $this->ids($claims));

            $executed = [];
            $task = $this->recordingTask($executed);
            $probe->runProcess($task, $claims);

            self::assertSame([], $executed);
            self::assertStringContainsString('Batch held:', implode("\n", $probe->screen()));
        } finally {
            if ($had) {
                $globals->set($key, $before);
            } else {
                $globals->remove($key);
            }
        }
    }

    /**
     * @param list<string> $executed
     */
    private function recordingTask(array &$executed): \OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface
    {
        return new class ($executed) implements \OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface {
            /**
             * @param list<string> $executed
             */
            public function __construct(private array &$executed)
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function setup(array $context): void
            {
            }

            public function execute(BillingClaim $claim): void
            {
                $id = $claim->getId();
                $this->executed[] = is_string($id) ? $id : '';
            }

            /**
             * @param array<mixed> $context
             */
            public function complete(array $context): void
            {
            }

            public function getAction(): string
            {
                return BillingProcessor::NORMAL;
            }
        };
    }

    private function billingClaimWithPartner(string $id, string $pid, string $encounter, int $partner): BillingClaim
    {
        $claim = $this->createStub(BillingClaim::class);
        $claim->method('getId')->willReturn($id);
        $claim->method('getPid')->willReturn($pid);
        $claim->method('getEncounter')->willReturn($encounter);
        $claim->method('getPartner')->willReturn($partner);

        return $claim;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, BillingClaim> $claimsById
     * @param array<string, list<FacilityZipDenial>> $denialQueues
     */
    private function customProbe(array $post, array $claimsById, array $denialQueues): PreparedClaimProbe
    {
        $files = $this->createStub(FilesystemOperator::class);
        $storage = $this->createStub(ManagerInterface::class);
        $storage->method('getStorage')->willReturn($files);
        $logger = new BillingLogger($storage, $this->createStub(CryptoInterface::class));

        return new class ($post, $claimsById, $denialQueues, $logger) extends BillingProcessor implements PreparedClaimProbe {
            /** @var array<string, int> */
            private array $readIndex = [];

            /**
             * @param array<string, mixed> $post
             * @param array<string, BillingClaim> $claimsById
             * @param array<string, list<FacilityZipDenial>> $denialQueues
             */
            public function __construct(
                array $post,
                private readonly array $claimsById,
                private readonly array $denialQueues,
                BillingLogger $logger,
            ) {
                parent::__construct($post, $logger);
            }

            /**
             * @return array<BillingClaim>
             */
            public function prepared(?string $action): array
            {
                return $this->prepareClaims($action);
            }

            /**
             * @param array<BillingClaim> $claims
             */
            public function runProcess(\OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface $task, array $claims): void
            {
                $this->processClaims($task, $claims);
            }

            protected function setAuditRequestPatientId(?int $pid): void
            {
            }

            /**
             * @return list<string>
             */
            public function screen(): array
            {
                $info = $this->logger->bill_info();
                if (!is_array($info)) {
                    return [];
                }
                $lines = [];
                foreach ($info as $line) {
                    if (is_string($line)) {
                        $lines[] = $line;
                    }
                }

                return $lines;
            }

            public function log(): string
            {
                $log = $this->logger->hlog();

                return is_string($log) ? $log : '';
            }

            /**
             * @param array<mixed, mixed> $partnerAndPayor
             */
            protected function makeBillingClaim(mixed $claimId, array $partnerAndPayor, mixed $action): BillingClaim
            {
                $key = is_string($claimId) ? $claimId : (is_int($claimId) ? sprintf('%d', $claimId) : '');
                return $this->claimsById[$key];
            }

            protected function zipDenialFor(BillingClaim $billingClaim): FacilityZipDenial
            {
                $id = $billingClaim->getId();
                $key = is_string($id) ? $id : (is_int($id) ? sprintf('%d', $id) : '');
                $idx = $this->readIndex[$key] ?? 0;
                $queue = $this->denialQueues[$key];
                $this->readIndex[$key] = $idx + 1;

                return $queue[min($idx, count($queue) - 1)];
            }
        };
    }

    private static function heldLine(): string
    {
        return self::heldLineFor(self::DENYING_ID);
    }

    private static function heldLineFor(string $claimId): string
    {
        return 'Claim held ' . $claimId . ': ' . FacilityZipDenial::BILLING_ZIP_LOG;
    }

    /**
     * @param array<string, mixed> $task
     */
    private function probe(
        bool $holdOn,
        array $task,
        string $secondZip = '123456789',
        string $secondId = self::KEPT_ID,
    ): PreparedClaimProbe {
        OEGlobalsBag::getInstance()->set(self::HOLD_SETTING, $holdOn);
        $denying = $this->billingClaim(self::DENYING_ID, '10', '20');
        $parts = explode('-', $secondId);
        $kept = $this->billingClaim($secondId, $parts[0], $parts[1] ?? '');
        $post = $task + [
            'claims' => [
                self::DENYING_ID => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                $secondId => ['bill' => '1', 'partner' => 3, 'payer' => 'P1'],
                '12-22' => ['partner' => 3, 'payer' => 'P1'],
            ],
        ];

        $files = $this->createStub(FilesystemOperator::class);
        $storage = $this->createStub(ManagerInterface::class);
        $storage->method('getStorage')->willReturn($files);
        $logger = new BillingLogger($storage, $this->createStub(CryptoInterface::class));

        return new class ($post, [
            self::DENYING_ID => $denying,
            $secondId => $kept,
        ], [
            self::DENYING_ID => $this->denial('10101'),
            $secondId => $this->denial($secondZip),
        ], $logger) extends BillingProcessor implements PreparedClaimProbe {
            /**
             * @param array<string, mixed> $post
             * @param array<string, BillingClaim> $claimsById
             * @param array<string, FacilityZipDenial> $denialsById
             */
            public function __construct(
                array $post,
                private readonly array $claimsById,
                private readonly array $denialsById,
                BillingLogger $logger,
            ) {
                parent::__construct($post, $logger);
            }

            /**
             * @return array<BillingClaim>
             */
            public function prepared(?string $action): array
            {
                return $this->prepareClaims($action);
            }

            /**
             * @param array<BillingClaim> $claims
             */
            public function runProcess(\OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface $task, array $claims): void
            {
                $this->processClaims($task, $claims);
            }

            /**
             * @return list<string>
             */
            public function screen(): array
            {
                $info = $this->logger->bill_info();
                if (!is_array($info)) {
                    return [];
                }
                $lines = [];
                foreach ($info as $line) {
                    if (is_string($line)) {
                        $lines[] = $line;
                    }
                }

                return $lines;
            }

            public function log(): string
            {
                $log = $this->logger->hlog();

                return is_string($log) ? $log : '';
            }

            /**
             * @param array<mixed, mixed> $partnerAndPayor
             */
            protected function makeBillingClaim(mixed $claimId, array $partnerAndPayor, mixed $action): BillingClaim
            {
                return $this->claimsById[self::claimKey($claimId)];
            }

            protected function zipDenialFor(BillingClaim $billingClaim): FacilityZipDenial
            {
                return $this->denialsById[self::claimKey($billingClaim->getId())];
            }

            private static function claimKey(mixed $claimId): string
            {
                if (is_int($claimId)) {
                    return sprintf('%d', $claimId);
                }
                if (is_string($claimId)) {
                    return $claimId;
                }

                return '';
            }
        };
    }

    private function billingClaim(string $id, string $pid, string $encounter): BillingClaim
    {
        $claim = $this->createStub(BillingClaim::class);
        $claim->method('getId')->willReturn($id);
        $claim->method('getPid')->willReturn($pid);
        $claim->method('getEncounter')->willReturn($encounter);
        $claim->method('getPartner')->willReturn(3);

        return $claim;
    }

    private function denial(string $billingZip): FacilityZipDenial
    {
        $claim = new class ($billingZip) extends Claim {
            public function __construct(private readonly string $billingZip)
            {
                $this->billing_facility = ['id' => 1];
                $this->facility = ['id' => 1];
            }

            public function billingFacilityCountry(): string
            {
                return 'US';
            }

            public function billingFacilityZip(): string
            {
                return $this->billingZip;
            }

            public function facilityCountry(): string
            {
                return 'US';
            }

            public function facilityZip(): string
            {
                return '123456789';
            }

            public function facilityPOS(): string
            {
                return '11';
            }
        };

        return FacilityZipDenial::forClaim($claim);
    }

    /**
     * @param array<BillingClaim> $claims
     * @return list<mixed>
     */
    private function ids(array $claims): array
    {
        $ids = [];
        foreach ($claims as $claim) {
            $ids[] = $claim->getId();
        }

        return $ids;
    }
}

interface PreparedClaimProbe
{
    /**
     * @return array<BillingClaim>
     */
    public function prepared(?string $action): array;

    /**
     * @param array<BillingClaim> $claims
     */
    public function runProcess(\OpenEMR\Billing\BillingProcessor\ProcessingTaskInterface $task, array $claims): void;

    /**
     * @return list<string>
     */
    public function screen(): array;

    public function log(): string;
}
