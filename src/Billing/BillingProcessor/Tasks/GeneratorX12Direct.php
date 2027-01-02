<?php

/**
 * This class represents the task that compiles claims into
 * x-12 batch files, one for each insurance/x-12 pair.
 *
 * This task will be run in favor of Task\GeneratorX12 if
 * the global is enabled "Generate X-12 Based On Insurance Company"
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor\Tasks;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;
use OpenEMR\Billing\BillingProcessor\GeneratorCanValidateInterface;
use OpenEMR\Billing\BillingProcessor\GeneratorInterface;
use OpenEMR\Billing\BillingProcessor\LoggerInterface;
use OpenEMR\Billing\BillingProcessor\Traits\WritesToBillingLog;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\Claim;
use OpenEMR\Billing\X125010837P;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

class GeneratorX12Direct extends AbstractGenerator implements GeneratorInterface, GeneratorCanValidateInterface, LoggerInterface
{
    use PreparesProfessionalClaims;
    use WritesToBillingLog;

    /**
     * An array of batches, one for each x-12 partner, indexed by partner id
     *
     * @var array<int|string, BillingClaimBatch>
     */
    protected $x12_partner_batches = [];

    /**
     * An array of x-12 partners, indexed by partner id
     *
     * @var array
     */
    protected $x12_partners = [];

    /**
     * For each X12 partner, track edi counts
     * @var array<int|string, int>
     */
    protected $edi_counts = [];

    /**
     * For each X12 partner, track patient segment counts
     * @var array<int|string, int>
     */
    protected $pat_segment_counts = [];

    /**
     * For each x-12 partner, whether the subscriber of its most recent claim
     * is the patient, for the payer that claim was generated for
     *
     * @var array<int|string, bool>
     */
    protected array $prior_self_of_insured = [];

    /** @var array<int|string, int> */
    protected array $additional_billing_provider_hl_count = [];

    /** @var array<int|string, int|null> */
    protected array $billing_provider_hl_id = [];

    /** @var array<int|string, int|string|null> */
    protected array $prior_billing_facility_id = [];

    /**
     * @param mixed $action
     * @param bool $encounter_claim If "Allow Encounter Claims" is enabled, this allows the claims to use the alternate payor ID on the claim and sets the claims to report, not chargeable. ie: RP = reporting, CH = chargeable
     */
    public function __construct(
        $action,
        protected $encounter_claim = false,
        private readonly Filesystem $filesystem = new Filesystem()
    ) {
        parent::__construct($action);
    }

    public function refusalReason(array $claims): ?string
    {
        if (!$this->writesClaimFile()) {
            return null;
        }

        $selected = [];
        foreach ($claims as $claim) {
            $partnerId = $claim->getPartner();
            if (is_int($partnerId) || is_string($partnerId)) {
                $selected[$partnerId] = true;
            }
        }

        foreach ($this->partnerRecords() as $partner) {
            $id = $partner['id'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !isset($selected[$id])) {
                continue;
            }

            // A partner with no local directory, or one that does not exist yet and may not be
            // creatable, has its file saved in the site's EDI directory.
            $directory = $partner['x12_sftp_local_dir'] ?? null;
            $reason = is_string($directory) && is_dir($directory)
                ? $this->unwritableReason($directory)
                : $this->unwritableReason($this->ediDirectory());
            if ($reason !== null) {
                $name = $partner['name'] ?? null;
                return is_string($name) ? $reason . ' (' . $name . ')' : $reason;
            }
        }

        return null;
    }

    /**
     * In the direct-billing setup method, we need to make sure that
     * the directories are created for our x-12 partners because
     * we save one batch file for each z-12 partner.
     *
     * We also set up a BillingClaimBatch for each x-12 partner in case
     * we have any claims to write to them in this group of claims.
     */
    public function setup(array $context)
    {
        $this->preparePresentation($context['claims']);
        // We have to prepare our batches here
        // Get all of our x-12 partners and make sure we have
        // directories to write to for them
        $result = sqlStatement("SELECT * from x12_partners");
        while ($row = sqlFetchArray($result)) {
            $partnerId = $row['id'];
            if (!is_int($partnerId) && !is_string($partnerId)) {
                throw new \UnexpectedValueException('X12 partner has an invalid ID');
            }
            $partnerDir = $row['x12_sftp_local_dir'] ?? null;
            if (!is_string($partnerDir) || $partnerDir === '') {
                // Local Directory not set
                $partnerDir = null;
                $this->printToScreen(xl("No directory for X12 partner " . $row['name']));
            } elseif (!is_dir($partnerDir)) {
                // If the local directory doesn't exist, attempt to create it.
                // Claim files hold patient data, so other users get no access.
                try {
                    $this->filesystem->mkdir($partnerDir, 0750);
                } catch (IOException) {
                    $partnerDir = null;
                    $this->printToScreen(xl("Could not create directory for X12 partner " . $row['name']));
                }
            }

            $batch = new BillingClaimBatch('.txt', $context);
            $filename = $batch->getBatFilename();
            $filename = str_replace('batch', 'batch-p' . $partnerId, $filename);
            $batch->setBatFilename($filename);

            // Only set the batch file directory if we have a valid directory
            if ($partnerDir !== null) {
                $batch->setBatFiledir($partnerDir);
            }

            // Store the x-12 partner's data in case we need to reference it (like need the Name or something)
            $this->x12_partners[$partnerId] = $row;

            // We need to track the edi count for each x-12 partner, initialize them to zero here
            $this->edi_counts[$partnerId] = 0;

            // We need to track the patient segment count for each x-12 partner, initialize them to zero here
            $this->pat_segment_counts[$partnerId] = 0;
            $this->additional_billing_provider_hl_count[$partnerId] = 0;
            $this->billing_provider_hl_id[$partnerId] = null;
            $this->prior_billing_facility_id[$partnerId] = null;

            // Store the directory in an associative array with the partner ID as the index
            $this->x12_partner_batches[$partnerId] = $batch;

            // Look through the claims and set is_last on each one that
            // is the last for this x-12 partner
            $lastClaim = null;
            foreach ($context['claims'] as $claim) {
                if ($claim->getPartner() === $partnerId) {
                    $lastClaim = $claim;
                }
            }
            if ($lastClaim !== null) {
                $lastClaim->setIsLast(true);
            }
        }
    }

    /**
     * In validate-only mode, we just build the batch and print to screen,
     * the claim remains unaltered in the database.
     */
    public function validateOnly(BillingClaim $claim)
    {
        $this->updateBatchFile($claim);
        $this->printToScreen(xl("Successfully validated claim") . ": " . $claim->getId());
    }

    /**
     * In validate-and-clear mode, we mark the claim as 'billed'
     * and build the batch file.
     *
     * @return mixed
     */
    public function validateAndClear(BillingClaim $claim)
    {
        $return = BillingUtilities::updateClaim(
            true,
            $claim->getPid(),
            $claim->getEncounter(),
            $claim->getPayorId(),
            $claim->getPayorType(),
            BillingClaim::STATUS_MARK_AS_BILLED,
            BillingClaim::BILL_PROCESS_IN_PROGRESS, // bill_process == 1 means??
            '', // process_file
            $claim->getTarget(),
            $claim->getPartner()
        );

        // Return the batch we updated (depending on x-12 partner)
        return $this->updateBatchFile($claim);
    }

    /**
     * This is the 'normal' mode, where we validate and clear each claim,
     * and also complete it and write the batch file to the database.
     */
    public function generate(BillingClaim $claim)
    {
        // If we are doing final billing (normal) or validate and mark-as-billed,
        // Use the claim to update the appropriate batch file (depends on x-12 partner)
        // and return the batch we updated
        $batch = $this->validateAndClear($claim);

        if (!BillingUtilities::updateClaim(false, $claim->getPid(), $claim->getEncounter(), -1, -1, 2, 2, $batch->getBatFilename())) {
            $this->printToScreen(xl("Internal error: claim ") . $claim->getId() . xl(" not found!") . "\n");
        }
    }

    /**
     * This is where the batch formatting work happens on each claim. This generator
     * uses the TR3 format which has a different claim loop than the other
     * gen_x12 function.
     *
     */
    protected function updateBatchFile(BillingClaim $claim): BillingClaimBatch
    {
        $partner = $claim->getPartner();
        if (!is_int($partner) && !is_string($partner)) {
            throw new \UnexpectedValueException('Claim has an invalid X12 partner ID');
        }
        $partnerKey = $partner;

        // Get the correct batch file using the X-12 partner ID
        $batch = $this->x12_partner_batches[$partnerKey];

        // Get the correct edi count for this x-12 partner using the partner ID
        $edicount = $this->edi_counts[$partnerKey];

        // Get the correct patient segment count for this x-12 partner using the partner ID
        $patSegmentCount = $this->pat_segment_counts[$partnerKey];

        // Tell our batch that we've processed this claim
        $batch->addClaim($claim);

        $log = 'X12Direct ' . $claim->action . ' ';
        $is_last_claim = $claim->getIsLast();
        $HLCount = count($batch->getClaims()) + $this->additional_billing_provider_hl_count[$partnerKey];
        // The preceding claim's flag was worked out while that claim was being
        // processed, so its reads were audited against its own patient.
        if ($HLCount > 1 && !($this->prior_self_of_insured[$partnerKey] ?? true)) {
            $patSegmentCount++;
        }
        // Build this claim for the payer it's generated for; that payer is at
        // index 0, so its subscriber relationship is the one this claim's
        // hierarchy uses. The next claim for this partner reads it.
        $claimDetails = new Claim(
            $claim->getPid(),
            $claim->getEncounter(),
            $partner,
            $claim->getSelectedPayerId()
        );
        $this->prior_self_of_insured[$partnerKey] = $claimDetails->isSelfOfInsured(0);
        $billingFacilityId = $claimDetails->billingFacilityId();
        $billingProviderHL = $this->billing_provider_hl_id[$partnerKey];
        $emitBillingProvider = $billingProviderHL === null
            || $billingFacilityId !== $this->prior_billing_facility_id[$partnerKey];
        $previousBillingProviderHL = $billingProviderHL;

        $segs = explode("~\n", (string) X125010837P::genX12837P(
            $claim->getPid(),
            $claim->getEncounter(),
            $claim->getPartner(),
            $log,
            $this->encounter_claim,
            $is_last_claim,
            $HLCount,
            $edicount,
            $patSegmentCount,
            $claim->getSelectedPayerId(),
presentation: $this->presentation[spl_object_id($claim)] ?? null,
billingProviderHL: $billingProviderHL,
emitBillingProvider: $emitBillingProvider
        ));
        if ($emitBillingProvider && $previousBillingProviderHL !== null) {
            $this->additional_billing_provider_hl_count[$partnerKey]++;
        }
        $this->billing_provider_hl_id[$partnerKey] = $billingProviderHL;
        $this->prior_billing_facility_id[$partnerKey] = $billingFacilityId;
        // edi count is passed by reference and incremented in the genX12837P function, and we need to set it back here
        $this->edi_counts[$partnerKey] = $edicount;
        // also for the patient segment counts
        $this->pat_segment_counts[$partnerKey] = $patSegmentCount;
        $this->appendToLog($log);
        $batch->append_claim($segs);

        return $batch;
    }

    /**
     * Complete the file and write formatted content to the edi directory.
     *
     * When running 'normal' action, this method is called
     * by AbstractGenerator's complete() method.
     *
     * We call finish with a closure that
     */
    public function completeToFile(array $context)
    {
        $this->finish($context, function ($context): void {

            // Get the created_batches from the finish method
            $created_batches = $context['created_batches'];

            // In the "normal" operation, we have written the batch files to disk above, and
            // need to build a presentation for the user to download them.
            $html = "<!DOCTYPE html><html><head></head><body><div style='overflow: hidden;'>";
            $queued = false;

            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            // Build the download URLs for our claim files so we can present them to the
            // user for download.
            $list = "<ul class='list-group'>";
            foreach ($created_batches as $x12_partner_id => $created_batch) {
                // This is the final, validated claim, write to the edi location for this x12 partner
                $x12_partner_name = text($this->x12_partners[$x12_partner_id]['name']);
                if (!$created_batch->write_batch_file()) {
                    $list .= "<li class='list-group-item list-group-item-danger'>" .
                        xlt('Error Generating Batch File') . ": " . $x12_partner_name . ". " .
                        xlt('The claims are marked as billed. Reopen them and generate the file again.') . "</li>";
                    continue;
                }
                $queued = true;
                // For the modal, build a list of downloads
                $file = $created_batch->getBatFilename();
                $url = OEGlobalsBag::getInstance()->getKernel()->getWebRoot() . '/interface/billing/get_claim_file.php?' . QueryString::buildUntyped([
                    'key' => $file,
                    'partner' => $x12_partner_id,
                    'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
                ]);
                $list .=
                    "<li class='list-group-item d-flex justify-content-between align-items-center'>
                        <a href='" . attr($url) . "'>" . text($file) . "</a>
                        <span class='badge badge-primary badge-pill'>" . text($x12_partner_name) . "</span>
                    </li>";
            }
            // Only a file that was written is queued, so only then say that claims are being sent
            if ($queued && OEGlobalsBag::getInstance()->getBoolean('auto_sftp_claims_to_x12_partner')) {
                $html .= "<div class='alert alert-primary' role='alert'>" . xlt("Sending Claims via STFP. Check status on the `Claim File Tracker`") . "</div>";
            }
            $html .= $list . "</ul>";
            $html .= "</div></body></html>";

            echo $html;
        });
    }

    public function completeToScreen(array $context)
    {
        $this->finish($context, function ($context): void {

            // Get the format_bat string from the finish method
            $format_bat = $context['format_bat'];

            // if validating (sending to screen for user)
            $wrap = "<!DOCTYPE html><html><head></head><body><div style='overflow: hidden;'><pre>" . text($format_bat) . "</pre></div></body></html>";
            echo $wrap;
        });
    }

    /**
     * This is the common finish function to both completeToFile (normal)
     * and completeToScreen (validation). We pass the callback to let the
     * caller specify what we do after we finish up.
     *
     * This uses the generator's 'action' attribute to decide whether
     * to generate the edi file or not. If we're in NORMAL mode, generate the
     * file.
     */
    protected function finish(array $context, callable $callback)
    {
        $format_bat = "";
        $created_batches = [];
        // Loop through all of the X12 batch files we've created, one per x-12 partner,
        // and depending on the action we're running, either write the final claim
        // to disk, or format the content for printing to the screen.
        foreach ($this->x12_partner_batches as $x12_partner_id => $x12_partner_batch) {
            // If we didn't write any claims for this X12 partner
            // don't append the closing lines or write the claim file or do anything else
            if (empty($x12_partner_batch->getBatContent())) {
                continue;
            }

            $x12_partner_batch->append_claim_close();

            // Write the batch content to formatted string for presenting to user
            $format_bat .= str_replace('~', PHP_EOL, $x12_partner_batch->getBatContent()) . "\n";

            // Store all the batches we create with the x12-partner ID as index
            // so we can pass them to the callback
            $created_batches[$x12_partner_id] = $x12_partner_batch;
        }

        // Call the callback with new context
        $callback([
            'created_batches' => $created_batches,
            'format_bat' => $format_bat
        ]);
    }
}
