<?php

/**
 * This class is the billing processor.
 *
 * The billing processor takes the input from the UI's Billing Manager
 * screen, and converts the user input into an executable task object. That happens
 * in the buildProcessingTaskFromPost() method. The object that is returned is
 * an instance of ProcessingTaskInterface which is responsible for processing
 * all of the claims in the group of claims sent from the UI.
 *
 * There are many classes that implement this interface for different types of
 * processing and formatting of the submitted claims. For example TaskReopen simply
 * re-opens all of the claims, where GeneratorX12 creates multiple claim batch files.
 *
 * Each ProcessingTaskInterface implementation has three methods.
 *  - setup($context) called before claim loop to do any setup of the processing task
 *  - execute(BatchClaim $claim) called on each claim, where the task can add to a batch file, or whatever
 *  - complete($context) called after the claim loop to generate any output, or clean up
 *
 * This file is a refactoring of the original billing_process.php file which was
 * becoming increasingly cluttered and ridden with logic errors because of the complexity
 * of the looping and branching. This pattern allows each processing task to own it's
 * class and not be mixed with others.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Daniel Pflieger <daniel@growlingflea.com>
 * @author    Terry Hill <terry@lilysystems.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Daniel Pflieger <daniel@growlingflea.com>
 * @copyright Copyright (c) 2014-2020 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2016 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2017-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2018-2020 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor;

use OpenEMR\Billing\Claim;
use OpenEMR\Billing\FacilityZipDenial;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

class BillingProcessor
{
    /**
     * Our logger instance that we use and also pass down
     * to the processing tasks
     */
    protected BillingLogger $logger;

    /**
     * Whether each admitted claim already had its Direct billing-provider loop open
     * during preflight, keyed by spl_object_id($billingClaim).
     *
     * @var array<int, bool>
     */
    private array $preflightBillingLoopOpen = [];

    private ?string $preparedAction = null;

    private bool $preparedMixedReceivers = false;

    private ?string $preparedFirstReceiver = null;

    private bool $inProcessClaimsAuditScope = false;

    /**
     * The following constants are the options for processing tasks, which are the actions
     * applied to the checked claims on the billing manager screen
     */
    const VALIDATE_ONLY = 'validate-only';
    const VALIDATE_AND_CLEAR = 'validate-and-clear';
    const NORMAL = 'normal';

    /**
     * @param mixed $post Post from the billing manager form
     */
    public function __construct(
        protected $post,
        ?BillingLogger $logger = null,
    ) {
        $this->logger = $logger ?? new BillingLogger();
    }

    /**
     * This is the entry-point of claim-processing called in billing_process.php
     */
    public function execute()
    {
        // Use the user's input parameters to build the appropriate processing task
        $processing_task = $this->buildProcessingTaskFromPost($this->post);

        // Based on UI form input, get the claims we actually need to bill
        $claims = $this->prepareClaims($processing_task->getAction());

        // What task are we running, as directed by the user. Process the claims using
        // each Processing Task's execute method
        if (!empty($claims)) {
            $this->processClaims($processing_task, $claims);
        }

        // Return our logger instance so any non-claim-specific data
        // can be written to the screen like notification, alerts, status, etc.
        return $processing_task->getLogger();
    }

    /**
     * @return BillingClaim[]
     */
    protected function prepareClaims($processing_task_action): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $bn_x12 = $session->get('bn_x12') ?? '';
        $claims = [];
        $this->preflightBillingLoopOpen = [];
        $this->preparedAction = is_string($processing_task_action) ? $processing_task_action : null;
        $this->preparedMixedReceivers = false;
        // Direct writes the billing provider on the first claim of a partner only.
        $billingLoopOpen = [];
        // In Direct grouping, holding the first claim of a partner refuses the whole
        // partner group so a later claim cannot silently supply loop 2010AA for others.
        $heldPartnerGroups = [];
        $distinctReceivers = [];
        $firstSelectedReceiver = null;
        $anyClaimHeld = false;
        $holdActive = $this->holdEnabled();
        $directGrouping = $this->directGroupsByPartner();
        // Build the claims we actually want to process from the post
        // The form posts all claims whether they were selected or not, and we
        // just want the claims that were selected by the user, which have 'bill'
        // index set on their array
        foreach ($this->post['claims'] as $claimId => $partner_and_payor) {
            if (isset($partner_and_payor['bill'])) {
                // The format coming in from POST is like this:
                // [ pid-encounter => [ 'partner' => partnerId, 'payor' => 'p'.payorId ], ... ]
                // Since the format is cryptic, we use the BillingClaim constructor to parse that into meaningful
                // attributes
                if (!is_array($partner_and_payor)) {
                    continue;
                }
                $billingClaim = $this->makeBillingClaim($claimId, $partner_and_payor, $processing_task_action);
                // A claim without a valid patient ID can't be audited against its
                // patient, and isn't one the billing page lists, so don't process it.
                // The round trip through int rejects IDs beyond PHP_INT_MAX, which
                // the cast would otherwise turn into a different patient ID.
                $pid = $billingClaim->getPid();
                if (!ctype_digit($pid) || (string) (int) $pid !== $pid || (int) $pid < 1) {
                    $this->logger->printToScreen(xl('Skipped a claim with an invalid patient ID') . ': ' . $pid);
                    continue;
                }
                if (($billingClaim->getPartner() == -1) && $bn_x12) {
                    // If the x-12 partner is unassigned, don't process it.
                    $this->logger->printToScreen(xl("No X-12 partner assigned for claim " . $billingClaim->getId()));
                    continue;
                }
                $partnerKey = $billingClaim->getPartner();
                $partnerKey = is_int($partnerKey) || is_string($partnerKey) ? (string) $partnerKey : '';
                if ($holdActive && !$directGrouping) {
                    $receiverKey = $this->partnerReceiverKey($billingClaim);
                    $distinctReceivers[$receiverKey] = true;
                    $firstSelectedReceiver ??= $receiverKey;
                }
                if (
                    $holdActive
                    && $directGrouping
                    && $processing_task_action !== self::VALIDATE_ONLY
                    && ($heldPartnerGroups[$partnerKey] ?? false)
                ) {
                    $this->logHeldReason($billingClaim, xl('Partner group held because its first claim was held.'));
                    continue;
                }
                $partnerOpened = $directGrouping && ($billingLoopOpen[$partnerKey] ?? false);
                $preflightKey = spl_object_id($billingClaim);
                $denial = $holdActive ? $this->zipDenialFor($billingClaim) : null;
                $heldDenial = ($denial !== null && $denial->willDeny()) ? $denial : null;
                if ($heldDenial !== null) {
                    $anyClaimHeld = true;
                    $this->logHeldClaim($billingClaim, $heldDenial);
                    // Validate Only names the claim and still checks it.
                    // The claim is not in the generated file, so it does not
                    // open the billing provider loop for the next claim.
                    if ($processing_task_action !== self::VALIDATE_ONLY) {
                        if ($directGrouping && !($billingLoopOpen[$partnerKey] ?? false)) {
                            $heldPartnerGroups[$partnerKey] = true;
                        }
                        continue;
                    }
                } else {
                    if ($denial !== null) {
                        $this->preflightBillingLoopOpen[$preflightKey] = $partnerOpened;
                    }
                    if ($directGrouping) {
                        $billingLoopOpen[$partnerKey] = true;
                    }
                }

                $claims[] = $billingClaim;
            }
        }

        // Standard (non-Direct) 837P batches share the first remaining claim's
        // ISA/GS interchange receiver. If holding a claim in a mixed-receiver
        // selection would change which receiver leads the batch, refuse the run
        // before any claim is marked billed.
        $this->preparedMixedReceivers = $holdActive && !$directGrouping && count($distinctReceivers) > 1;
        $this->preparedFirstReceiver = $firstSelectedReceiver;
        if (
            $this->preparedMixedReceivers
            && $processing_task_action !== self::VALIDATE_ONLY
            && $anyClaimHeld
            && $claims !== []
            && $this->partnerReceiverKey($claims[0]) !== $firstSelectedReceiver
        ) {
            $message = xl('Batch held: selected claims span X12 partners with different interchange receivers and a claim was held.');
            $this->logger->printToScreen($message);
            $this->logger->appendToLog($message . "\n");
            return [];
        }

        return $claims;
    }

    /**
     * @param array<BillingClaim> $claims from prepareClaims()
     */
    protected function processClaims(ProcessingTaskInterface $processingTask, array $claims)
    {
        // Call setup on our processing task. If the task is a file-generator,
        // this calls setup on the generator (to set up batch file, etc)
        $processingTask->setup([
            'claims' => $claims,
            'post' => $this->post
        ]);

        // Go through each claim and process it while organizing them into batches.
        // Each claim's statements are audited against its own patient, not the
        // chart open in the session.
        $this->inProcessClaimsAuditScope = true;
        try {
            $recheckHold = $this->holdEnabled() && $this->preparedAction !== self::VALIDATE_ONLY;
            $directGrouping = $this->directGroupsByPartner();
            $heldPartnerGroupsInProcess = [];
            $anyExecuted = false;
            foreach ($claims as $claim) {
                $pid = $claim->getPid();
                $auditPid = ctype_digit($pid) && (int) $pid > 0 ? (int) $pid : null;
                $this->setAuditRequestPatientId($auditPid);
                if ($recheckHold) {
                    $partnerRaw = $claim->getPartner();
                    $partnerKey = is_int($partnerRaw) || is_string($partnerRaw) ? (string) $partnerRaw : '';
                    if ($directGrouping && ($heldPartnerGroupsInProcess[$partnerKey] ?? false)) {
                        $this->logHeldReason($claim, xl('Partner group held because its first claim was held.'));
                        continue;
                    }
                    if ($this->facilitySnapshotChangedToDeny($claim)) {
                        $preflightKey = spl_object_id($claim);
                        if ($directGrouping && !($this->preflightBillingLoopOpen[$preflightKey] ?? false)) {
                            $heldPartnerGroupsInProcess[$partnerKey] = true;
                        }
                        continue;
                    }
                    if (
                        $this->preparedMixedReceivers
                        && !$anyExecuted
                        && $this->preparedFirstReceiver !== null
                        && $this->partnerReceiverKey($claim) !== $this->preparedFirstReceiver
                    ) {
                        $message = xl('Batch held: selected claims span X12 partners with different interchange receivers and a claim was held.');
                        $this->logger->printToScreen($message);
                        $this->logger->appendToLog($message . "\n");
                        break;
                    }
                    $this->setAuditRequestPatientId($auditPid);
                }
                // Call the execute method on the task we created below based on user input
                // If the task is generating a file, one of the Generator* file's execute methods is called
                $processingTask->execute($claim);
                $anyExecuted = true;
            }
        } finally {
            $this->inProcessClaimsAuditScope = false;
            $this->setAuditRequestPatientId(null);
        }

        if ($claims !== [] && !$anyExecuted) {
            return;
        }

        // Call the task's complete method so it can produce it's output
        // and do any clean-up
        $processingTask->complete([
            'claims' => $claims,
            'post' => $this->post
        ]);
    }

    protected function buildProcessingTaskFromPost($post)
    {
        // Depending on which type of process we are running, create the appropriate
        // processing task object to process the claims and produce output (if any).
        // Determine which processing task the user wants us to run based on the input
        // on the billing manager form. In the case of the Generator tasks that create
        // an output file, if the user selects validate only, we don't do
        // any writing or create a batch to send, we just perform validation
        // Normal operation will submit generate the files and submit
        $processing_task = null;
        SessionUtil::unsetSession(['bn_x12']);
        if (isset($post['bn_reopen'])) {
            $processing_task = new Tasks\TaskReopen($this->extractAction());
        } elseif (isset($post['bn_mark'])) {
            $processing_task = new Tasks\TaskMarkAsClear($this->extractAction());
        } elseif (OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co') && isset($post['bn_x12'])) {
            SessionUtil::setSession('bn_x12', true);
            $processing_task = new Tasks\GeneratorX12Direct($this->extractAction());
        } elseif (OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co') && isset($post['bn_x12_encounter'])) {
            SessionUtil::setSession('bn_x12', true);
            $processing_task = new Tasks\GeneratorX12Direct($this->extractAction(), true);
        } elseif (isset($post['bn_x12'])) {
            SessionUtil::setSession('bn_x12', true);
            $processing_task = new Tasks\GeneratorX12($this->extractAction());
        } elseif (isset($post['bn_x12_encounter'])) {
            SessionUtil::setSession('bn_x12', true);
            $processing_task = new Tasks\GeneratorX12($this->extractAction(), true);
        } elseif (isset($post['bn_hcfa_txt_file'])) {
            $processing_task = new Tasks\GeneratorHCFA($this->extractAction());
        } elseif (isset($post['bn_process_hcfa'])) {
            $processing_task = new Tasks\GeneratorHCFA_PDF($this->extractAction());
        } elseif (isset($post['bn_process_hcfa_form'])) {
            $processing_task = new Tasks\GeneratorHCFA_PDF_IMG($this->extractAction());
        } elseif (isset($post['bn_ub04_x12'])) {
            SessionUtil::setSession('bn_x12', true);
            $processing_task = new Tasks\GeneratorUB04X12($this->extractAction());
        } elseif (isset($post['bn_process_ub04'])) {
            $processing_task = new Tasks\GeneratorUB04NoForm($this->extractAction());
        } elseif (isset($post['bn_process_ub04_form'])) {
            $processing_task = new Tasks\GeneratorUB04Form_PDF($this->extractAction());
        } elseif (isset($post['bn_external'])) {
            $processing_task = new Tasks\GeneratorExternal($this->extractAction());
        }

        // If the processing task can write to the billing log, let's set it's log
        // instance. The default implementation of the LoggerInterface and the way
        // this is usually implemented on tasks is the trait Traits\WritesToBillingLog
        if ($processing_task instanceof LoggerInterface) {
            $processing_task->setLogger($this->logger);
        }

        return $processing_task;
    }

    /**
     * Get the 'action' the user wants us to run based on UI input passed
     * to us in the POST array
     */
    protected function extractAction(): ?string
    {
        $action = null;
        if (isset($this->post['btn-clear'])) {
            $action = self::VALIDATE_AND_CLEAR;
        } elseif (isset($this->post['btn-validate'])) {
            $action = self::VALIDATE_ONLY;
        } elseif (isset($this->post['btn-continue'])) {
            $action = self::NORMAL;
        }

        return $action;
    }

    /**
     * @param array<mixed, mixed> $partnerAndPayor
     */
    protected function makeBillingClaim(mixed $claimId, array $partnerAndPayor, mixed $action): BillingClaim
    {
        return new BillingClaim($claimId, $partnerAndPayor, $action);
    }

    protected function setAuditRequestPatientId(?int $pid): void
    {
        EventAuditLogger::getInstance()->setRequestPatientId($pid);
    }

    private function holdEnabled(): bool
    {
        return $this->x12ProfessionalSelected()
            && OEGlobalsBag::getInstance()->getBoolean('gbl_hold_claims_that_will_deny');
    }

    /**
     * Re-check the facility ZIP snapshot immediately before executing a claim.
     * If a concurrent facility edit introduced a denial after preflight, hold the
     * claim instead of marking it billed or writing a denying ZIP.
     */
    private function facilitySnapshotChangedToDeny(BillingClaim $billingClaim): bool
    {
        $key = spl_object_id($billingClaim);
        if (!array_key_exists($key, $this->preflightBillingLoopOpen)) {
            return false;
        }
        $fresh = $this->zipDenialFor($billingClaim);
        if ($fresh->willDeny()) {
            $this->logHeldClaim($billingClaim, $fresh);
            return true;
        }

        return false;
    }

    /**
     * Receiver identity key for a claim's X12 partner. Defaults to the partner id
     * so distinct partners are treated as distinct interchange receivers unless
     * overridden or resolved to the same receiver.
     */
    protected function partnerReceiverKey(BillingClaim $billingClaim): string
    {
        $partner = $billingClaim->getPartner();
        return is_int($partner) || is_string($partner) ? (string) $partner : '';
    }

    /**
     * The same line the 837 log writes, on the screen and in the billing log.
     */
    private function logHeldClaim(BillingClaim $billingClaim, FacilityZipDenial $denial): void
    {
        $this->logHeldReason($billingClaim, $denial->logText());
    }

    private function logHeldReason(BillingClaim $billingClaim, string $reason): void
    {
        $claimId = str_replace(
            ["\r", "\n"],
            '',
            $billingClaim->getPid() . '-' . $billingClaim->getEncounter(),
        );
        $line = xl('Claim held') . ' ' . $claimId . ': ' . $reason;
        $this->logger->printToScreen($line);
        $this->logger->appendToLog($line . "\n");
    }

    /**
     * 837P generation. Institutional X12 and the other formats are not this hold.
     */
    private function x12ProfessionalSelected(): bool
    {
        $post = $this->post;
        if (!is_array($post)) {
            return false;
        }

        if (isset($post['bn_reopen']) || isset($post['bn_mark'])) {
            return false;
        }

        return isset($post['bn_x12']) || isset($post['bn_x12_encounter']);
    }

    /**
     * X12 Direct puts every claim for one partner in one transaction set.
     * The billing provider loop is on the first of those claims.
     */
    private function directGroupsByPartner(): bool
    {
        if (!OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')) {
            return false;
        }

        return $this->x12ProfessionalSelected();
    }

    protected function zipDenialFor(BillingClaim $billingClaim): FacilityZipDenial
    {
        $pid = $billingClaim->getPid();
        if (!$this->inProcessClaimsAuditScope) {
            $this->setAuditRequestPatientId(ctype_digit($pid) && (int) $pid > 0 ? (int) $pid : null);
        }
        try {
            return FacilityZipDenial::forClaim(new Claim(
                $billingClaim->getPid(),
                $billingClaim->getEncounter(),
                $billingClaim->getPartner(),
                $billingClaim->getSelectedPayerId(),
            ));
        } finally {
            if (!$this->inProcessClaimsAuditScope) {
                $this->setAuditRequestPatientId(null);
            }
        }
    }
}
