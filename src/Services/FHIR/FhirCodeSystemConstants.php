<?php

/**
 * FhirCodeSystemUris.php
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\FHIR;

class FhirCodeSystemConstants
{
    const SNOMED_CT = "http://snomed.info/sct";
    const NUCC_PROVIDER = "http://nucc.org/provider-taxonomy";
    const DATA_ABSENT_REASON_EXTENSION = "http://hl7.org/fhir/StructureDefinition/data-absent-reason";
    const DATA_ABSENT_REASON_CODE_SYSTEM = "http://terminology.hl7.org/CodeSystem/data-absent-reason";

    // @see http://hl7.org/fhir/R4/valueset-immunization-status-reason.html
    const IMMUNIZATION_STATUS_REASON = "http://hl7.org/fhir/ValueSet/immunization-status-reason";

    const IMMUNIZATION_OBJECTION_REASON = "http://terminology.hl7.org/CodeSystem/v3-ActReason";
    const UNITS_OF_MEASURE = "http://unitsofmeasure.org";

    const PROVIDER_NPI = "http://hl7.org/fhir/sid/us-npi";

    const HL7_SYSTEM_CAREPLAN_CATEGORY = "http://hl7.org/fhir/us/core/CodeSystem/careplan-category";

    const LOINC = "http://loinc.org";

    const HL7_OBSERVATION_CATEGORY = "http://terminology.hl7.org/CodeSystem/observation-category";

    // Displays for HL7_OBSERVATION_CATEGORY codes. A coding's display must match the code system's.
    const HL7_OBSERVATION_CATEGORY_DISPLAYS = [
        'social-history' => 'Social History',
        'vital-signs' => 'Vital Signs',
        'imaging' => 'Imaging',
        'laboratory' => 'Laboratory',
        'procedure' => 'Procedure',
        'survey' => 'Survey',
        'exam' => 'Exam',
        'therapy' => 'Therapy',
        'activity' => 'Activity',
    ];

    // @see https://www.hl7.org/fhir/us/core/ValueSet-us-core-documentreference-category.html
    const DOCUMENT_REFERENCE_CATEGORY = "http://hl7.org/fhir/us/core/CodeSystem/us-core-documentreference-category";

    // @see https://terminology.hl7.org/1.0.0//CodeSystem-v3-NullFlavor.html
    const HL7_NULL_FLAVOR = "http://terminology.hl7.org/CodeSystem/v3-NullFlavor";

    // @see http://hl7.org/fhir/R4/valueset-formatcodes.html
    // @see https://profiles.ihe.net/fhir/ihe.formatcode.fhir/background.html
    const IHE_FORMATCODE_CODESYSTEM = "http://ihe.net/fhir/ValueSet/IHE.FormatCode.codesystem";

    const DIAGNOSTIC_SERVICE_SECTION_ID = "http://terminology.hl7.org/CodeSystem/v2-0074";

    // @see http://oid-info.com/get/2.16.840.1.113883.4.7
    const OID_CLINICAL_LABORATORY_IMPROVEMENT_ACT_NUMBER = "urn:oid:2.16.840.1.113883.4.7";

    const HL7_IDENTIFIER_TYPE_TABLE = "http://hl7.org/fhir/v2/0203";

    const HL7_ORGANIZATION_TYPE = "http://terminology.hl7.org/CodeSystem/organization-type";

    // @see http://hl7.org/fhir/R4/valueset-observation-interpretation.html
    const HL7_V3_OBSERVATION_INTERPRETATION = "http://terminology.hl7.org/CodeSystem/v3-ObservationInterpretation";

    const HL7_ICD10 = "http://hl7.org/fhir/sid/icd-10";

    // US Core uses the -cm variants for diagnosis codings; OpenEMR stores both
    // under its ICD10 / ICD9 code types.
    const HL7_ICD10_CM = "http://hl7.org/fhir/sid/icd-10-cm";

    const HL7_ICD9_CM = "http://hl7.org/fhir/sid/icd-9-cm";

    public const HL7_V3_ACT_CODE = "http://terminology.hl7.org/CodeSystem/v3-ActCode";

    // Source of Payment Typology (OID 2.16.840.1.113883.3.221.5), the codes of the Payer Type value set
    // that US Core binds Coverage.type to
    // @see https://hl7.org/fhir/us/core/STU8.0.1/Coverage-coverage-example.json.html
    public const SOURCE_OF_PAYMENT_TYPOLOGY = "https://nahdo.org/sopt";

    public const HL7_PARTICIPATION_TYPE = "http://terminology.hl7.org/CodeSystem/v3-ParticipationType";

    public const RFC_3986 = "urn:ietf:rfc:3986";

    const HL7_DISCHARGE_DISPOSITION = "http://terminology.hl7.org/CodeSystem/discharge-disposition";

    const RXNORM = "http://www.nlm.nih.gov/research/umls/rxnorm";

    // TODO: this is referenced a few places in HL7 as the NDC system, but does not appear to be officially documented
    const NDC = "http://hl7.org/fhir/sid/ndc";

    const HL7_MEDICATION_REQUEST_CATEGORY = "http://terminology.hl7.org/CodeSystem/medicationrequest-category";
    // Displays for HL7_MEDICATION_REQUEST_CATEGORY codes. A coding's display must match the code system's.
    const HL7_MEDICATION_REQUEST_CATEGORY_DISPLAYS = [
        'inpatient' => 'Inpatient',
        'outpatient' => 'Outpatient',
        'community' => 'Community',
        'discharge' => 'Discharge',
    ];
    public const NCIMETA_NCI_NIH = "http://ncimeta.nci.nih.gov";

    const OID_RACE_AND_ETHNICITY = "urn:oid:2.16.840.1.113883.6.238";

    const HL7_US_CORE_RACE = "http://hl7.org/fhir/us/core/StructureDefinition/us-core-race";

    const LANGUAGE_BCP_47 = "urn:ietf:bcp:47";

    /**
     * Required for US Core CareTeam Role.  Requires UMLS subscription to view valueset
     * available here: https://vsac.nlm.nih.gov/valueset/2.16.840.1.113762.1.4.1099.27/expansion/Latest
     */
    const CARE_TEAM_MEMBER_FUNCTION_SNOMEDCT = "2.16.840.1.113762.1.4.1099.27";

    /**
     * Required for Structured Data Collection (SDC) Task implementations
     *
     * @see https://build.fhir.org/ig/HL7/sdc/ValueSet-task-code.html
     */
    const HL7_SDC_TASK_TEMP = "https://build.fhir.org/ig/HL7/sdc/CodeSystem-temp.html";

    const HL7_SDC_TASK_SERVICE_REQUEST = "http://hl7.org/fhir/CodeSystem/task-code";

    /**
     * CPT4 code sets are owned by the American Medical Association (AMA)
     */
    const AMA_CPT = 'http://www.ama-assn.org/go/cpt';

    const HL7_CATEGORY_OBSERVATION = 'http://terminology.hl7.org/CodeSystem/observation-category';

    const HL7_US_CORE_CATEGORY_OBSERVATION = 'http://hl7.org/fhir/us/core/CodeSystem/us-core-category';

    const INDUSTRY_NAICS_DETAIL_ODH = 'urn:oid:2.16.840.1.114222.4.11.7900';

    const OCCUPATION_ODH = 'urn:oid:2.16.840.1.114222.4.11.7901';

    const SPECIMEN_IDENTIFIER = "http://terminology.hl7.org/CodeSystem/v2-0203";

// HL7 v2 table 0487: Specimen Type
    const SPECIMEN_TYPE = "http://terminology.hl7.org/CodeSystem/v2-0487";
// HL7 v2 table 0488: Specimen Collection Method
    const SPECIMEN_COLLECTION_METHOD = "http://terminology.hl7.org/CodeSystem/v2-0488";
// HL7 v2 table 0493: Specimen Condition
    const SPECIMEN_CONDITION = "http://terminology.hl7.org/CodeSystem/v2-0493";
// HL7 v2 table 0371: Additive/Preservative
    const SPECIMEN_ADDITIVE_PRESERVATIVE = "http://terminology.hl7.org/CodeSystem/v2-0371";
// HL7 v2 table 0070: Specimen Source Codes (legacy)
    const SPECIMEN_SOURCE = "http://terminology.hl7.org/CodeSystem/v2-0070";
// FHIR core: Specimen Status (availability)
    const SPECIMEN_STATUS = "http://hl7.org/fhir/specimen-status";

    const HL7_CONDITION_CATEGORY = 'http://terminology.hl7.org/CodeSystem/condition-category';

    const HL7_CONDITION_CATEGORY_3_1_1 = ' http://hl7.org/fhir/us/core/CodeSystem/condition-category';

    // NCI 2025-04 release of NCI Thesaurus
    const NCI_THESAURUS = 'http://ncicb.nci.nih.gov/xml/owl/EVS/Thesaurus.owl';

    const HL7_TIMING_ABBREVIATION = 'http://terminology.hl7.org/CodeSystem/v3-GTSAbbreviation';
    // Displays for the HL7_TIMING_ABBREVIATION codes used by the drug_interval list. A coding's display
    // must match the code system's.
    const HL7_TIMING_ABBREVIATION_DISPLAYS = [
        'AM' => 'AM',
        'BID' => 'BID',
        'MO' => 'monthly',
        'PM' => 'PM',
        'Q1H' => 'every hour',
        'Q3H' => 'every 3 hours',
        'Q4H' => 'Q4H',
        'Q6H' => 'Q6H',
        'Q8H' => 'every 8 hours',
        'QD' => 'QD',
        'QID' => 'QID',
        'TID' => 'TID',
        'WK' => 'weekly',
    ];

    const HL7_ROLE_CODE = "http://terminology.hl7.org/CodeSystem/role-code";

    const HSOC = "https://www.cdc.gov/nhsn/cdaportal/terminology/codesystem/hsloc.html";
    const CMS_PLACE_OF_SERVICE = " https://www.cms.gov/Medicare/Coding/place-of-service-codes/Place_of_Service_Code_Set";
}
