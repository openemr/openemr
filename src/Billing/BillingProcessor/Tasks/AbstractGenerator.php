<?php

/**
 * This class represents the abstract implementation of GeneratorInterface
 *
 * The class implements the execute() method of the ProcessingTaskInterface
 * and further breaks down the task depending on the action that is being
 * run by the user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor\Tasks;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\GeneratorCanValidateInterface;
use OpenEMR\Billing\BillingProcessor\GeneratorInterface;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

abstract class AbstractGenerator extends AbstractProcessingTask implements GeneratorInterface
{
    /**
     * Why this run must not start, or null when it may. The processor asks before it sets up the
     * task, so no claim is marked as billed for a refused run.
     *
     * @param array<BillingClaim> $claims
     */
    public function refusalReason(array $claims): ?string
    {
        return null;
    }

    /**
     * Whether this run saves a claim file, rather than only showing one.
     */
    protected function writesClaimFile(): bool
    {
        return $this->getAction() === BillingProcessor::NORMAL || $this->getAction() === null;
    }

    /**
     * Why a claim file cannot be saved in the directory, or null when it can.
     * A missing directory can be saved to when it can be created.
     */
    protected function unwritableReason(string $directory, bool $mayCreate = false): ?string
    {
        $existing = $directory;
        while ($mayCreate && !file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }

        if (is_dir($existing) && is_writable($existing)) {
            return null;
        }

        return xl('No claims were processed. The claim file cannot be saved in this directory') . ': ' . $directory;
    }

    protected function ediDirectory(): string
    {
        return OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . '/documents/edi';
    }

    /**
     * What to tell the user when the batch file was not written whole.
     */
    protected function batchFailureMessage(mixed $batch): string
    {
        $file = $batch instanceof BillingClaimBatch ? ': ' . $batch->getBatFilename() : '';

        return xl('Error Generating Batch File') . $file . '. ' . xl('The claims are marked as billed. Reopen them and generate the file again.');
    }

    /**
     * @return array<array<mixed>>
     */
    protected function partnerRecords(): array
    {
        return QueryUtils::fetchRecords('SELECT id, name, x12_sftp_local_dir FROM x12_partners');
    }

    /**
     * A batch file has one envelope, taken from its first claim, so it can only serve one partner.
     *
     * @param array<BillingClaim> $claims
     */
    protected function mixedPartnersReason(array $claims): ?string
    {
        $partners = [];
        foreach ($claims as $claim) {
            $partner = $claim->getPartner();
            if (is_int($partner) || is_string($partner)) {
                $partners[$partner] = true;
            }
        }

        if (count($partners) < 2) {
            return null;
        }

        $names = [];
        foreach ($this->partnerRecords() as $record) {
            $id = $record['id'] ?? null;
            $name = $record['name'] ?? null;
            if ((is_int($id) || is_string($id)) && isset($partners[$id]) && is_string($name)) {
                $names[] = $name;
            }
        }

        $reason = xl('No claims were processed. The selected claims belong to more than one X12 partner. Select the claims of one partner at a time.');

        return $names === [] ? $reason : $reason . ' (' . implode(', ', $names) . ')';
    }

    /**
     * This abstract class for generators implements the execute method
     * so we can further hone exactly which operation we want to run.
     *
     * This helps reduce conditional statements in the generator classes
     * by checking the action here and calling the appropriate method.
     *
     * If needed the individual generator can override this method and
     * take control of the entire execute() process.
     *
     * If the generator doesn't implement validation, and there's
     * no action specified, just run generate()
     */
    public function execute(BillingClaim $claim)
    {
        if ($this instanceof GeneratorCanValidateInterface) {
            if ($this->getAction() === BillingProcessor::VALIDATE_ONLY) {
                $this->validateOnly($claim);
            } elseif ($this->getAction() === BillingProcessor::VALIDATE_AND_CLEAR) {
                $this->validateAndClear($claim);
            }
        }

        if (
            $this->getAction() === BillingProcessor::NORMAL ||
            $this->getAction() === null
        ) {
            $this->generate($claim);
        }
    }

    /**
     * This AbstractGenerator captures the complete method so we
     * can filter by action and call the appropriate method
     * on the child generator.
     *
     * If we are validating, just print to screen for the user,
     * but if we are running 'normal' action, we'll complete to
     * file and write our batch file to EDI directory(ies).
     *
     * If the generator doesn't implement validation, and there's
     * no action specified, just run completeToFile()
     */
    public function complete(array $context)
    {
        if ($this instanceof GeneratorCanValidateInterface) {
            if (
                $this->getAction() === BillingProcessor::VALIDATE_ONLY ||
                $this->getAction() === BillingProcessor::VALIDATE_AND_CLEAR
            ) {
                    $this->completeToScreen($context);
            }
        }

        if (
            $this->getAction() === BillingProcessor::NORMAL ||
            $this->getAction() === null
        ) {
            $this->completeToFile($context);
        }
    }

    /**
     * This is a helper function for generators that produce a file
     * as output, and need to initiate a file download for the
     * user. This prints javascript that will call the get_claim_file.php
     * endpoint and initiate the download.
     *
     * @param bool $delete
     */
    public function printDownloadClaimFileJS($filename, $location = '', $delete = false)
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $url = OEGlobalsBag::getInstance()->getKernel()->getWebRoot() . '/interface/billing/get_claim_file.php?' . QueryString::buildUntyped([
            'key' => (string) $filename,
            'location' => (string) $location,
            'delete' => $delete,
            'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
        ]);
        echo "<script type='text/JavaScript'>window.location = " . js_escape($url) . "</script>";
    }
}
