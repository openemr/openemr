<?php

/**
 * X125010837P Class
 *
 * This program creates an X12 5010 837P file.
 *
 * @package OpenEMR
 * @author Rod Roark <rod@sunsetsystems.com>
 * @author Stephen Waite <stephen.waite@cmsvt.com>
 * @author Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @author Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2009 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2021 Daniel Pflieger <daniel@mi-squared.com>, <daniel@growlingflea.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @link https://github.com/openemr/openemr/tree/master
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\Billing\Claim;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\PatientPresentationField;
use OpenEMR\Events\Billing\ProfessionalClaimPresentationEvent;
use OpenEMR\Events\Billing\SubscriberPresentationField;

class X125010837P
{
    /**
     * Billing-provider ZIP, loop 2010AA. The 837P guide requires 9 digits for a US address.
     */
    private const BILLING_ZIP_LOG = '*** Billing facility zip is not 9 digits. '
        . '837P loop 2010AA requires a 9-digit ZIP for US addresses; payers may reject the claim.';

    /**
     * Billing-facility postal code, loop 2010AA. Letters do not survive digit reduction.
     */
    private const BILLING_POSTAL_LOSS_LOG = '*** Billing facility postal code lost letters when reduced to digits. '
        . 'This 837P does not send the country code (N404), so the stored postal code was not sent.';

    /**
     * Service-facility postal code, loop 2310C. Letters do not survive digit reduction.
     */
    private const SERVICE_POSTAL_LOSS_LOG = '*** Service facility postal code lost letters when reduced to digits. '
        . 'This 837P does not send the country code (N404), so the stored postal code was not sent.';

    /** SBR05 is required when Medicare is not the primary payer; payers reject the claim without it. */
    private const MSP_TYPE_LOG = '*** Medicare is not the primary payer and its Secondary Medicare Type is empty.';

    /**
     * Service-facility ZIP, loop 2310C. The 837P guide requires 9 digits for a US address.
     */
    private const SERVICE_ZIP_LOG = '*** Service facility zip is not 9 digits. '
        . '837P loop 2310C requires a 9-digit ZIP for US addresses; payers may reject the claim.';

    /**
     * Country names and codes whose postal code is a USPS ZIP, with punctuation removed.
     * The British Virgin Islands are not in this list.
     *
     * @var list<non-empty-string>
     */
    private const UNITED_STATES_POSTAL = [
        'US',
        'USA',
        'UNITEDSTATES',
        'UNITEDSTATESOFAMERICA',
        'PR',
        'PRI',
        'PUERTORICO',
        'COMMONWEALTHOFPUERTORICO',
        'GU',
        'GUM',
        'GUAM',
        'VI',
        'VIR',
        'VIRGINISLANDSUS',
        'USVI',
        'USVIRGINISLANDS',
        'UNITEDSTATESVIRGINISLANDS',
        'AS',
        'ASM',
        'AMERICANSAMOA',
        'MP',
        'MNP',
        'NORTHERNMARIANAISLANDS',
        'CNMI',
    ];

    /**
     * Build one X12 5010 837P claim.
     *
     * The billing pay-to provider HL argument was removed until the generators support it.
     * The last argument is the patient segment count.
     *
     * @param mixed $pid
     * @param mixed $encounter
     * @param mixed $x12_partner
     * @param mixed $log
     * @param bool  $encounter_claim
     * @param mixed $SEFLAG
     * @param mixed $HLcount
     * @param mixed $edicount
     * @param mixed $patSegmentCount
     * @return string
     */
    public static function genX12837P(
        $pid,
        $encounter,
        $x12_partner,
        &$log,
        $encounter_claim = false,
        $SEFLAG = false,
        $HLcount = 0,
        &$edicount = 0,
        &$patSegmentCount = 0,
        ?string $payerId = null,
        ?ProfessionalClaimPresentationEvent $presentation = null
    ) {
        // removed $HLBillingPayToProvider until it's supported in the generators
        $today = time();
        $out = '';
        $claim = new Claim($pid, $encounter, $x12_partner, $payerId);
        if ($presentation !== null) {
            if ((!is_int($pid) && !is_string($pid)) || (!is_int($encounter) && !is_string($encounter))
                || !ctype_digit((string) $pid) || !ctype_digit((string) $encounter) || ($payerId !== null && !ctype_digit($payerId))
                || $presentation->pid !== (int) $pid || $presentation->encounter !== (int) $encounter
                || $presentation->payerId !== ($payerId === null ? null : (int) $payerId)) {
                throw new \LogicException('Presentation belongs to a different claim.');
            }
        }

        // Name the claim in the billing log as the HCFA and 837I generators do.
        $claimId = (is_int($pid) || is_string($pid) ? $pid : '') . '-'
            . (is_int($encounter) || is_string($encounter) ? $encounter : '');
        $log .= "Generating 837P claim $claimId for " .
        $claim->patientFirstName() . ' ' .
        $claim->patientMiddleName() . ' ' .
        $claim->patientLastName() . ' on ' .
        date('Y-m-d H:i', $today) . ".\n";

        if ($presentation !== null) {
            self::applyPresentation($claim, $presentation, $log);
        }

        $out .= "ISA" .
            "*" . $claim->x12gsisa01() .
            "*" . $claim->x12gsisa02() .
            "*" . $claim->x12gsisa03() .
            "*" . $claim->x12gsisa04() .
            "*" . $claim->x12gsisa05() .
            "*" . str_pad($claim->x12_sender_id(), 15) .
            "*" . $claim->x12gsisa07() .
            "*" . str_pad($claim->x12gsreceiverid(), 15) .
            "*" . "030911" .  // dummy data replace by billing_process.php
            "*" . "1630" . // ditto
            "*" . "^" .
            "*" . "00501" .
            "*" . "000000001" .
            "*" . $claim->x12gsisa14() .
            "*" . $claim->x12gsisa15() .
            "*:" .
            "~\n";

        $out .= "GS" .
            "*" . "HC" .
            "*" . $claim->x12gsgs02() .
            "*" . trim((string) $claim->x12gs03()) .
            "*" . date('Ymd', $today) .
            "*" . date('Hi', $today) .
            "*" . "1" . // TODO add a tracking number
            "*" . "X" .
            "*" . $claim->x12gsversionstring() .
            "~\n";

        // one transaction set (ST) based on direct send to insurance companies global
        if (
            (
                $HLcount == 1 // HLcount passed in to function by GeneratorX12Direct class
                && OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')
            )
            || (
                !OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')
            )
        ) {
            ++$edicount;
            $out .= "ST" .
                "*" . "837" .
                "*" . "0021" .
                "*" . $claim->x12gsversionstring() .
                "~\n";

            ++$edicount;
            $out .= "BHT" .
                "*" . "0019" .                             // 0019 is required here
                "*" . "00" .                               // 00 = original transmission
                "*" . "0123" .                             // reference identification
                "*" . date('Ymd', $today) .           // transaction creation date
                "*" . date('Hi', $today) .            // transaction creation time
                "*" . ($encounter_claim ? "RP" : "CH") .  // RP = reporting, CH = chargeable
                "~\n";

            ++$edicount;
            // check entity type for NM*102 1 == person, 2 == non-person entity
            // SY = ssn so is 1 or person but we also check for a 3rd party submitter
            if ($claim->federalIdType() == "SY") {
                $out .= "NM1" . // Loop 1000A Submitter
                "*" . "41" .
                "*";
                // check for 3rd party submitter name entered in practice settings x12 partner
                if ($claim->x12_submitter_name()) {
                    // non-person entity
                    $out .= "2" .
                    "*" . $claim->x12_submitter_name() .
                    "*" .
                    "*" .
                    "*" .
                    "*" .
                    "*" . "46" .
                    "*" . $claim->x12_sender_id();
                // use provider name since using ssn as tax id
                // insurance companies may be deprecating use of ssn 7-10-21
                } else {
                    $firstName = $claim->providerFirstName();
                    $lastName = $claim->providerLastName();
                    $middleName = $claim->providerMiddleName();
                    $suffixName = $claim->providerSuffixName();
                    $out .= "1" .
                    "*" . $lastName .
                    "*" . $firstName .
                    "*" . $middleName .
                    "*" . // Name Prefix not used
                    "*" . $suffixName .
                    "*" . "46" .
                    "*" . $claim->billingFacilityETIN();
                }
            // non-person entity, use 2
            } else {
                $out .= "NM1" .
                "*" . "41" .
                "*" . "2" . "*" ;
                // check for 3rd party
                if ($claim->x12_submitter_name()) {
                    $out .=  $claim->x12_submitter_name() .
                    "*" .
                    "*" .
                    "*" .
                    "*" .
                    "*" . "46" .
                    "*" . $claim->billingIdCode();
                // else use provider's group name
                } else {
                    $billingFacilityName = substr((string) $claim->billingFacilityName(), 0, 60);
                    if ($billingFacilityName == '') {
                        $log .= "*** billing facility name in 1000A loop is empty\n";
                    }
                    $out .= $billingFacilityName .
                    "*" .
                    "*" .
                    "*" .
                    "*" .
                    "*" . "46" .
                    "*" . $claim->billingFacilityETIN();
                }
            }
            // close the NM1 segment
            $out .= "~\n";

            ++$edicount;

            $billing_contact_name = $claim->billingContactName();
            if (empty($billing_contact_name)) {
                $log .= "*** billing contact name in 1000A loop is empty.\n";
            }
            $out .= "PER" . // Loop 1000A, Submitter EDI contact information
                "*" . "IC" .
                "*" . $claim->billingContactName();
            $out .= !empty($claim->billingContactPhone()) ?
                "*" . "TE" . "*" . $claim->billingContactPhone() : "*";
            $out .= !empty($claim->billingContactEmail()) ?
                "*" . "EM" . "*" . $claim->billingContactEmail() : "*";
            $out .= "~\n";

            ++$edicount;
            $out .= "NM1" . // Loop 1000B Receiver
                "*" . "40" .
                "*" . "2" .
                "*" . $claim->clearingHouseName() .
                "*" .
                "*" .
                "*" .
                "*" .
                "*" . "46" .
                "*" . $claim->clearingHouseETIN() .
                "~\n";

            ++$edicount;

            $out .= "HL" . // Loop 2000A Billing/Pay-To Provider HL Loop
            "*" . $HLcount .
            "*" .
            "*" . "20" .
            "*" . "1" . // 1 indicates there are child segments
            "~\n";

            // Situational PRV segment for provider taxonomy.
            if ($claim->billingFacilityTaxonomy()) {
                ++$edicount;
                $out .= "PRV" .
                "*" . "BI" .
                "*" . "PXC" .
                "*" . $claim->billingFacilityTaxonomy() .
                "~\n";
            }

            // Situational CUR segment (foreign currency information) omitted here.
            ++$edicount;
            if ($claim->federalIdType() == "SY") { // check for entity type like in 1000A
                $firstName = $claim->providerFirstName();
                $lastName = $claim->providerLastName();
                $middleName = $claim->providerMiddleName();
                $out .= "NM1" .
                "*" . "85" .
                "*" . "1" .
                "*" . $lastName .
                "*" . $firstName .
                "*" . $middleName .
                "*" . // Name Prefix not used
                "*";
            } else {
                $billingFacilityName = substr((string) $claim->billingFacilityName(), 0, 60);
                if ($billingFacilityName == '') {
                    $log .= "*** billing facility name in 2010A loop is empty.\n";
                }
                $out .= "NM1" . // Loop 2010AA Billing Provider
                "*" . "85" .
                "*" . "2" .
                "*" . $billingFacilityName .
                "*" .
                "*" .
                "*" .
                "*";
            }
            if ($claim->billingFacilityNPI()) {
                $out .= "*XX*" . $claim->billingFacilityNPI();
            } else {
                $log .= "*** Billing facility has no NPI.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N3" .
            "*";
            if ($claim->billingFacilityStreet()) {
                $out .= $claim->billingFacilityStreet();
            } else {
                $log .= "*** Billing facility has no street.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N4" .
            "*";
            if ($claim->billingFacilityCity()) {
                $out .= $claim->billingFacilityCity();
            } else {
                $log .= "*** Billing facility has no city.\n";
            }
            $out .= "*";
            if ($claim->billingFacilityState()) {
                $out .= $claim->billingFacilityState();
            } else {
                $log .= "*** Billing facility has no state.\n";
            }
            $out .= "*";
            // X12 requires a 9 digit zip in loop 2010AA but we output it anyways
            if (self::nineDigitZipApplies($claim->billingFacilityCountry(), (string) $claim->billingFacilityZip())) {
                $log .= self::BILLING_ZIP_LOG . "\n";
            }
            if (self::foreignPostalLosesLetters($claim->billingFacilityCountry(), $claim->billingFacilityPostalCode())) {
                $log .= self::BILLING_POSTAL_LOSS_LOG . "\n";
            }
            $out .= $claim->billingFacilityZip();
            $out .= "~\n";

            if ($claim->billingFacilityNPI() && $claim->billingFacilityETIN()) {
                ++$edicount;
                $out .= "REF";
                if ($claim->federalIdType()) {
                    $out .= "*" . $claim->federalIdType();
                } else {
                    $out .= "*EI"; // For dealing with the situation before adding TaxId type In facility.
                }
                $out .= "*" . $claim->billingFacilityETIN() . "~\n";
            } else {
                $log .= "*** No billing facility NPI and/or ETIN.\n";
            }
            if ($claim->providerNumberType() && $claim->providerNumber() && !$claim->billingFacilityNPI()) {
                ++$edicount;
                $out .= "REF" .
                "*" . $claim->providerNumberType() .
                "*" . $claim->providerNumber() .
                "~\n";
            } elseif ($claim->providerNumber() && !$claim->providerNumberType()) {
                $log .= "*** Payer-specific provider insurance number is present but has no type assigned.\n";
            }

            // Situational PER*1C segment omitted.

            // Loop 2010AB Pay-To Address: the billing facility's mailing address, sent
            // only when it differs from the billing provider address in 2010AA.
            // 5010 uses only NM101-NM102 here: the pay-to loop is an address, not a provider.
            if ($claim->hasPayToAddress()) {
                ++$edicount;
                $out .= "NM1" .       // Loop 2010AB Pay-To Address
                "*" . "87" .
                "*" . "2" .
                "~\n";

                ++$edicount;
                $out .= "N3" .
                "*" . $claim->payToFacilityStreet();
                if ($claim->payToFacilityStreet2() !== '') {
                    $out .= "*" . $claim->payToFacilityStreet2();
                }
                $out .= "~\n";

                ++$edicount;
                $out .= "N4" .
                "*";
                if ($claim->payToFacilityCity()) {
                    $out .= $claim->payToFacilityCity();
                } else {
                    $log .= "*** Pay to address has no city.\n";
                }
                $out .= "*";
                if ($claim->payToFacilityState()) {
                    $out .= $claim->payToFacilityState();
                } else {
                    $log .= "*** Pay to address has no state.\n";
                }
                $out .= "*";
                // Unlike 2010AA and 2310C, the TR3 doesn't require ZIP+4 here: 5 or 9 digits.
                if (!in_array(strlen($claim->payToFacilityZip()), [5, 9], true)) {
                    $log .= "*** Pay to address zip is not 5 or 9 digits.\n";
                }
                $out .= $claim->payToFacilityZip();
                $out .= "~\n";
            }

            // Loop 2010AC Pay-To Plan Name omitted.  Includes:
            // NM1*PE, N3, N4, REF*2U, REF*EI
        }

        if (OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')) {
            $HLcount += $patSegmentCount;
        }

        $HLcount++;

        $PatientHL = $claim->isSelfOfInsured() ? 0 : 1;
        $HLSubscriber = $HLcount++;

        ++$edicount;

        // replaced $HLBillingPayToProvider with 1 until it's supported in the generators
        $out .= "HL" .        // Loop 2000B Subscriber HL Loop
            "*" . $HLSubscriber .
            "*" . "1" .
            "*" . "22" .
            "*" . $PatientHL .
            "~\n";

        if (!$claim->payerSequence()) {
            $log .= "*** Error: Insurance information is missing!\n";
        }

        ++$edicount;
        $out .= "SBR" .    // Subscriber Information
            "*" . $claim->payerSequence() .
            "*" . ($claim->isSelfOfInsured() ? '18' : '') .
            "*" . $claim->groupNumber() .
            "*" . ($claim->groupNumber() ? '' : $claim->groupName()) . // if groupNumber no groupName
            "*" . $claim->insuredTypeCode() . // applies for secondary medicare
            "*" .
            "*" .
            "*" .
            "*" . $claim->claimType() .
            "~\n";

        if ($claim->secondaryMedicareTypeMissing()) {
            $log .= self::MSP_TYPE_LOG . "\n";
        }

        // Segment PAT omitted.

        ++$edicount;
        $out .= "NM1" .       // Loop 2010BA Subscriber
            "*" . "IL" .
            "*" . "1"; // 1 = person, 2 = non-person
        if ($claim->insuredLastName()) {
            $out .= "*" .
                $claim->insuredLastName();
        } else {
            $log .= "*** Missing insured last name.\n";
        }
        $out .= "*";
        if ($claim->insuredFirstName()) {
            $out .= $claim->insuredFirstName();
        } else {
            $log .= "*** Missing insured first name.\n";
        }
        $out .= "*" .
            $claim->insuredMiddleName() .
            "*" .
            "*" . // Name Suffix not used
            "*" . "MI" .
            // "MI" = Member Identification Number
            // "II" = Standard Unique Health Identifier, "Required if the
            //        HIPAA Individual Patient Identifier is mandated use."
            //        Here we presume that is not true yet.
            "*";
        if ($claim->policyNumber()) {
            $out .= $claim->policyNumber();
        } else {
            $log .= "*** Missing policy number.\n";
        }
        $out .= "~\n";

        // For 5010, further subscriber info is sent only if they are the patient.
        if ($claim->isSelfOfInsured()) {
            ++$edicount;
            $out .= "N3" .
                "*";
            if ($claim->insuredStreet()) {
                $out .= $claim->insuredStreet();
            } else {
                $log .= "*** Missing insured street.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N4" .
                "*";
            if ($claim->insuredCity()) {
                $out .= $claim->insuredCity();
            } else {
                $log .= "*** Missing insured city.\n";
            }
            $out .= "*";
            if ($claim->insuredState()) {
                $out .= $claim->insuredState();
            } else {
                $log .= "*** Missing insured state.\n";
            }
            $out .= "*";
            if (
                strlen((string) $claim->x12Zip($claim->insuredZip())) != 5 && strlen((string) $claim->x12Zip($claim->insuredZip())) != 9
            ) {
                $log .= "*** Insured zip is not 5 or 9 digits.\n";
            }
            $out .= $claim->x12Zip($claim->insuredZip());
            $out .= "~\n";

            ++$edicount;
            $out .= "DMG" .
                "*" .
                "D8" .
                "*";
            if ($claim->insuredDOB()) {
                $out .= $claim->insuredDOB();
            } else {
                $log .= "*** Missing insured DOB.\n";
            }
            $out .= "*";
            if ($claim->insuredSex()) {
                $out .= $claim->insuredSex();
            } else {
                $log .= "*** Missing insured sex.\n";
            }
            $out .= "~\n";
        }

        // Segment REF*SY (Subscriber Secondary Identification) omitted.
        // Segment REF*Y4 (Property and Casualty Claim Number) omitted.
        // Segment PER*IC (Property and Casualty Subscriber Contact Information) omitted.

        ++$edicount;
        $payerName = substr((string) $claim->payerName(), 0, 60);
        $out .= "NM1" .       // Loop 2010BB Payer
            "*" . "PR" .
            "*" . "2" .
            "*";
        if ($payerName) {
            $out .= $payerName;
        } else {
            $log .= "*** Missing payer name.\n";
        }
        $out .= "*" .
            "*" .
            "*" .
            "*" .
            "*" . "PI" .
            "*" . ($encounter_claim ? $claim->payerAltID() : $claim->payerID());
        if (!$claim->payerID()) {
            $log .= "*** Payer ID is missing for payer '";
        }
        $out .= "~\n";

        if ($claim->hasPayerAddress()) {
            ++$edicount;
            $out .= "N3" .
                "*" . $claim->payerStreet() .
                "~\n";

            ++$edicount;
            $out .= "N4" .
                "*" . $claim->payerCity() .
                "*" . $claim->payerState() .
                "*" . $claim->x12Zip($claim->payerZip()) .
                "~\n";
        } else {
            if (!$claim->payerStreet()) {
                $log .= "*** Missing payer street.\n";
            }
            if (!$claim->payerCity()) {
                $log .= "*** Missing payer city.\n";
            }
            if (!$claim->payerState()) {
                $log .= "*** Missing payer state.\n";
            }
            if (!in_array(strlen((string) $claim->payerZip()), [5, 9], true)) {
                $log .= "*** Payer zip is not 5 or 9 digits.\n";
            }
            $log .= "*** Payer address is incomplete (street, city, state and a 5 or 9 digit zip are needed): N3/N4 omitted.\n";
        }

        // Segment REF (Payer Secondary Identification) omitted.
        // Segment REF (Billing Provider Secondary Identification) omitted.

        if (!$claim->isSelfOfInsured()) {
            ++$edicount;
            $out .= "HL" .        // Loop 2000C Patient Information
                "*" . $HLcount .
                "*" . $HLSubscriber .
                "*" . "23" .
                "*" . "0" .
                "~\n";

            $HLcount++;
            ++$edicount;
            $out .= "PAT" .
                "*" . $claim->insuredRelationship() .
                "~\n";

            ++$edicount;
            $out .= "NM1" .       // Loop 2010CA Patient
                "*" . "QC" .
                "*" . "1" .
                "*";
            if ($claim->patientLastName()) {
                $out .= $claim->patientLastName();
            } else {
                $log .= "*** Missing patient last name.\n";
            }
            $out .=  "*";
            if ($claim->patientFirstName()) {
                $out .= $claim->patientFirstName();
            } else {
                $log .= "*** Missing patient first name.\n";
            }
            if ($claim->patientMiddleName() !== '') {
                $out .= "*" . $claim->patientMiddleName();
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N3" .
                "*";
            if ($claim->patientStreet()) {
                $out .= $claim->patientStreet();
            } else {
                $log .= "*** Missing patient street.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N4" .
                "*";
            if ($claim->patientCity()) {
                $out .= $claim->patientCity();
            } else {
                $log .= "*** Missing patient city.\n";
            }
            $out .= "*";
            if ($claim->patientState()) {
                $out .= $claim->patientState();
            } else {
                $log .= "*** Missing patient state.\n";
            }
            $out .= "*";
            if (
                (strlen((string) $claim->patientZip()) == 5)
                || (strlen((string) $claim->patientZip()) == 9)
            ) {
                $out .= $claim->patientZip();
            } else {
                $log .= "*** Patient zip is not 5 or 9 digits.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "DMG" .
                "*" . "D8" .
                "*";
            if ($claim->patientDOB()) {
                $out .= $claim->patientDOB();
            } else {
                $log .= "*** Missing patient DOB.\n";
            }
            $out .= "*";
            if ($claim->patientSex()) {
                $out .= $claim->patientSex();
            } else {
                $log .= "*** Missing patient sex.\n";
            }
            $out .= "~\n";

            // Segment REF*Y4 (Property and Casualty Claim Number) omitted.
            // Segment REF (Property and Casualty Patient Identifier) omitted.
            // Segment PER (Property and Casualty Patient Contact Information) omitted.
        } // end of patient different from insured

        $proccount = $claim->procCount();
        $clm_total_charges = 0;
        for ($prockey = 0; $prockey < $proccount; ++$prockey) {
            $clm_total_charges += floatval($claim->cptCharges($prockey));
        }
        if (!$clm_total_charges) {
            $log .= "*** This claim has no charges!\n";
        }

        ++$edicount;
        $out .= "CLM" .    // Loop 2300 Claim
            "*" . $pid . "-" . $encounter .
            "*" . sprintf("%.2f", $clm_total_charges) .
            "*" .
            "*" .
            "*" . sprintf('%02d', $claim->facilityPOS()) . ":" . "B" . ":" . $claim->frequencyTypeCode() .
            "*" . "Y" .
            "*" . ($claim->billingFacilityAssignment() ? 'A' : 'C') .
            "*" . ($claim->billingFacilityAssignment() ? 'Y' : 'N') .
            "*" . "Y" .
            $claim->x12SignatureAndRelatedCauses() .
            "~\n";

        // above is for historical use of encounter onset date, now in misc_billing_options
        // Segment DTP*431 (Onset of Current Symptoms or Illness)
        // Segment DTP*484 (Last Menstrual Period Date)

        if (
            $claim->onsetDate()
            && $claim->onsetDate() !== $claim->serviceDate()
            && $claim->onsetDateValid()
        ) {
            ++$edicount;
            $out .= "DTP" .       // Date of Onset
                "*" . "431" .
                "*" . "D8" .
                "*" . $claim->onsetDate() .
                "~\n";
        } elseif (
            $claim->miscOnsetDate()
            && $claim->miscOnsetDate() !== $claim->serviceDate()
            && $claim->box14Qualifier()
            && $claim->miscOnsetDateValid()
        ) {
            ++$edicount;
            $out .= "DTP" .
                "*" . $claim->box14Qualifier() .
                "*" . "D8" .
                "*" . $claim->miscOnsetDate() .
                "~\n";
        }

        // Segment DTP*304 (Last Seen Date)
        // Segment DTP*453 (Acute Manifestation Date)
        // Segment DTP*439 (Accident Date)
        // Segment DTP*455 (Last X-Ray Date)
        // Segment DTP*471 (Hearing and Vision Prescription Date)
        // Segment DTP*314 (Disability) omitted.
        // Segment DTP*360 (Initial Disability Period Start) omitted.
        // Segment DTP*361 (Initial Disability Period End) omitted.
        // Segment DTP*297 (Last Worked Date)
        // Segment DTP*296 (Authorized Return to Work Date)

        // Segment DTP*454 (Initial Treatment Date)

        if ($claim->dateInitialTreatment() && ($claim->box15Qualifier()) && ($claim->dateInitialTreatmentValid())) {
            ++$edicount;
            $out .= "DTP" .       // Date Last Seen
                "*" . $claim->box15Qualifier() .
                "*" . "D8" .
                "*" . $claim->dateInitialTreatment() .
                "~\n";
        }

        if (strcmp($claim->facilityPOS(), '21') == 0 && $claim->onsetDateValid()) {
            ++$edicount;
            $out .= "DTP" .     // Date of Hospitalization
                "*" . "435" .
                "*" . "D8" .
                "*" . $claim->onsetDate() .
                "~\n";
        }

        // above is for historical use of encounter onset date, now in misc_billing_options
        if (strcmp($claim->facilityPOS(), '21') == 0 && $claim->hospitalizedFromDateValid()) {
            ++$edicount;
            $out .= "DTP" .     // Date of Admission
                "*" . "435" .
                "*" . "D8" .
                "*" . $claim->hospitalizedFrom() .
                "~\n";
        }

        // Segment DTP*096 (Discharge Date)
        if (strcmp($claim->facilityPOS(), '21') == 0 && $claim->hospitalizedToDateValid()) {
            ++$edicount;
            $out .= "DTP" .     // Date of Discharge
                "*" . "096" .
                "*" . "D8" .
                "*" . $claim->hospitalizedTo() .
                "~\n";
        }

        // Segments DTP (Assumed and Relinquished Care Dates) omitted.
        // Segment DTP*444 (Property and Casualty Date of First Contact) omitted.
        // Segment DTP*050 (Repricer Received Date) omitted.
        // Segment CN1 (Contract Information) omitted.

        /* Segment PWK for medical attachments
         * TODO: implement medical attachments :)
         * Hardcode OZ, support data for claim, PWK01 report type code
         * Hardcode EL, electronic, PWK02 report transmission code
         * Hardcode AC, attachment control number
         * The claim id of CLM01 for PWK06: the attachment is sent under a number
         * the biller already has, the same one every time the claim is generated.
         */
        if ($claim->isRelatedEmployment()) {
            ++$edicount;
            $out .= "PWK" .       // Claim Supplemental Information
                "*" . "OZ" .
                "*" . "EL" .
                "*" . "*" .
                "*" . "AC" .
                "*" . $claimId .
                "~\n";
        }

        $patientpaid = $claim->patientPaidAmount();
        if ($patientpaid != 0) {
            ++$edicount;
            $out .= "AMT" .     // Patient paid amount. Page 190/220.
                "*" . "F5" .
                "*" . $patientpaid .
                "~\n";
        }

        // Segment REF*4N (Service Authorization Exception Code) omitted.
        // Segment REF*F5 (Mandatory Medicare Crossover Indicator) omitted.

        if ($claim->mammographyCertNumber() !== '') {
            // The service facility's FDA certification number; Medicare requires it on a mammogram.
            ++$edicount;
            $out .= "REF" .     // Mammography Certification Number
                "*" . "EW" .
                "*" . $claim->mammographyCertNumber() .
                "~
";
        }

        // Segment REF*9F (Referral Number) omitted.

        if ($claim->priorAuth()) {
            ++$edicount;
            $out .= "REF" .     // Prior Authorization Number
                "*" . "G1" .
                "*" . $claim->priorAuth() .
                "~\n";
        }

        // An original claim to a payer that has already paid on the encounter is processed as a new one.
        $paidOriginal = $claim->paidOriginal();
        if ($paidOriginal !== null) {
            $log .= $paidOriginal->logLine() . "\n";
        }

        // Segment REF*F8 Payer Claim Control Number for claim re-submission,
        // from Misc Billing Options or else the payer's last 835.
        $icnResubmissionNumber = $claim->icnResubmissionNumber();
        if (strlen($icnResubmissionNumber) > 3) {
            ++$edicount;
            $out .= "REF" .
                "*" . "F8" .
                "*" . $icnResubmissionNumber .
                "~\n";
        }

        if ($claim->cliaCode() && ($claim->claimType() === 'MB' || $claim->hasLabService() || $presentation?->isCliaNumberRequested())) {
            // Medicare Part B always receives the service facility's certificate. Other payers receive it for a
            // CLIA-covered procedure in the Laboratory service category or on an explicit presentation request.
            ++$edicount;
            $out .= "REF" .     // Clinical Laboratory Improvement Amendment Number
                "*" . "X4" .
                "*" . $claim->cliaCode() .
                "~\n";
        }

        // Segment REF*9A (Repriced Claim Number) omitted.
        // Segment REF*9C (Adjusted Repriced Claim Number) omitted.
        // Segment REF*LX (Investigational Device Exemption Number) omitted.
        // Segment REF*D9 (Claim Identifier for Transmission Intermediaries) omitted.
        // Segment REF*EA (Medical Record Number) omitted.
        // Segment REF*P4 (Demonstration Project Identifier) omitted.
        // Segment REF*1J (Care Plan Oversight) omitted.
        // Segment K3 (File Information) omitted.
        if ($claim->additionalNotes()) {
            // Claim note.
            ++$edicount;
            $out .= "NTE" .     // comments box 19
                "*" . "ADD" .
                "*" . $claim->additionalNotes() .
                "~\n";
        }

        // Segment CR1 (Ambulance Transport Information) omitted.
        // Segment CR2 (Spinal Manipulation Service Information) omitted.
        // Segment CRC (Ambulance Certification) omitted.
        // Segment CRC (Patient Condition Information: Vision) omitted.
        // Segment CRC (Homebound Indicator) omitted.
        // Segment CRC (EPSDT Referral).
        if ($claim->epsdtFlag()) {
            ++$edicount;
            $out .= "CRC" .
                "*" . "ZZ" .
                "*" . "Y" .
                "*" . $claim->medicaidReferralCode() .
                "~\n";
        }

        // Diagnoses, up to $max_per_seg per HI segment.
        $max_per_seg = 12;
        $da = $claim->diagArray();
        $diag_type_code = $claim->diagtype == "ICD9" ? 'BK' : 'ABK';
        $tmp = 0;
        foreach ($da as $diag) {
            if ($tmp % $max_per_seg == 0) {
                if ($tmp) {
                    $out .= "~\n";
                }
                ++$edicount;
                $out .= "HI";         // Health Diagnosis Codes
            }
            $out .= "*" . $diag_type_code . ":" . $diag;
            $diag_type_code = $claim->diagtype == "ICD9" ? 'BF' : 'ABF';
            ++$tmp;
        }

        if ($tmp) {
            $out .= "~\n";
        }

        // Segment HI*BP (Anesthesia Related Procedure) omitted.
        // Segment HI*BG (Condition Information) omitted.
        // Segment HCP (Claim Pricing/Repricing Information) omitted.
        if ($claim->referrer ?? null) {
            // Medicare requires referring provider's name and NPI.
            ++$edicount;
            $out .= "NM1" .     // Loop 2310A Referring Provider
                "*" . "DN" .
                "*" . "1" .
                "*";
            if ($claim->referrerLastName()) {
                $out .= $claim->referrerLastName();
            } else {
                $log .= "*** Missing referrer last name.\n";
            }
            $out .= "*";
            if ($claim->referrerFirstName()) {
                $out .= $claim->referrerFirstName();
            } else {
                $log .= "*** Missing referrer first name.\n";
            }
            $out .= "*" .
                $claim->referrerMiddleName() .
                "*" .
                "*";
            if ($claim->referrerNPI()) {
                $out .=
                    "*" . "XX" .
                    "*" . $claim->referrerNPI();
            } else {
                $log .= "*** Referring provider has no NPI.\n";
            }
            $out .= "~\n";
        }

        // Per the implementation guide lines, only include this information if it is different
        // than the Loop 2010AA information
        if ($claim->providerNPIValid() && ($claim->billingFacilityNPI() !== $claim->providerNPI())) {
            ++$edicount;
            $out .= "NM1" .       // Loop 2310B Rendering Provider
                "*" . "82" .
                "*" . "1" .
                "*";
            if ($claim->providerLastName()) {
                $out .= $claim->providerLastName();
            } else {
                $log .= "*** Missing provider last name.\n";
            }
            $out .= "*";
            if ($claim->providerFirstName()) {
                $out .= $claim->providerFirstName();
            } else {
                $log .= "*** Missing provider first name.\n";
            }
            $out .= "*" .
                $claim->providerMiddleName() .
                "*" .
                "*";
            if ($claim->providerNPI()) {
                $out .=
                    "*" . "XX" .
                    "*" . $claim->providerNPI();
            } else {
                $log .= "*** Rendering provider has no NPI.\n";
            }
            $out .= "~\n";

            if ($claim->providerTaxonomy()) {
                ++$edicount;
                $out .= "PRV" .
                    "*" . "PE" . // Performing provider
                    "*" . "PXC" .
                    "*" . $claim->providerTaxonomy() .
                    "~\n";
            } else {
                $log .= "*** Performing provider has no taxonomy code.\n";
            }
        }

        if (!$claim->providerNPIValid()) {
            // If the loop was skipped because the provider NPI was invalid, generate a warning for the log.
            $log .= "*** Skipping 2310B because " . $claim->providerLastName() .
                "," . $claim->providerFirstName() . " has invalid NPI.\n";
        }

        if (!$claim->providerNPI() && in_array($claim->providerNumberType(), ['0B', '1G', 'G2', 'LU'])) {
            if ($claim->providerNumber()) {
                ++$edicount;
                $out .= "REF" .
                    "*" . $claim->providerNumberType() .
                    "*" . $claim->providerNumber() .
                    "~\n";
            }
        }
        // End of Loop 2310B

        // Loop 2310C is omitted in the case of home visits (POS=12)
        // and when the service facility is the billing facility
        if ($claim->facilityPOS() != 12 && ($claim->billing_facility['id'] != $claim->facility['id'])) {
            ++$edicount;
            $out .= "NM1" .       // Loop 2310C Service Location
                "*" . "77" .
                "*" . "2";
            $facilityName = substr((string) $claim->facilityName(), 0, 60);
            if ($claim->facilityName() || $claim->facilityNPI() || $claim->facilityETIN()) {
                $out .=
                    "*" . $facilityName;
            } else {
                $log .= "*** Check for invalid facility name, NPI, and/or tax id.\n";
            }
            if ($claim->facilityNPI() || $claim->facilityETIN()) {
                $out .=
                    "*" .
                    "*" .
                    "*" .
                    "*";
                if ($claim->facilityNPI()) {
                    $out .=
                        "*" . "XX" . "*" . $claim->facilityNPI();
                } else {
                    $out .=
                        "*" . "24" . "*" . $claim->facilityETIN();
                }
                if (!$claim->facilityNPI()) {
                    $log .= "*** Service location has no NPI.\n";
                }
            }

            $out .= "~\n";
            if ($claim->facilityStreet()) {
                ++$edicount;
                $out .= "N3" .
                    "*" . $claim->facilityStreet() .
                    "~\n";
            } else {
                $log .= "*** Missing service facility street.\n";
            }

            ++$edicount;
            $out .= "N4" .
                "*";
            if ($claim->facilityCity()) {
                $out .= $claim->facilityCity();
            } else {
                $log .= "*** Missing service facility city.\n";
            }
            $out .= "*";
            if ($claim->facilityState()) {
                $out .= $claim->facilityState();
            } else {
                $log .= "*** Missing service facility state.\n";
            }
            $out .= "*";
            if (self::nineDigitZipApplies($claim->facilityCountry(), (string) $claim->facilityZip())) {
                $log .= self::SERVICE_ZIP_LOG . "\n";
            }
            if (self::foreignPostalLosesLetters($claim->facilityCountry(), $claim->facilityPostalCode())) {
                $log .= self::SERVICE_POSTAL_LOSS_LOG . "\n";
            }
            $out .= $claim->facilityZip();
            $out .= "~\n";
        }
        // Segment REF (Service Facility Location Secondary Identification) omitted.
        // Segment PER (Service Facility Contact Information) omitted.

        // Loop 2310D, Supervising Provider
        if (! empty($claim->supervisorLastName())) {
            ++$edicount;
            $out .= "NM1" .
                "*" . "DQ" . // Supervising Physician
                "*" . "1" .  // Person
                "*" . $claim->supervisorLastName() .
                "*" . $claim->supervisorFirstName() .
                "*" . $claim->supervisorMiddleName() .
                "*" .   // NM106 not used
                "*";    // Name Suffix not used
            if ($claim->supervisorNPI()) {
                $out .=
                    "*" . "XX" .
                    "*" . $claim->supervisorNPI();
            } else {
                $log .= "*** Supervising Provider has no NPI.\n";
            }
            $out .= "~\n";

            if ($claim->supervisorNumber()) {
                ++$edicount;
                $out .= "REF" .
                    "*" . $claim->supervisorNumberType() .
                    "*" . $claim->supervisorNumber() .
                    "~\n";
            }
        }

        // Segments NM1*PW, N3, N4 (Ambulance Pick-Up Location) omitted.
        // Segments NM1*45, N3, N4 (Ambulance Drop-Off Location) omitted.

        // Loops 2320 and 2330, other subscriber/payer information.
        // Remember that insurance index 0 is always for the payer being billed
        // by this claim, and 1 and above are always for the "other" payers.

        for ($ins = 1; $ins < $claim->payerCount(); ++$ins) {
            $tmp1 = $claim->claimType($ins);

            // if the ins is unassigned don't include this SBR/OI loop
            if ($tmp1 === '09') {
                continue;
            }

            $tmp2 = 'C1'; // Here a kludge. See page 321.
            if ($tmp1 === 'CI') {
                $tmp2 = 'C1';
            }
            if ($tmp1 === 'AM') {
                $tmp2 = 'AP';
            }
            if ($tmp1 === 'HM') {
                $tmp2 = 'HM';
            }
            if ($tmp1 === 'MB') {
                $tmp2 = 'MB';
            }
            if ($tmp1 === 'MC') {
                $tmp2 = 'MC';
            }
            if ($tmp1 === '09') {
                $tmp2 = 'PP';
            }

            ++$edicount;
            $out .= "SBR" . // Loop 2320, Subscriber Information - page 297/318
                "*" . $claim->payerSequence($ins) .
                "*" . $claim->insuredRelationship($ins) .
                "*" . $claim->groupNumber($ins) .
                "*" . ($claim->groupNumber() ? '' : $claim->groupName()) .
                "*" . $claim->insuredTypeCode($ins) .
                "*" .
                "*" .
                "*" .
                "*" . $claim->claimType($ins) .
                "~\n";

            if ($claim->secondaryMedicareTypeMissing($ins)) {
                $log .= self::MSP_TYPE_LOG . "\n";
            }

            // Things that apply only to previous payers, not future payers.
            if ($claim->payerSequence($ins) < $claim->payerSequence()) {
                // Generate claim-level adjustments.
                $aarr = $claim->payerAdjustments($ins);
                foreach ($aarr as $a) {
                    ++$edicount;
                    $out .= "CAS" . // Previous payer's claim-level adjustments. Page 301/323.
                        "*" . $a[1] .
                        "*" . $a[2] .
                        "*" . $a[3] .
                        "~\n";
                }

                $payerpaid = $claim->payerTotals($ins);
                ++$edicount;
                $out .= "AMT" . // Previous payer's paid amount. Page 307/332.
                    "*" . "D" .
                    "*" . $payerpaid[1] .
                    "~\n";
                // Segment AMT*A8 (COB Total Non-Covered Amount) omitted.
                // Segment AMT*EAF (Remaining Patient Liability) omitted.
            }   // End of things that apply only to previous payers.

            ++$edicount;
            $out .= "OI" .  // Other Insurance Coverage Information. Page 310/344.
                "*" .
                "*" .
                "*" . ($claim->billingFacilityAssignment($ins) ? 'Y' : 'N') .
                // For this next item, the 5010 example in the spec does not match its
                // description.  So this might be wrong.
                "*" .
                "*" .
                "*" .
                "Y" .
                "~\n";

            // Segment MOA (Medicare Outpatient Adjudication) omitted.
            ++$edicount;
            $out .= "NM1" . // Loop 2330A Subscriber info for other insco. Page 315/350.
                "*" . "IL" .
                "*" . "1" .
                "*";
            if ($claim->insuredLastName($ins)) {
                $out .= $claim->insuredLastName($ins);
            } else {
                $log .= "*** Missing other insco insured last name.\n";
            }
            $out .= "*";
            if ($claim->insuredFirstName($ins)) {
                $out .= $claim->insuredFirstName($ins);
            } else {
                $log .= "*** Missing other insco insured first name.\n";
            }
            $out .= "*" .
                $claim->insuredMiddleName($ins) .
                "*" .
                "*" .
                "*" . "MI" .
                "*";
            if ($claim->policyNumber($ins)) {
                $out .= $claim->policyNumber($ins);
            } else {
                $log .= "*** Missing other insco policy number.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N3" .
                "*";
            if ($claim->insuredStreet($ins)) {
                $out .= $claim->insuredStreet($ins);
            } else {
                $log .= "*** Missing other insco insured street.\n";
            }
            $out .= "~\n";

            ++$edicount;
            $out .= "N4" .
                "*";
            if ($claim->insuredCity($ins)) {
                $out .= $claim->insuredCity($ins);
            } else {
                $log .= "*** Missing other insco insured city.\n";
            }
            $out .= "*";
            if ($claim->insuredState($ins)) {
                $out .= $claim->insuredState($ins);
            } else {
                $log .= "*** Missing other insco insured state.\n";
            }
            $out .= "*";
            if (
                strlen((string) $claim->insuredZip($ins)) != 5 && strlen((string) $claim->insuredZip($ins)) != 9
            ) {
                $log .= "*** Other insco insured zip is not 5 or 9 digits.\n";
            }

            $out .= $claim->x12Zip($claim->insuredZip($ins));
            $out .= "~\n";

            // Segment REF (Other Subscriber Secondary Identification) omitted.
            ++$edicount;
            $payerName = substr((string) $claim->payerName($ins), 0, 60);
            $out .= "NM1" . // Loop 2330B Payer info for other insco. Page 322/359.
                "*" . "PR" .
                "*" . "2" .
                "*";
            if ($payerName) {
                $out .= $payerName;
            } else {
                $log .= "*** Missing other insco payer name.\n";
            }
            $out .= "*" .
                "*" .
                "*" .
                "*" .
                "*" . "PI" .
                "*";
            if ($claim->payerID($ins)) {
                $out .= $claim->payerID($ins);
            } else {
                $log .= "*** Missing other insco payer id.\n";
            }
            $out .= "~\n";

            if ($claim->hasPayerAddress($ins)) {
                ++$edicount;
                $out .= "N3" .
                    "*" . $claim->payerStreet($ins) .
                    "~\n";

                ++$edicount;
                $out .= "N4" .
                    "*" . $claim->payerCity($ins) .
                    "*" . $claim->payerState($ins) .
                    "*" . $claim->x12Zip($claim->payerZip($ins)) .
                    "~\n";
            } else {
                if (!$claim->payerStreet($ins)) {
                    $log .= "*** Missing other insco street.\n";
                }
                if (!$claim->payerCity($ins)) {
                    $log .= "*** Missing other insco city.\n";
                }
                if (!$claim->payerState($ins)) {
                    $log .= "*** Missing other payer state.\n";
                }
                if (!in_array(strlen((string) $claim->payerZip($ins)), [5, 9], true)) {
                    $log .= "*** Other payer zip is not 5 or 9 digits.\n";
                }
                $log .= "*** Other payer address is incomplete (street, city, state and a 5 or 9 digit zip are needed): N3/N4 omitted.\n";
            }

            // Segment DTP*573 (Claim Check or Remittance Date). Used only when this
            // payer's adjudication is not reported by service line in loop 2430,
            // which carries its own DTP*573.
            $otherPayerAdjudicationDate = $claim->hasLineAdjudication($ins)
                ? ''
                : $claim->otherPayerAdjudicationDate($ins);
            if ($otherPayerAdjudicationDate) {
                ++$edicount;
                $out .= "DTP" .
                    "*" . "573" .
                    "*" . "D8" .
                    "*" . $otherPayerAdjudicationDate .
                    "~\n";
            }

            // Segment REF (Other Payer Secondary Identifier) omitted.
            // Segment REF*G1 (Other Payer Prior Authorization Number) omitted.
            // Segment REF*9F (Other Payer Referral Number) omitted.
            // Segment REF*T4 (Other Payer Claim Adjustment Indicator) omitted.

            // Segment REF*F8 (Other Payer Claim Control Number).  Per the
            // implementation guide this is the last REF of loop 2330B, so it
            // must follow DTP*573 and the REFs above.
            $otherPayerClaimControlNumber = $claim->otherPayerClaimControlNumber($ins);
            if ($otherPayerClaimControlNumber) {
                ++$edicount;
                $out .= "REF" .
                    "*" . "F8" .
                    "*" . $otherPayerClaimControlNumber .
                    "~\n";
            }

            // Segment NM1 (Other Payer Referring Provider) omitted.
            // Segment REF (Other Payer Referring Provider Secondary Identification) omitted.
            // Segment NM1 (Other Payer Rendering Provider) omitted.
            // Segment REF (Other Payer Rendering Provider Secondary Identification) omitted.
            // Segment NM1 (Other Payer Service Facility Location) omitted.
            // Segment REF (Other Payer Service Facility Location Secondary Identification) omitted.
            // Segment NM1 (Other Payer Supervising Provider) omitted.
            // Segment REF (Other Payer Supervising Provider Secondary Identification) omitted.
            // Segment NM1 (Other Payer Billing Provider) omitted.
            // Segment REF (Other Payer Billing Provider Secondary Identification) omitted.
        } // End loops 2320/2330*.

        $loopcount = 0;

        // Loop 2400 Procedure Loop.
        //

        for ($prockey = 0; $prockey < $proccount; ++$prockey) {
            ++$loopcount;
            ++$edicount;
            $out .= "LX" .      // Segment LX, Service Line. Page 398.
                "*" . $loopcount .
                "~\n";

            ++$edicount;
            $out .= "SV1" .     // Segment SV1, Professional Service. Page 400.
                "*" . "HC:" . $claim->cptKey($prockey);

                // need description of service for NOC items
            if ($claim->cptNOC($prockey)) {
                $out .= ":::::" . $claim->cptDescription($prockey);
            }

            $out .= "*" . sprintf('%.2f', $claim->cptCharges($prockey)) .
            "*" . "UN" .
            "*" . $claim->cptUnits($prockey) .
            "*" .
            "*" .
            "*";

            $dia = $claim->diagIndexArray($prockey);
            $i = 0;
            foreach ($dia as $dindex) {
                if ($i) {
                    $out .= ':';
                }

                $out .= $dindex;
                if (++$i >= 4) {
                    break;
                }
            }

            // needed for epstd
            if ($claim->epsdtFlag()) {
                $out .= "*" .
                    "*" .
                    "*" .
                    "*" . "Y" .
                    "~\n";
            } else {
                $out .= "~\n";
            }

            if ($claim->cptLacksCharge($prockey)) {
                $log .= "*** Procedure '" . $claim->cptKey($prockey) . "' has no charges!\n";
            }

            if (empty($dia)) {
                $log .= "*** Procedure '" . $claim->cptKey($prockey) . "' is not justified!\n";
            }

            // Segment SV5 (Durable Medical Equipment Service) omitted.
            // Segment PWK01 (Line Supplemental Information) omitted.
            // Segment CR1 (Ambulance Transport Information) omitted.
            // Segment CR3 (Durable Medical Equipment Certification) omitted.
            // Segment CRC (Ambulance Certification) omitted.
            // Segment CRC (Hospice Employee Indicator) omitted.
            // Segment CRC (Condition Indicator / Durable Medical Equipment) omitted.

            ++$edicount;
            $out .= "DTP" .     // Date of Service. Page 435.
                "*" . "472" .
                "*" . "D8" .
                "*" . $claim->serviceDate() .
                "~\n";

            // The REF segments of loop 2400 come before its NTE.
            $lineItemControlNumber = $claim->lineItemControlNumber($prockey);
            if ($lineItemControlNumber !== '') {
                ++$edicount;
                $out .= "REF" .     // Line Item Control Number.
                    "*" . "6R" .
                    "*" . $lineItemControlNumber .
                    "~\n";
            }

            $testnote = rtrim((string) $claim->cptNotecodes($prockey));
            if (!empty($testnote)) {
                ++$edicount;
                $out .= "NTE" .     // Explain Unusual Circumstances.
                    "*" . "ADD" .
                    "*" . $claim->cptNotecodes($prockey) .
                    "~\n";
            }

            // Segment DTP*471 (Prescription Date) omitted.
            // Segment DTP*607 (Revision/Recertification Date) omitted.
            // Segment DTP*463 (Begin Therapy Date) omitted.
            // Segment DTP*461 (Last Certification Date) omitted.
            // Segment DTP*304 (Last Seen Date) omitted.
            // Segment DTP (Test Date) omitted.
            // Segment DTP*011 (Shipped Date) omitted.
            // Segment DTP*455 (Last X-Ray Date) omitted.
            // Segment DTP*454 (Initial Treatment Date) omitted.
            // Segment QTY (Ambulance Patient Count) omitted.
            // Segment QTY (Obstetric Anesthesia Additional Units) omitted.
            // Segment MEA (Test Result) omitted.
            // Segment CN1 (Contract Information) omitted.
            // Segment REF*9B (Repriced Line Item Reference Number) omitted.
            // Segment REF*9D (Adjusted Repriced Line Item Reference Number) omitted.
            // Segment REF*G1 (Prior Authorization) omitted.
            // Segment REF*EW (Mammography Certification Number) omitted.
            // Segment REF*X4 (CLIA Number) omitted.
            // Segment REF*F4 (Referring CLIA Facility Identification) omitted.
            // Segment REF*BT (Immunization Batch Number) omitted.
            // Segment REF*9F (Referral Number) omitted.
            // Segment AMT*T (Sales Tax Amount) omitted.
            // Segment AMT*F4 (Postage Claimed Amount) omitted.
            // Segment K3 (File Information) omitted.
            // Segment NTE (Line Note) omitted.
            // Segment NTE (Third Party Organization Notes) omitted.
            // Segment PS1 (Purchased Service Information) omitted.
            // Segment HCP (Line Pricing/Repricing Information) omitted.

            // Loop 2410, Drug Information. Medicaid insurers seem to want this
            // with HCPCS codes.
            //
            $ndc = $claim->cptNDCID($prockey);

            if ($ndc) {
                ++$edicount;
                $out .= "LIN" . // Drug Identification. Page 500+ (Addendum pg 71).
                    "*" .         // Per addendum, LIN01 is not used.
                    "*" . "N4" .
                    "*" . $ndc .
                    "~\n";

                if (!preg_match('/^\d\d\d\d\d-\d\d\d\d-\d\d$/', (string) $ndc, $tmp) && !preg_match('/^\d{11}$/', (string) $ndc)) {
                    $log .= "*** NDC code '$ndc' has invalid format!\n";
                }

                ++$edicount;
                $out .= "CTP" . // Drug Pricing. Page 500+ (Addendum pg 74).
                    "*" .
                    "*" .
                    "*" .
                    "*" . $claim->cptNDCQuantity($prockey) .
                    "*" . $claim->cptNDCUOM($prockey) .
                    // Note: 5010 documents "ME" (Milligrams) as an additional unit of measure.
                    "~\n";

                // Segment REF (Prescription or Compound Drug Association Number) omitted.
            }


            // Loop 2420A, Rendering Provider (service-specific).
            // Used if the rendering provider for this service line is different
            // from that in loop 2310B.

            if ($claim->providerNPI() != $claim->providerNPI($prockey)) {
                ++$edicount;
                $out .= "NM1" .       // Loop 2420A Rendering Provider
                    "*" . "82" .
                    "*" . "1" .
                    "*" . $claim->providerLastName($prockey) .
                    "*" . $claim->providerFirstName($prockey) .
                    "*" . $claim->providerMiddleName($prockey) .
                    "*" .
                    "*";
                if ($claim->providerNPI($prockey)) {
                    $out .=
                        "*" . "XX" .
                        "*" . $claim->providerNPI($prockey);
                } else {
                    $log .= "*** Rendering provider has no NPI.\n";
                }
                $out .= "~\n";

                // Segment PRV*PE (Rendering Provider Specialty Information) .

                if ($claim->providerTaxonomy($prockey)) {
                    ++$edicount;
                    $out .= "PRV" .
                        "*" . "PE" . // PErforming provider
                        "*" . "PXC" .
                        "*" . $claim->providerTaxonomy($prockey) .
                        "~\n";
                }

                // Segment REF (Rendering Provider Secondary Identification).
                // REF*1C is required here for the Medicare provider number if NPI was
                // specified in NM109.  Not sure if other payers require anything here.

                if ($claim->providerNumberType($prockey) == "G2") {
                    ++$edicount; $out .= "REF" . "*" . $claim->providerNumberType($prockey) .
                        "*" . $claim->providerNumber($prockey) . "~\n";
                }
            } // end provider exception

            // Segment NM1 (Loop 2420B Purchased Service Provider Name) omitted.
            // Segment REF (Loop 2420B Purchased Service Provider Secondary Identification) omitted.
            // Segment NM1,N3,N4 (Loop 2420C Service Facility Location) omitted.
            // Segment REF (Loop 2420C Service Facility Location Secondary Identification) omitted.
            // Segment NM1 (Loop 2420D Supervising Provider Name) omitted.
            // Segment REF (Loop 2420D Supervising Provider Secondary Identification) omitted.

            // Loop 2420E, Ordering Provider: the charge's own (billing.ordering_provider_id)
            // when it has one, else the encounter's.
            $lineOrderer = $claim->lineOrderingProvider($prockey);
            if ($lineOrderer === null && $claim->lineOrderingProviderIsMissing($prockey)) {
                $log .= "*** The ordering provider chosen for procedure '" . $claim->cptKey($prockey)
                    . "' no longer exists, so the claim does not name it.\n";
            }
            if ($lineOrderer !== null) {
                ++$edicount;
                $out .= self::lineProviderName('DK', $lineOrderer);
                if ($lineOrderer->lastName === '') {
                    $log .= "*** Ordering provider of procedure '" . $claim->cptKey($prockey) . "' has no last name.\n";
                }
                if ($lineOrderer->npi === '') {
                    $log .= "*** Ordering provider of procedure '" . $claim->cptKey($prockey) . "' has no NPI.\n";
                }
                if ($lineOrderer->hasAddress()) {
                    ++$edicount;
                    $out .= "N3" . "*" . $lineOrderer->street . "~\n";
                    ++$edicount;
                    $out .= "N4" . "*" . $lineOrderer->city . "*" . $lineOrderer->state . "*" . $lineOrderer->zip . "~\n";
                }
            } elseif ($claim->orderer ?? null) {
                ++$edicount;
                $out .= "NM1" .
                    "*" . "DK" .
                    "*" . "1" .
                    "*" .  $claim->ordererLastName() . '*' . $claim->ordererFirstName() .
                    "*" .
                    "*" .
                    "*" .
                    "*" . "XX" .
                    "*" . $claim->ordererNPI() . "~\n";
                // N3 and N4 are optional here, and an ordering provider from the address
                // book often has no address: a segment without data elements is invalid.
                if ($claim->hasOrdererAddress()) {
                    ++$edicount;
                    $out .= "N3" . "*" . $claim->ordererStreet() . "~\n";
                    ++$edicount;
                    $out .= "N4" . "*" . $claim->ordererCity() . "*" .
                        $claim->ordererState() . "*" . $claim->x12Zip($claim->ordererZip()) . "~\n";
                }
            }

            // Loop 2420F, Referring Provider: a charge referred by another provider than the
            // claim's (loop 2310A) names its own (billing.referring_provider_id).
            $lineReferrer = $claim->lineReferringProvider($prockey);
            if ($lineReferrer === null && $claim->lineReferringProviderIsMissing($prockey)) {
                $log .= "*** The referring provider chosen for procedure '" . $claim->cptKey($prockey)
                    . "' no longer exists, so the claim does not name it.\n";
            }
            if ($lineReferrer !== null) {
                ++$edicount;
                $out .= self::lineProviderName('DN', $lineReferrer);
                if ($lineReferrer->lastName === '') {
                    $log .= "*** Referring provider of procedure '" . $claim->cptKey($prockey) . "' has no last name.\n";
                }
                if ($lineReferrer->npi === '') {
                    $log .= "*** Referring provider of procedure '" . $claim->cptKey($prockey) . "' has no NPI.\n";
                }
            }

            // Segment REF (Referring Provider Secondary Identification) omitted.
            // Segments NM1*PW, N3, N4 (Ambulance Pick-Up Location) omitted.
            // Segments NM1*45, N3, N4 (Ambulance Drop-Off Location) omitted.

            // Loop 2430, adjudication by previous payers.

            for ($ins = 1; $ins < $claim->payerCount(); ++$ins) {
                if ($claim->payerSequence($ins) > $claim->payerSequence()) {
                    continue; // payer is future, not previous
                }

                $payerpaid = $claim->payerTotals($ins, $claim->cptKey($prockey));
                $aarr = $claim->payerAdjustments($ins, $claim->cptKey($prockey));

                if ($payerpaid[1] == 0 && !count($aarr)) {
                    $log .= "*** Procedure '" . $claim->cptKey($prockey) .
                        "' has no payments or adjustments from previous payer!\n";
                    continue;
                }

                ++$edicount;
                $out .= "SVD" . // Service line adjudication. Page 554.
                    "*" . $claim->payerID($ins) .
                    "*" . $payerpaid[1] .
                    "*" . "HC:" . $claim->cptKey($prockey) .
                    "*" .
                    "*" . $claim->cptUnits($prockey) .
                    "~\n";

                $tmpdate = $payerpaid[0];
                $cas = $claim->getLineItemAdjustments($aarr);

                // $key is the group code or payer_paid_date
                foreach ($cas as $key => $value) {
                    if ($key == 'payer_paid_date') {
                        if (!$tmpdate) {
                            $tmpdate = $value;
                        }
                        continue;
                    }

                    $out .= "CAS" .
                        "*" .
                        $key . "*";
                    $size = count($value);
                    $cntr = 0;
                    // $k is the reason code
                    // $v is the amount
                    foreach ($value as $k => $v) {
                        $cntr++;
                        $out .= $k .
                            "*" .
                            $v;
                        if ($cntr < $size) {
                            $out .= "*" .
                                "*";
                        }
                    }
                    $out .= "~\n";
                    ++$edicount;
                }

                if ($tmpdate) {
                    ++$edicount;
                    $out .= "DTP" . // Previous payer's line adjustment date. Page 493/566.
                        "*" . "573" .
                        "*" . "D8" .
                        "*" . $tmpdate .
                        "~\n";
                }

                // Segment AMT*EAF (Remaining Patient Liability) omitted.
                // Segment LQ (Form Identification Code) omitted.
                // Segment FRM (Supporting Documentation) omitted.
            } // end loop 2430
        } // end this procedure

        if (
            $SEFLAG == true
            || !OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')
        ) {
            ++$edicount;
            $out .= "SE" .        // SE Trailer
            "*" . $edicount .
            "*" . "0021" .
            "~\n";
        }

        $out .= "GE" .        // GE Trailer
            "*" . "1" .
            "*" . "1" .
            "~\n";

        $out .= "IEA" .       // IEA Trailer
            "*" . "1" .
            "*" . "000000001" .
            "~\n";

        // Remove any trailing empty fields (delimiters) from each segment.
        $out = preg_replace('/\*+~/', '~', $out) ?? $out;

        $log .= "\n";
        return $out;
    }

    /**
     * A short ZIP is logged for a blank country, the United States, or a US territory.
     *
     * Puerto Rico, Guam, American Samoa, the Northern Mariana Islands, and the
     * US Virgin Islands use a USPS ZIP. A named country outside that list does not.
     */
    private static function nineDigitZipApplies(string $country, string $zip): bool
    {
        if (strlen($zip) === 9) {
            return false;
        }
        $letters = self::countryLetters($country);
        if ($letters === '') {
            return true;
        }

        return self::isUnitedStates($letters);
    }

    /**
     * A named country outside the United States and its territories whose stored
     * postal code contains a letter. Digit reduction drops that letter. This
     * generator does not send N404, so the stored code is not what goes out.
     */
    private static function foreignPostalLosesLetters(string $country, string $postal): bool
    {
        if (preg_match('/\p{L}/u', $postal) !== 1) {
            return false;
        }
        $letters = self::countryLetters($country);
        if ($letters === '') {
            return false;
        }

        return !self::isUnitedStates($letters);
    }

    private static function countryLetters(string $country): string
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $country) ?? '';

        return mb_strtoupper($letters, 'UTF-8');
    }

    /**
     * @param non-empty-string $letters country with punctuation and spaces removed
     */
    private static function isUnitedStates(string $letters): bool
    {
        return in_array($letters, self::UNITED_STATES_POSTAL, true);
    }

    /**
     * NM1 of a provider one service line names: DK ordering (loop 2420E), DN referring
     * (loop 2420F). NM108 and NM109 go together, so both are left out without an NPI.
     */
    private static function lineProviderName(string $qualifier, ClaimLineProvider $provider): string
    {
        return "NM1" .
            "*" . $qualifier .
            "*" . "1" .
            "*" . $provider->lastName .
            "*" . $provider->firstName .
            "*" . $provider->middleName .
            "*" .
            "*" .
            ($provider->npi === '' ? '' : "*" . "XX" . "*" . $provider->npi) .
            "~\n";
    }
    private static function applyPresentation(Claim $claim, ProfessionalClaimPresentationEvent $event, string &$log): void
    {
        $applied = false;
        if (is_array($claim->patient_data)) {
            foreach (PatientPresentationField::cases() as $field) {
                $value = $event->patientText($field);
                if ($value === null) {
                    continue;
                }
                $column = match ($field) {
                    PatientPresentationField::FirstName => 'fname',
                    PatientPresentationField::MiddleName => 'mname',
                    PatientPresentationField::LastName => 'lname',
                    PatientPresentationField::Street => 'street',
                    PatientPresentationField::City => 'city',
                };
                $claim->patient_data[$column] = $value;
                $applied = true;
            }
        }
        $payers = is_array($claim->payers) ? $claim->payers : [];
        $changedPayers = false;
        foreach ($payers as $index => $payer) {
            if (!is_array($payer) || !is_array($payer['data'] ?? null)) {
                continue;
            }
            $policy = $payer['data']['id'] ?? null;
            if (!is_int($policy) && (!is_string($policy) || !ctype_digit($policy))) {
                continue;
            }
            $changes = [];
            foreach (SubscriberPresentationField::cases() as $field) {
                $change = $event->subscriberText((int) $policy, $field);
                if ($change === null) {
                    continue;
                }
                $column = match ($field) {
                    SubscriberPresentationField::FirstName => 'subscriber_fname',
                    SubscriberPresentationField::MiddleName => 'subscriber_mname',
                    SubscriberPresentationField::LastName => 'subscriber_lname',
                    SubscriberPresentationField::Street => 'subscriber_street',
                    SubscriberPresentationField::City => 'subscriber_city',
                    SubscriberPresentationField::Employer => 'subscriber_employer',
                };
                if (($payer['data'][$column] ?? '') !== $change->expected) {
                    $log .= "Skipped subscriber presentation overrides: source value changed.\n";
                    continue 2;
                }
                $changes[$column] = $change->replacement;
            }
            if ($changes !== []) {
                $payer['data'] = array_replace($payer['data'], $changes);
                $payers[$index] = $payer;
                $changedPayers = true;
                $applied = true;
            }
        }
        if ($changedPayers) {
            $claim->payers = $payers;
        }
        if ($applied) {
            $log .= "Applied claim presentation overrides.\n";
        }
    }
}
