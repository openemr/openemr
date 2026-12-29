<?php

/**
 * This class represents the task that compiles claims into a HCFA 1500
 * PDF over the image of the actual CMS HCFA 1500 form.
 *
 * This generator will be run in favor of the Tasks\GeneratorHcfaPdf
 * if the setting in Globals > Billing is set for "Prints the CMS 1500 on the Preprinted form"
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2014-2020 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing\BillingProcessor\Tasks;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\GeneratorCanValidateInterface;
use OpenEMR\Billing\BillingProcessor\GeneratorInterface;
use OpenEMR\Billing\BillingProcessor\LoggerInterface;
use OpenEMR\Billing\Hcfa1500;
use OpenEMR\Core\OEGlobalsBag;

class GeneratorHcfaPdfImg extends GeneratorHcfaPdf implements
    GeneratorInterface,
    GeneratorCanValidateInterface,
    LoggerInterface
{
    /**
     * The only difference between this and the parent PDF generator
     * is that this overlays the data on an image of the HCFA 1500
     * claim form.
     *
     * Whether this action is available is configured in Globals > Billing
     * with checkbox "Prints the CMS 1500 on the Preprinted form"
     */
    protected function updateBatch(BillingClaim $claim)
    {
        $log = '';
        $hcfa = new Hcfa1500();
        $lines = $hcfa->genHcfa1500($claim->getPid(), $claim->getEncounter(), $log, $claim->getSelectedPayerId());
        $hcfa_image = OEGlobalsBag::getInstance()->getKernel()->getImagesAbsolute() . "/cms1500.png";
        $this->appendToLog($log);
        $this->batch->addClaim($claim);
        $alines = explode("\014", $lines); // form feeds may separate pages
        foreach ($alines as $tmplines) {
            if ($this->createNewPage) {
                $this->pdf->ezNewPage();
            } else {
                $this->createNewPage = true;
            }
            $this->pdf->ezSetY($this->pdf->ez['pageHeight'] - $this->pdf->ez['topMargin']);
            $this->pdf->addPngFromFile("$hcfa_image", 0, 0, 612, 792);
            $this->pdf->ezText($tmplines, 12, [
                'justification' => 'left',
                'leading' => 12
            ]);
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(GeneratorHcfaPdfImg::class, 'OpenEMR\\Billing\\BillingProcessor\\Tasks\\GeneratorHCFA_PDF_IMG');
