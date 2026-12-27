<?php

namespace OpenEMR\FHIR\R4;

/*!
 * This class was generated with the PHPFHIR library (https://github.com/dcarbone/php-fhir) using
 * class definitions from HL7 FHIR (https://www.hl7.org/fhir/)
 *
 * Class creation date: June 14th, 2019
 *
 * PHPFHIR Copyright:
 *
 * Copyright 2016-2017 Daniel Carbone (daniel.p.carbone@gmail.com)
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *        http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 *
 * FHIR Copyright Notice:
 *
 *   Copyright (c) 2011+, HL7, Inc.
 *   All rights reserved.
 *
 *   Redistribution and use in source and binary forms, with or without modification,
 *   are permitted provided that the following conditions are met:
 *
 *    * Redistributions of source code must retain the above copyright notice, this
 *      list of conditions and the following disclaimer.
 *    * Redistributions in binary form must reproduce the above copyright notice,
 *      this list of conditions and the following disclaimer in the documentation
 *      and/or other materials provided with the distribution.
 *    * Neither the name of HL7 nor the names of its contributors may be used to
 *      endorse or promote products derived from this software without specific
 *      prior written permission.
 *
 *   THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
 *   ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
 *   WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED.
 *   IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
 *   INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT
 *   NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR
 *   PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY,
 *   WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
 *   ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
 *   POSSIBILITY OF SUCH DAMAGE.
 *
 *
 *   Generated on Thu, Dec 27, 2018 22:37+1100 for FHIR v4.0.0
 *
 *   Note: the schemas & schematrons do not contain all of the rules about what makes resources
 *   valid. Implementers will still need to be familiar with the content of the specification and with
 *   any profiles that apply to the resources in order to make a conformant implementation.
 *
 */

class FHIRResourceContainer implements \JsonSerializable, \Stringable
{
    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAccount
     */
    public $Account;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRActivityDefinition
     */
    public $ActivityDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAdverseEvent
     */
    public $AdverseEvent;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance
     */
    public $AllergyIntolerance;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointment
     */
    public $Appointment;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointmentResponse
     */
    public $AppointmentResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAuditEvent
     */
    public $AuditEvent;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBasic
     */
    public $Basic;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRResource\FHIRBinary
     */
    public $Binary;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBiologicallyDerivedProduct
     */
    public $BiologicallyDerivedProduct;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBodyStructure
     */
    public $BodyStructure;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRResource\FHIRBundle
     */
    public $Bundle;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCapabilityStatement
     */
    public $CapabilityStatement;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCarePlan
     */
    public $CarePlan;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCareTeam
     */
    public $CareTeam;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCatalogEntry
     */
    public $CatalogEntry;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItem
     */
    public $ChargeItem;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItemDefinition
     */
    public $ChargeItemDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaim
     */
    public $Claim;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaimResponse
     */
    public $ClaimResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClinicalImpression
     */
    public $ClinicalImpression;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCodeSystem
     */
    public $CodeSystem;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunication
     */
    public $Communication;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunicationRequest
     */
    public $CommunicationRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCompartmentDefinition
     */
    public $CompartmentDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRComposition
     */
    public $Composition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConceptMap
     */
    public $ConceptMap;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCondition
     */
    public $Condition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConsent
     */
    public $Consent;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRContract
     */
    public $Contract;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverage
     */
    public $Coverage;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityRequest
     */
    public $CoverageEligibilityRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityResponse
     */
    public $CoverageEligibilityResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDetectedIssue
     */
    public $DetectedIssue;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDevice
     */
    public $Device;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceDefinition
     */
    public $DeviceDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceMetric
     */
    public $DeviceMetric;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceRequest
     */
    public $DeviceRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceUseStatement
     */
    public $DeviceUseStatement;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDiagnosticReport
     */
    public $DiagnosticReport;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentManifest
     */
    public $DocumentManifest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentReference
     */
    public $DocumentReference;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREffectEvidenceSynthesis
     */
    public $EffectEvidenceSynthesis;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREncounter
     */
    public $Encounter;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREndpoint
     */
    public $Endpoint;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentRequest
     */
    public $EnrollmentRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentResponse
     */
    public $EnrollmentResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREpisodeOfCare
     */
    public $EpisodeOfCare;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREventDefinition
     */
    public $EventDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidence
     */
    public $Evidence;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidenceVariable
     */
    public $EvidenceVariable;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExampleScenario
     */
    public $ExampleScenario;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExplanationOfBenefit
     */
    public $ExplanationOfBenefit;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFamilyMemberHistory
     */
    public $FamilyMemberHistory;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFlag
     */
    public $Flag;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGoal
     */
    public $Goal;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGraphDefinition
     */
    public $GraphDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGroup
     */
    public $Group;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGuidanceResponse
     */
    public $GuidanceResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRHealthcareService
     */
    public $HealthcareService;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImagingStudy
     */
    public $ImagingStudy;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunization
     */
    public $Immunization;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationEvaluation
     */
    public $ImmunizationEvaluation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationRecommendation
     */
    public $ImmunizationRecommendation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImplementationGuide
     */
    public $ImplementationGuide;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInsurancePlan
     */
    public $InsurancePlan;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInvoice
     */
    public $Invoice;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLibrary
     */
    public $Library;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLinkage
     */
    public $Linkage;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRList
     */
    public $List;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLocation
     */
    public $Location;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasure
     */
    public $Measure;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasureReport
     */
    public $MeasureReport;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedia
     */
    public $Media;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedication
     */
    public $Medication;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationAdministration
     */
    public $MedicationAdministration;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationDispense
     */
    public $MedicationDispense;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationKnowledge
     */
    public $MedicationKnowledge;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationRequest
     */
    public $MedicationRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationStatement
     */
    public $MedicationStatement;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProduct
     */
    public $MedicinalProduct;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductAuthorization
     */
    public $MedicinalProductAuthorization;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductContraindication
     */
    public $MedicinalProductContraindication;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIndication
     */
    public $MedicinalProductIndication;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIngredient
     */
    public $MedicinalProductIngredient;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductInteraction
     */
    public $MedicinalProductInteraction;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductManufactured
     */
    public $MedicinalProductManufactured;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPackaged
     */
    public $MedicinalProductPackaged;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPharmaceutical
     */
    public $MedicinalProductPharmaceutical;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductUndesirableEffect
     */
    public $MedicinalProductUndesirableEffect;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageDefinition
     */
    public $MessageDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageHeader
     */
    public $MessageHeader;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMolecularSequence
     */
    public $MolecularSequence;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNamingSystem
     */
    public $NamingSystem;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNutritionOrder
     */
    public $NutritionOrder;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservation
     */
    public $Observation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservationDefinition
     */
    public $ObservationDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationDefinition
     */
    public $OperationDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationOutcome
     */
    public $OperationOutcome;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganization
     */
    public $Organization;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganizationAffiliation
     */
    public $OrganizationAffiliation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPatient
     */
    public $Patient;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentNotice
     */
    public $PaymentNotice;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentReconciliation
     */
    public $PaymentReconciliation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPerson
     */
    public $Person;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPlanDefinition
     */
    public $PlanDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitioner
     */
    public $Practitioner;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitionerRole
     */
    public $PractitionerRole;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProcedure
     */
    public $Procedure;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance
     */
    public $Provenance;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaire
     */
    public $Questionnaire;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaireResponse
     */
    public $QuestionnaireResponse;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRelatedPerson
     */
    public $RelatedPerson;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRequestGroup
     */
    public $RequestGroup;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchDefinition
     */
    public $ResearchDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchElementDefinition
     */
    public $ResearchElementDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchStudy
     */
    public $ResearchStudy;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchSubject
     */
    public $ResearchSubject;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskAssessment
     */
    public $RiskAssessment;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskEvidenceSynthesis
     */
    public $RiskEvidenceSynthesis;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSchedule
     */
    public $Schedule;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSearchParameter
     */
    public $SearchParameter;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRServiceRequest
     */
    public $ServiceRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSlot
     */
    public $Slot;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimen
     */
    public $Specimen;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimenDefinition
     */
    public $SpecimenDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureDefinition
     */
    public $StructureDefinition;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureMap
     */
    public $StructureMap;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubscription
     */
    public $Subscription;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstance
     */
    public $Substance;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceNucleicAcid
     */
    public $SubstanceNucleicAcid;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstancePolymer
     */
    public $SubstancePolymer;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceProtein
     */
    public $SubstanceProtein;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceReferenceInformation
     */
    public $SubstanceReferenceInformation;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSourceMaterial
     */
    public $SubstanceSourceMaterial;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSpecification
     */
    public $SubstanceSpecification;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyDelivery
     */
    public $SupplyDelivery;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyRequest
     */
    public $SupplyRequest;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTask
     */
    public $Task;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTerminologyCapabilities
     */
    public $TerminologyCapabilities;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestReport
     */
    public $TestReport;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestScript
     */
    public $TestScript;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRValueSet
     */
    public $ValueSet;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVerificationResult
     */
    public $VerificationResult;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVisionPrescription
     */
    public $VisionPrescription;

    /**
     * @var \OpenEMR\FHIR\R4\FHIRResource\FHIRParameters
     */
    public $Parameters;

    /**
     * @var string
     */
    private $_fhirElementName = 'ResourceContainer';

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAccount
     */
    public function getAccount()
    {
        return $this->Account;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAccount $Account
     * @return $this
     */
    public function setAccount($Account): static
    {
        $this->Account = $Account;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRActivityDefinition
     */
    public function getActivityDefinition()
    {
        return $this->ActivityDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRActivityDefinition $ActivityDefinition
     * @return $this
     */
    public function setActivityDefinition($ActivityDefinition): static
    {
        $this->ActivityDefinition = $ActivityDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAdverseEvent
     */
    public function getAdverseEvent()
    {
        return $this->AdverseEvent;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAdverseEvent $AdverseEvent
     * @return $this
     */
    public function setAdverseEvent($AdverseEvent): static
    {
        $this->AdverseEvent = $AdverseEvent;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance
     */
    public function getAllergyIntolerance()
    {
        return $this->AllergyIntolerance;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance $AllergyIntolerance
     * @return $this
     */
    public function setAllergyIntolerance($AllergyIntolerance): static
    {
        $this->AllergyIntolerance = $AllergyIntolerance;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointment
     */
    public function getAppointment()
    {
        return $this->Appointment;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointment $Appointment
     * @return $this
     */
    public function setAppointment($Appointment): static
    {
        $this->Appointment = $Appointment;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointmentResponse
     */
    public function getAppointmentResponse()
    {
        return $this->AppointmentResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointmentResponse $AppointmentResponse
     * @return $this
     */
    public function setAppointmentResponse($AppointmentResponse): static
    {
        $this->AppointmentResponse = $AppointmentResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAuditEvent
     */
    public function getAuditEvent()
    {
        return $this->AuditEvent;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAuditEvent $AuditEvent
     * @return $this
     */
    public function setAuditEvent($AuditEvent): static
    {
        $this->AuditEvent = $AuditEvent;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBasic
     */
    public function getBasic()
    {
        return $this->Basic;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBasic $Basic
     * @return $this
     */
    public function setBasic($Basic): static
    {
        $this->Basic = $Basic;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRResource\FHIRBinary
     */
    public function getBinary()
    {
        return $this->Binary;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRResource\FHIRBinary $Binary
     * @return $this
     */
    public function setBinary($Binary): static
    {
        $this->Binary = $Binary;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBiologicallyDerivedProduct
     */
    public function getBiologicallyDerivedProduct()
    {
        return $this->BiologicallyDerivedProduct;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBiologicallyDerivedProduct $BiologicallyDerivedProduct
     * @return $this
     */
    public function setBiologicallyDerivedProduct($BiologicallyDerivedProduct): static
    {
        $this->BiologicallyDerivedProduct = $BiologicallyDerivedProduct;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBodyStructure
     */
    public function getBodyStructure()
    {
        return $this->BodyStructure;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRBodyStructure $BodyStructure
     * @return $this
     */
    public function setBodyStructure($BodyStructure): static
    {
        $this->BodyStructure = $BodyStructure;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRResource\FHIRBundle
     */
    public function getBundle()
    {
        return $this->Bundle;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRResource\FHIRBundle $Bundle
     * @return $this
     */
    public function setBundle($Bundle): static
    {
        $this->Bundle = $Bundle;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCapabilityStatement
     */
    public function getCapabilityStatement()
    {
        return $this->CapabilityStatement;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCapabilityStatement $CapabilityStatement
     * @return $this
     */
    public function setCapabilityStatement($CapabilityStatement): static
    {
        $this->CapabilityStatement = $CapabilityStatement;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCarePlan
     */
    public function getCarePlan()
    {
        return $this->CarePlan;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCarePlan $CarePlan
     * @return $this
     */
    public function setCarePlan($CarePlan): static
    {
        $this->CarePlan = $CarePlan;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCareTeam
     */
    public function getCareTeam()
    {
        return $this->CareTeam;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCareTeam $CareTeam
     * @return $this
     */
    public function setCareTeam($CareTeam): static
    {
        $this->CareTeam = $CareTeam;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCatalogEntry
     */
    public function getCatalogEntry()
    {
        return $this->CatalogEntry;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCatalogEntry $CatalogEntry
     * @return $this
     */
    public function setCatalogEntry($CatalogEntry): static
    {
        $this->CatalogEntry = $CatalogEntry;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItem
     */
    public function getChargeItem()
    {
        return $this->ChargeItem;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItem $ChargeItem
     * @return $this
     */
    public function setChargeItem($ChargeItem): static
    {
        $this->ChargeItem = $ChargeItem;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItemDefinition
     */
    public function getChargeItemDefinition()
    {
        return $this->ChargeItemDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRChargeItemDefinition $ChargeItemDefinition
     * @return $this
     */
    public function setChargeItemDefinition($ChargeItemDefinition): static
    {
        $this->ChargeItemDefinition = $ChargeItemDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaim
     */
    public function getClaim()
    {
        return $this->Claim;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaim $Claim
     * @return $this
     */
    public function setClaim($Claim): static
    {
        $this->Claim = $Claim;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaimResponse
     */
    public function getClaimResponse()
    {
        return $this->ClaimResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClaimResponse $ClaimResponse
     * @return $this
     */
    public function setClaimResponse($ClaimResponse): static
    {
        $this->ClaimResponse = $ClaimResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClinicalImpression
     */
    public function getClinicalImpression()
    {
        return $this->ClinicalImpression;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRClinicalImpression $ClinicalImpression
     * @return $this
     */
    public function setClinicalImpression($ClinicalImpression): static
    {
        $this->ClinicalImpression = $ClinicalImpression;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCodeSystem
     */
    public function getCodeSystem()
    {
        return $this->CodeSystem;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCodeSystem $CodeSystem
     * @return $this
     */
    public function setCodeSystem($CodeSystem): static
    {
        $this->CodeSystem = $CodeSystem;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunication
     */
    public function getCommunication()
    {
        return $this->Communication;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunication $Communication
     * @return $this
     */
    public function setCommunication($Communication): static
    {
        $this->Communication = $Communication;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunicationRequest
     */
    public function getCommunicationRequest()
    {
        return $this->CommunicationRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCommunicationRequest $CommunicationRequest
     * @return $this
     */
    public function setCommunicationRequest($CommunicationRequest): static
    {
        $this->CommunicationRequest = $CommunicationRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCompartmentDefinition
     */
    public function getCompartmentDefinition()
    {
        return $this->CompartmentDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCompartmentDefinition $CompartmentDefinition
     * @return $this
     */
    public function setCompartmentDefinition($CompartmentDefinition): static
    {
        $this->CompartmentDefinition = $CompartmentDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRComposition
     */
    public function getComposition()
    {
        return $this->Composition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRComposition $Composition
     * @return $this
     */
    public function setComposition($Composition): static
    {
        $this->Composition = $Composition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConceptMap
     */
    public function getConceptMap()
    {
        return $this->ConceptMap;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConceptMap $ConceptMap
     * @return $this
     */
    public function setConceptMap($ConceptMap): static
    {
        $this->ConceptMap = $ConceptMap;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCondition
     */
    public function getCondition()
    {
        return $this->Condition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCondition $Condition
     * @return $this
     */
    public function setCondition($Condition): static
    {
        $this->Condition = $Condition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConsent
     */
    public function getConsent()
    {
        return $this->Consent;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRConsent $Consent
     * @return $this
     */
    public function setConsent($Consent): static
    {
        $this->Consent = $Consent;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRContract
     */
    public function getContract()
    {
        return $this->Contract;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRContract $Contract
     * @return $this
     */
    public function setContract($Contract): static
    {
        $this->Contract = $Contract;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverage
     */
    public function getCoverage()
    {
        return $this->Coverage;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverage $Coverage
     * @return $this
     */
    public function setCoverage($Coverage): static
    {
        $this->Coverage = $Coverage;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityRequest
     */
    public function getCoverageEligibilityRequest()
    {
        return $this->CoverageEligibilityRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityRequest $CoverageEligibilityRequest
     * @return $this
     */
    public function setCoverageEligibilityRequest($CoverageEligibilityRequest): static
    {
        $this->CoverageEligibilityRequest = $CoverageEligibilityRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityResponse
     */
    public function getCoverageEligibilityResponse()
    {
        return $this->CoverageEligibilityResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCoverageEligibilityResponse $CoverageEligibilityResponse
     * @return $this
     */
    public function setCoverageEligibilityResponse($CoverageEligibilityResponse): static
    {
        $this->CoverageEligibilityResponse = $CoverageEligibilityResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDetectedIssue
     */
    public function getDetectedIssue()
    {
        return $this->DetectedIssue;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDetectedIssue $DetectedIssue
     * @return $this
     */
    public function setDetectedIssue($DetectedIssue): static
    {
        $this->DetectedIssue = $DetectedIssue;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDevice
     */
    public function getDevice()
    {
        return $this->Device;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDevice $Device
     * @return $this
     */
    public function setDevice($Device): static
    {
        $this->Device = $Device;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceDefinition
     */
    public function getDeviceDefinition()
    {
        return $this->DeviceDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceDefinition $DeviceDefinition
     * @return $this
     */
    public function setDeviceDefinition($DeviceDefinition): static
    {
        $this->DeviceDefinition = $DeviceDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceMetric
     */
    public function getDeviceMetric()
    {
        return $this->DeviceMetric;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceMetric $DeviceMetric
     * @return $this
     */
    public function setDeviceMetric($DeviceMetric): static
    {
        $this->DeviceMetric = $DeviceMetric;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceRequest
     */
    public function getDeviceRequest()
    {
        return $this->DeviceRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceRequest $DeviceRequest
     * @return $this
     */
    public function setDeviceRequest($DeviceRequest): static
    {
        $this->DeviceRequest = $DeviceRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceUseStatement
     */
    public function getDeviceUseStatement()
    {
        return $this->DeviceUseStatement;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDeviceUseStatement $DeviceUseStatement
     * @return $this
     */
    public function setDeviceUseStatement($DeviceUseStatement): static
    {
        $this->DeviceUseStatement = $DeviceUseStatement;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDiagnosticReport
     */
    public function getDiagnosticReport()
    {
        return $this->DiagnosticReport;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDiagnosticReport $DiagnosticReport
     * @return $this
     */
    public function setDiagnosticReport($DiagnosticReport): static
    {
        $this->DiagnosticReport = $DiagnosticReport;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentManifest
     */
    public function getDocumentManifest()
    {
        return $this->DocumentManifest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentManifest $DocumentManifest
     * @return $this
     */
    public function setDocumentManifest($DocumentManifest): static
    {
        $this->DocumentManifest = $DocumentManifest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentReference
     */
    public function getDocumentReference()
    {
        return $this->DocumentReference;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentReference $DocumentReference
     * @return $this
     */
    public function setDocumentReference($DocumentReference): static
    {
        $this->DocumentReference = $DocumentReference;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREffectEvidenceSynthesis
     */
    public function getEffectEvidenceSynthesis()
    {
        return $this->EffectEvidenceSynthesis;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREffectEvidenceSynthesis $EffectEvidenceSynthesis
     * @return $this
     */
    public function setEffectEvidenceSynthesis($EffectEvidenceSynthesis): static
    {
        $this->EffectEvidenceSynthesis = $EffectEvidenceSynthesis;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREncounter
     */
    public function getEncounter()
    {
        return $this->Encounter;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREncounter $Encounter
     * @return $this
     */
    public function setEncounter($Encounter): static
    {
        $this->Encounter = $Encounter;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREndpoint
     */
    public function getEndpoint()
    {
        return $this->Endpoint;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREndpoint $Endpoint
     * @return $this
     */
    public function setEndpoint($Endpoint): static
    {
        $this->Endpoint = $Endpoint;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentRequest
     */
    public function getEnrollmentRequest()
    {
        return $this->EnrollmentRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentRequest $EnrollmentRequest
     * @return $this
     */
    public function setEnrollmentRequest($EnrollmentRequest): static
    {
        $this->EnrollmentRequest = $EnrollmentRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentResponse
     */
    public function getEnrollmentResponse()
    {
        return $this->EnrollmentResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREnrollmentResponse $EnrollmentResponse
     * @return $this
     */
    public function setEnrollmentResponse($EnrollmentResponse): static
    {
        $this->EnrollmentResponse = $EnrollmentResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREpisodeOfCare
     */
    public function getEpisodeOfCare()
    {
        return $this->EpisodeOfCare;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREpisodeOfCare $EpisodeOfCare
     * @return $this
     */
    public function setEpisodeOfCare($EpisodeOfCare): static
    {
        $this->EpisodeOfCare = $EpisodeOfCare;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREventDefinition
     */
    public function getEventDefinition()
    {
        return $this->EventDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREventDefinition $EventDefinition
     * @return $this
     */
    public function setEventDefinition($EventDefinition): static
    {
        $this->EventDefinition = $EventDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidence
     */
    public function getEvidence()
    {
        return $this->Evidence;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidence $Evidence
     * @return $this
     */
    public function setEvidence($Evidence): static
    {
        $this->Evidence = $Evidence;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidenceVariable
     */
    public function getEvidenceVariable()
    {
        return $this->EvidenceVariable;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIREvidenceVariable $EvidenceVariable
     * @return $this
     */
    public function setEvidenceVariable($EvidenceVariable): static
    {
        $this->EvidenceVariable = $EvidenceVariable;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExampleScenario
     */
    public function getExampleScenario()
    {
        return $this->ExampleScenario;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExampleScenario $ExampleScenario
     * @return $this
     */
    public function setExampleScenario($ExampleScenario): static
    {
        $this->ExampleScenario = $ExampleScenario;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExplanationOfBenefit
     */
    public function getExplanationOfBenefit()
    {
        return $this->ExplanationOfBenefit;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRExplanationOfBenefit $ExplanationOfBenefit
     * @return $this
     */
    public function setExplanationOfBenefit($ExplanationOfBenefit): static
    {
        $this->ExplanationOfBenefit = $ExplanationOfBenefit;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFamilyMemberHistory
     */
    public function getFamilyMemberHistory()
    {
        return $this->FamilyMemberHistory;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFamilyMemberHistory $FamilyMemberHistory
     * @return $this
     */
    public function setFamilyMemberHistory($FamilyMemberHistory): static
    {
        $this->FamilyMemberHistory = $FamilyMemberHistory;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFlag
     */
    public function getFlag()
    {
        return $this->Flag;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRFlag $Flag
     * @return $this
     */
    public function setFlag($Flag): static
    {
        $this->Flag = $Flag;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGoal
     */
    public function getGoal()
    {
        return $this->Goal;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGoal $Goal
     * @return $this
     */
    public function setGoal($Goal): static
    {
        $this->Goal = $Goal;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGraphDefinition
     */
    public function getGraphDefinition()
    {
        return $this->GraphDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGraphDefinition $GraphDefinition
     * @return $this
     */
    public function setGraphDefinition($GraphDefinition): static
    {
        $this->GraphDefinition = $GraphDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGroup
     */
    public function getGroup()
    {
        return $this->Group;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGroup $Group
     * @return $this
     */
    public function setGroup($Group): static
    {
        $this->Group = $Group;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGuidanceResponse
     */
    public function getGuidanceResponse()
    {
        return $this->GuidanceResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGuidanceResponse $GuidanceResponse
     * @return $this
     */
    public function setGuidanceResponse($GuidanceResponse): static
    {
        $this->GuidanceResponse = $GuidanceResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRHealthcareService
     */
    public function getHealthcareService()
    {
        return $this->HealthcareService;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRHealthcareService $HealthcareService
     * @return $this
     */
    public function setHealthcareService($HealthcareService): static
    {
        $this->HealthcareService = $HealthcareService;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImagingStudy
     */
    public function getImagingStudy()
    {
        return $this->ImagingStudy;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImagingStudy $ImagingStudy
     * @return $this
     */
    public function setImagingStudy($ImagingStudy): static
    {
        $this->ImagingStudy = $ImagingStudy;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunization
     */
    public function getImmunization()
    {
        return $this->Immunization;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunization $Immunization
     * @return $this
     */
    public function setImmunization($Immunization): static
    {
        $this->Immunization = $Immunization;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationEvaluation
     */
    public function getImmunizationEvaluation()
    {
        return $this->ImmunizationEvaluation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationEvaluation $ImmunizationEvaluation
     * @return $this
     */
    public function setImmunizationEvaluation($ImmunizationEvaluation): static
    {
        $this->ImmunizationEvaluation = $ImmunizationEvaluation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationRecommendation
     */
    public function getImmunizationRecommendation()
    {
        return $this->ImmunizationRecommendation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImmunizationRecommendation $ImmunizationRecommendation
     * @return $this
     */
    public function setImmunizationRecommendation($ImmunizationRecommendation): static
    {
        $this->ImmunizationRecommendation = $ImmunizationRecommendation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImplementationGuide
     */
    public function getImplementationGuide()
    {
        return $this->ImplementationGuide;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRImplementationGuide $ImplementationGuide
     * @return $this
     */
    public function setImplementationGuide($ImplementationGuide): static
    {
        $this->ImplementationGuide = $ImplementationGuide;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInsurancePlan
     */
    public function getInsurancePlan()
    {
        return $this->InsurancePlan;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInsurancePlan $InsurancePlan
     * @return $this
     */
    public function setInsurancePlan($InsurancePlan): static
    {
        $this->InsurancePlan = $InsurancePlan;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInvoice
     */
    public function getInvoice()
    {
        return $this->Invoice;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRInvoice $Invoice
     * @return $this
     */
    public function setInvoice($Invoice): static
    {
        $this->Invoice = $Invoice;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLibrary
     */
    public function getLibrary()
    {
        return $this->Library;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLibrary $Library
     * @return $this
     */
    public function setLibrary($Library): static
    {
        $this->Library = $Library;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLinkage
     */
    public function getLinkage()
    {
        return $this->Linkage;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLinkage $Linkage
     * @return $this
     */
    public function setLinkage($Linkage): static
    {
        $this->Linkage = $Linkage;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRList
     */
    public function getList()
    {
        return $this->List;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRList $List
     * @return $this
     */
    public function setList($List): static
    {
        $this->List = $List;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLocation
     */
    public function getLocation()
    {
        return $this->Location;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLocation $Location
     * @return $this
     */
    public function setLocation($Location): static
    {
        $this->Location = $Location;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasure
     */
    public function getMeasure()
    {
        return $this->Measure;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasure $Measure
     * @return $this
     */
    public function setMeasure($Measure): static
    {
        $this->Measure = $Measure;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasureReport
     */
    public function getMeasureReport()
    {
        return $this->MeasureReport;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMeasureReport $MeasureReport
     * @return $this
     */
    public function setMeasureReport($MeasureReport): static
    {
        $this->MeasureReport = $MeasureReport;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedia
     */
    public function getMedia()
    {
        return $this->Media;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedia $Media
     * @return $this
     */
    public function setMedia($Media): static
    {
        $this->Media = $Media;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedication
     */
    public function getMedication()
    {
        return $this->Medication;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedication $Medication
     * @return $this
     */
    public function setMedication($Medication): static
    {
        $this->Medication = $Medication;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationAdministration
     */
    public function getMedicationAdministration()
    {
        return $this->MedicationAdministration;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationAdministration $MedicationAdministration
     * @return $this
     */
    public function setMedicationAdministration($MedicationAdministration): static
    {
        $this->MedicationAdministration = $MedicationAdministration;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationDispense
     */
    public function getMedicationDispense()
    {
        return $this->MedicationDispense;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationDispense $MedicationDispense
     * @return $this
     */
    public function setMedicationDispense($MedicationDispense): static
    {
        $this->MedicationDispense = $MedicationDispense;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationKnowledge
     */
    public function getMedicationKnowledge()
    {
        return $this->MedicationKnowledge;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationKnowledge $MedicationKnowledge
     * @return $this
     */
    public function setMedicationKnowledge($MedicationKnowledge): static
    {
        $this->MedicationKnowledge = $MedicationKnowledge;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationRequest
     */
    public function getMedicationRequest()
    {
        return $this->MedicationRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationRequest $MedicationRequest
     * @return $this
     */
    public function setMedicationRequest($MedicationRequest): static
    {
        $this->MedicationRequest = $MedicationRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationStatement
     */
    public function getMedicationStatement()
    {
        return $this->MedicationStatement;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationStatement $MedicationStatement
     * @return $this
     */
    public function setMedicationStatement($MedicationStatement): static
    {
        $this->MedicationStatement = $MedicationStatement;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProduct
     */
    public function getMedicinalProduct()
    {
        return $this->MedicinalProduct;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProduct $MedicinalProduct
     * @return $this
     */
    public function setMedicinalProduct($MedicinalProduct): static
    {
        $this->MedicinalProduct = $MedicinalProduct;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductAuthorization
     */
    public function getMedicinalProductAuthorization()
    {
        return $this->MedicinalProductAuthorization;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductAuthorization $MedicinalProductAuthorization
     * @return $this
     */
    public function setMedicinalProductAuthorization($MedicinalProductAuthorization): static
    {
        $this->MedicinalProductAuthorization = $MedicinalProductAuthorization;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductContraindication
     */
    public function getMedicinalProductContraindication()
    {
        return $this->MedicinalProductContraindication;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductContraindication $MedicinalProductContraindication
     * @return $this
     */
    public function setMedicinalProductContraindication($MedicinalProductContraindication): static
    {
        $this->MedicinalProductContraindication = $MedicinalProductContraindication;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIndication
     */
    public function getMedicinalProductIndication()
    {
        return $this->MedicinalProductIndication;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIndication $MedicinalProductIndication
     * @return $this
     */
    public function setMedicinalProductIndication($MedicinalProductIndication): static
    {
        $this->MedicinalProductIndication = $MedicinalProductIndication;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIngredient
     */
    public function getMedicinalProductIngredient()
    {
        return $this->MedicinalProductIngredient;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductIngredient $MedicinalProductIngredient
     * @return $this
     */
    public function setMedicinalProductIngredient($MedicinalProductIngredient): static
    {
        $this->MedicinalProductIngredient = $MedicinalProductIngredient;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductInteraction
     */
    public function getMedicinalProductInteraction()
    {
        return $this->MedicinalProductInteraction;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductInteraction $MedicinalProductInteraction
     * @return $this
     */
    public function setMedicinalProductInteraction($MedicinalProductInteraction): static
    {
        $this->MedicinalProductInteraction = $MedicinalProductInteraction;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductManufactured
     */
    public function getMedicinalProductManufactured()
    {
        return $this->MedicinalProductManufactured;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductManufactured $MedicinalProductManufactured
     * @return $this
     */
    public function setMedicinalProductManufactured($MedicinalProductManufactured): static
    {
        $this->MedicinalProductManufactured = $MedicinalProductManufactured;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPackaged
     */
    public function getMedicinalProductPackaged()
    {
        return $this->MedicinalProductPackaged;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPackaged $MedicinalProductPackaged
     * @return $this
     */
    public function setMedicinalProductPackaged($MedicinalProductPackaged): static
    {
        $this->MedicinalProductPackaged = $MedicinalProductPackaged;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPharmaceutical
     */
    public function getMedicinalProductPharmaceutical()
    {
        return $this->MedicinalProductPharmaceutical;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductPharmaceutical $MedicinalProductPharmaceutical
     * @return $this
     */
    public function setMedicinalProductPharmaceutical($MedicinalProductPharmaceutical): static
    {
        $this->MedicinalProductPharmaceutical = $MedicinalProductPharmaceutical;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductUndesirableEffect
     */
    public function getMedicinalProductUndesirableEffect()
    {
        return $this->MedicinalProductUndesirableEffect;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicinalProductUndesirableEffect $MedicinalProductUndesirableEffect
     * @return $this
     */
    public function setMedicinalProductUndesirableEffect($MedicinalProductUndesirableEffect): static
    {
        $this->MedicinalProductUndesirableEffect = $MedicinalProductUndesirableEffect;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageDefinition
     */
    public function getMessageDefinition()
    {
        return $this->MessageDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageDefinition $MessageDefinition
     * @return $this
     */
    public function setMessageDefinition($MessageDefinition): static
    {
        $this->MessageDefinition = $MessageDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageHeader
     */
    public function getMessageHeader()
    {
        return $this->MessageHeader;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMessageHeader $MessageHeader
     * @return $this
     */
    public function setMessageHeader($MessageHeader): static
    {
        $this->MessageHeader = $MessageHeader;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMolecularSequence
     */
    public function getMolecularSequence()
    {
        return $this->MolecularSequence;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMolecularSequence $MolecularSequence
     * @return $this
     */
    public function setMolecularSequence($MolecularSequence): static
    {
        $this->MolecularSequence = $MolecularSequence;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNamingSystem
     */
    public function getNamingSystem()
    {
        return $this->NamingSystem;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNamingSystem $NamingSystem
     * @return $this
     */
    public function setNamingSystem($NamingSystem): static
    {
        $this->NamingSystem = $NamingSystem;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNutritionOrder
     */
    public function getNutritionOrder()
    {
        return $this->NutritionOrder;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRNutritionOrder $NutritionOrder
     * @return $this
     */
    public function setNutritionOrder($NutritionOrder): static
    {
        $this->NutritionOrder = $NutritionOrder;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservation
     */
    public function getObservation()
    {
        return $this->Observation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservation $Observation
     * @return $this
     */
    public function setObservation($Observation): static
    {
        $this->Observation = $Observation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservationDefinition
     */
    public function getObservationDefinition()
    {
        return $this->ObservationDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservationDefinition $ObservationDefinition
     * @return $this
     */
    public function setObservationDefinition($ObservationDefinition): static
    {
        $this->ObservationDefinition = $ObservationDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationDefinition
     */
    public function getOperationDefinition()
    {
        return $this->OperationDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationDefinition $OperationDefinition
     * @return $this
     */
    public function setOperationDefinition($OperationDefinition): static
    {
        $this->OperationDefinition = $OperationDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationOutcome
     */
    public function getOperationOutcome()
    {
        return $this->OperationOutcome;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROperationOutcome $OperationOutcome
     * @return $this
     */
    public function setOperationOutcome($OperationOutcome): static
    {
        $this->OperationOutcome = $OperationOutcome;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganization
     */
    public function getOrganization()
    {
        return $this->Organization;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganization $Organization
     * @return $this
     */
    public function setOrganization($Organization): static
    {
        $this->Organization = $Organization;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganizationAffiliation
     */
    public function getOrganizationAffiliation()
    {
        return $this->OrganizationAffiliation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIROrganizationAffiliation $OrganizationAffiliation
     * @return $this
     */
    public function setOrganizationAffiliation($OrganizationAffiliation): static
    {
        $this->OrganizationAffiliation = $OrganizationAffiliation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPatient
     */
    public function getPatient()
    {
        return $this->Patient;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPatient $Patient
     * @return $this
     */
    public function setPatient($Patient): static
    {
        $this->Patient = $Patient;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentNotice
     */
    public function getPaymentNotice()
    {
        return $this->PaymentNotice;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentNotice $PaymentNotice
     * @return $this
     */
    public function setPaymentNotice($PaymentNotice): static
    {
        $this->PaymentNotice = $PaymentNotice;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentReconciliation
     */
    public function getPaymentReconciliation()
    {
        return $this->PaymentReconciliation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPaymentReconciliation $PaymentReconciliation
     * @return $this
     */
    public function setPaymentReconciliation($PaymentReconciliation): static
    {
        $this->PaymentReconciliation = $PaymentReconciliation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPerson
     */
    public function getPerson()
    {
        return $this->Person;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPerson $Person
     * @return $this
     */
    public function setPerson($Person): static
    {
        $this->Person = $Person;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPlanDefinition
     */
    public function getPlanDefinition()
    {
        return $this->PlanDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPlanDefinition $PlanDefinition
     * @return $this
     */
    public function setPlanDefinition($PlanDefinition): static
    {
        $this->PlanDefinition = $PlanDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitioner
     */
    public function getPractitioner()
    {
        return $this->Practitioner;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitioner $Practitioner
     * @return $this
     */
    public function setPractitioner($Practitioner): static
    {
        $this->Practitioner = $Practitioner;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitionerRole
     */
    public function getPractitionerRole()
    {
        return $this->PractitionerRole;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitionerRole $PractitionerRole
     * @return $this
     */
    public function setPractitionerRole($PractitionerRole): static
    {
        $this->PractitionerRole = $PractitionerRole;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProcedure
     */
    public function getProcedure()
    {
        return $this->Procedure;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProcedure $Procedure
     * @return $this
     */
    public function setProcedure($Procedure): static
    {
        $this->Procedure = $Procedure;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance
     */
    public function getProvenance()
    {
        return $this->Provenance;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance $Provenance
     * @return $this
     */
    public function setProvenance($Provenance): static
    {
        $this->Provenance = $Provenance;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaire
     */
    public function getQuestionnaire()
    {
        return $this->Questionnaire;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaire $Questionnaire
     * @return $this
     */
    public function setQuestionnaire($Questionnaire): static
    {
        $this->Questionnaire = $Questionnaire;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaireResponse
     */
    public function getQuestionnaireResponse()
    {
        return $this->QuestionnaireResponse;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRQuestionnaireResponse $QuestionnaireResponse
     * @return $this
     */
    public function setQuestionnaireResponse($QuestionnaireResponse): static
    {
        $this->QuestionnaireResponse = $QuestionnaireResponse;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRelatedPerson
     */
    public function getRelatedPerson()
    {
        return $this->RelatedPerson;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRelatedPerson $RelatedPerson
     * @return $this
     */
    public function setRelatedPerson($RelatedPerson): static
    {
        $this->RelatedPerson = $RelatedPerson;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRequestGroup
     */
    public function getRequestGroup()
    {
        return $this->RequestGroup;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRequestGroup $RequestGroup
     * @return $this
     */
    public function setRequestGroup($RequestGroup): static
    {
        $this->RequestGroup = $RequestGroup;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchDefinition
     */
    public function getResearchDefinition()
    {
        return $this->ResearchDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchDefinition $ResearchDefinition
     * @return $this
     */
    public function setResearchDefinition($ResearchDefinition): static
    {
        $this->ResearchDefinition = $ResearchDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchElementDefinition
     */
    public function getResearchElementDefinition()
    {
        return $this->ResearchElementDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchElementDefinition $ResearchElementDefinition
     * @return $this
     */
    public function setResearchElementDefinition($ResearchElementDefinition): static
    {
        $this->ResearchElementDefinition = $ResearchElementDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchStudy
     */
    public function getResearchStudy()
    {
        return $this->ResearchStudy;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchStudy $ResearchStudy
     * @return $this
     */
    public function setResearchStudy($ResearchStudy): static
    {
        $this->ResearchStudy = $ResearchStudy;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchSubject
     */
    public function getResearchSubject()
    {
        return $this->ResearchSubject;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRResearchSubject $ResearchSubject
     * @return $this
     */
    public function setResearchSubject($ResearchSubject): static
    {
        $this->ResearchSubject = $ResearchSubject;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskAssessment
     */
    public function getRiskAssessment()
    {
        return $this->RiskAssessment;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskAssessment $RiskAssessment
     * @return $this
     */
    public function setRiskAssessment($RiskAssessment): static
    {
        $this->RiskAssessment = $RiskAssessment;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskEvidenceSynthesis
     */
    public function getRiskEvidenceSynthesis()
    {
        return $this->RiskEvidenceSynthesis;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRRiskEvidenceSynthesis $RiskEvidenceSynthesis
     * @return $this
     */
    public function setRiskEvidenceSynthesis($RiskEvidenceSynthesis): static
    {
        $this->RiskEvidenceSynthesis = $RiskEvidenceSynthesis;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSchedule
     */
    public function getSchedule()
    {
        return $this->Schedule;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSchedule $Schedule
     * @return $this
     */
    public function setSchedule($Schedule): static
    {
        $this->Schedule = $Schedule;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSearchParameter
     */
    public function getSearchParameter()
    {
        return $this->SearchParameter;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSearchParameter $SearchParameter
     * @return $this
     */
    public function setSearchParameter($SearchParameter): static
    {
        $this->SearchParameter = $SearchParameter;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRServiceRequest
     */
    public function getServiceRequest()
    {
        return $this->ServiceRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRServiceRequest $ServiceRequest
     * @return $this
     */
    public function setServiceRequest($ServiceRequest): static
    {
        $this->ServiceRequest = $ServiceRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSlot
     */
    public function getSlot()
    {
        return $this->Slot;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSlot $Slot
     * @return $this
     */
    public function setSlot($Slot): static
    {
        $this->Slot = $Slot;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimen
     */
    public function getSpecimen()
    {
        return $this->Specimen;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimen $Specimen
     * @return $this
     */
    public function setSpecimen($Specimen): static
    {
        $this->Specimen = $Specimen;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimenDefinition
     */
    public function getSpecimenDefinition()
    {
        return $this->SpecimenDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSpecimenDefinition $SpecimenDefinition
     * @return $this
     */
    public function setSpecimenDefinition($SpecimenDefinition): static
    {
        $this->SpecimenDefinition = $SpecimenDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureDefinition
     */
    public function getStructureDefinition()
    {
        return $this->StructureDefinition;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureDefinition $StructureDefinition
     * @return $this
     */
    public function setStructureDefinition($StructureDefinition): static
    {
        $this->StructureDefinition = $StructureDefinition;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureMap
     */
    public function getStructureMap()
    {
        return $this->StructureMap;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRStructureMap $StructureMap
     * @return $this
     */
    public function setStructureMap($StructureMap): static
    {
        $this->StructureMap = $StructureMap;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubscription
     */
    public function getSubscription()
    {
        return $this->Subscription;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubscription $Subscription
     * @return $this
     */
    public function setSubscription($Subscription): static
    {
        $this->Subscription = $Subscription;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstance
     */
    public function getSubstance()
    {
        return $this->Substance;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstance $Substance
     * @return $this
     */
    public function setSubstance($Substance): static
    {
        $this->Substance = $Substance;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceNucleicAcid
     */
    public function getSubstanceNucleicAcid()
    {
        return $this->SubstanceNucleicAcid;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceNucleicAcid $SubstanceNucleicAcid
     * @return $this
     */
    public function setSubstanceNucleicAcid($SubstanceNucleicAcid): static
    {
        $this->SubstanceNucleicAcid = $SubstanceNucleicAcid;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstancePolymer
     */
    public function getSubstancePolymer()
    {
        return $this->SubstancePolymer;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstancePolymer $SubstancePolymer
     * @return $this
     */
    public function setSubstancePolymer($SubstancePolymer): static
    {
        $this->SubstancePolymer = $SubstancePolymer;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceProtein
     */
    public function getSubstanceProtein()
    {
        return $this->SubstanceProtein;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceProtein $SubstanceProtein
     * @return $this
     */
    public function setSubstanceProtein($SubstanceProtein): static
    {
        $this->SubstanceProtein = $SubstanceProtein;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceReferenceInformation
     */
    public function getSubstanceReferenceInformation()
    {
        return $this->SubstanceReferenceInformation;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceReferenceInformation $SubstanceReferenceInformation
     * @return $this
     */
    public function setSubstanceReferenceInformation($SubstanceReferenceInformation): static
    {
        $this->SubstanceReferenceInformation = $SubstanceReferenceInformation;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSourceMaterial
     */
    public function getSubstanceSourceMaterial()
    {
        return $this->SubstanceSourceMaterial;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSourceMaterial $SubstanceSourceMaterial
     * @return $this
     */
    public function setSubstanceSourceMaterial($SubstanceSourceMaterial): static
    {
        $this->SubstanceSourceMaterial = $SubstanceSourceMaterial;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSpecification
     */
    public function getSubstanceSpecification()
    {
        return $this->SubstanceSpecification;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSubstanceSpecification $SubstanceSpecification
     * @return $this
     */
    public function setSubstanceSpecification($SubstanceSpecification): static
    {
        $this->SubstanceSpecification = $SubstanceSpecification;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyDelivery
     */
    public function getSupplyDelivery()
    {
        return $this->SupplyDelivery;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyDelivery $SupplyDelivery
     * @return $this
     */
    public function setSupplyDelivery($SupplyDelivery): static
    {
        $this->SupplyDelivery = $SupplyDelivery;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyRequest
     */
    public function getSupplyRequest()
    {
        return $this->SupplyRequest;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRSupplyRequest $SupplyRequest
     * @return $this
     */
    public function setSupplyRequest($SupplyRequest): static
    {
        $this->SupplyRequest = $SupplyRequest;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTask
     */
    public function getTask()
    {
        return $this->Task;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTask $Task
     * @return $this
     */
    public function setTask($Task): static
    {
        $this->Task = $Task;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTerminologyCapabilities
     */
    public function getTerminologyCapabilities()
    {
        return $this->TerminologyCapabilities;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTerminologyCapabilities $TerminologyCapabilities
     * @return $this
     */
    public function setTerminologyCapabilities($TerminologyCapabilities): static
    {
        $this->TerminologyCapabilities = $TerminologyCapabilities;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestReport
     */
    public function getTestReport()
    {
        return $this->TestReport;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestReport $TestReport
     * @return $this
     */
    public function setTestReport($TestReport): static
    {
        $this->TestReport = $TestReport;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestScript
     */
    public function getTestScript()
    {
        return $this->TestScript;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTestScript $TestScript
     * @return $this
     */
    public function setTestScript($TestScript): static
    {
        $this->TestScript = $TestScript;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRValueSet
     */
    public function getValueSet()
    {
        return $this->ValueSet;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRValueSet $ValueSet
     * @return $this
     */
    public function setValueSet($ValueSet): static
    {
        $this->ValueSet = $ValueSet;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVerificationResult
     */
    public function getVerificationResult()
    {
        return $this->VerificationResult;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVerificationResult $VerificationResult
     * @return $this
     */
    public function setVerificationResult($VerificationResult): static
    {
        $this->VerificationResult = $VerificationResult;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVisionPrescription
     */
    public function getVisionPrescription()
    {
        return $this->VisionPrescription;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRDomainResource\FHIRVisionPrescription $VisionPrescription
     * @return $this
     */
    public function setVisionPrescription($VisionPrescription): static
    {
        $this->VisionPrescription = $VisionPrescription;
        return $this;
    }

    /**
     * @return \OpenEMR\FHIR\R4\FHIRResource\FHIRParameters
     */
    public function getParameters()
    {
        return $this->Parameters;
    }

    /**
     * @param \OpenEMR\FHIR\R4\FHIRResource\FHIRParameters $Parameters
     * @return $this
     */
    public function setParameters($Parameters): static
    {
        $this->Parameters = $Parameters;
        return $this;
    }

    /**
     * @return string
     */
    public function get_fhirElementName()
    {
        return $this->_fhirElementName;
    }

    /**
     * @param mixed $data
     */
    public function __construct($data = [])
    {
        if (is_object($data)) {
            $n = substr(strrchr($data::class, 'FHIR'), 4);
            $this->{"set{$n}"}($data);
        } elseif (is_array($data)) {
            if (($cnt = count($data)) > 1) {
                throw new \InvalidArgumentException("ResourceContainers may only contain 1 object, \"{$cnt}\" values provided");
            } else {
                $k = key($data);
                $this->{"set{$k}"}($data);
            }
        } elseif (null !== $data) {
            throw new \InvalidArgumentException('$data expected to be object or array, saw ' . gettype($data));
        }
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->get_fhirElementName();
    }

    /**
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->Account
            ?? $this->ActivityDefinition
            ?? $this->AdverseEvent
            ?? $this->AllergyIntolerance
            ?? $this->Appointment
            ?? $this->AppointmentResponse
            ?? $this->AuditEvent
            ?? $this->Basic
            ?? $this->Binary
            ?? $this->BiologicallyDerivedProduct
            ?? $this->BodyStructure
            ?? $this->Bundle
            ?? $this->CapabilityStatement
            ?? $this->CarePlan
            ?? $this->CareTeam
            ?? $this->CatalogEntry
            ?? $this->ChargeItem
            ?? $this->ChargeItemDefinition
            ?? $this->Claim
            ?? $this->ClaimResponse
            ?? $this->ClinicalImpression
            ?? $this->CodeSystem
            ?? $this->Communication
            ?? $this->CommunicationRequest
            ?? $this->CompartmentDefinition
            ?? $this->Composition
            ?? $this->ConceptMap
            ?? $this->Condition
            ?? $this->Consent
            ?? $this->Contract
            ?? $this->Coverage
            ?? $this->CoverageEligibilityRequest
            ?? $this->CoverageEligibilityResponse
            ?? $this->DetectedIssue
            ?? $this->Device
            ?? $this->DeviceDefinition
            ?? $this->DeviceMetric
            ?? $this->DeviceRequest
            ?? $this->DeviceUseStatement
            ?? $this->DiagnosticReport
            ?? $this->DocumentManifest
            ?? $this->DocumentReference
            ?? $this->EffectEvidenceSynthesis
            ?? $this->Encounter
            ?? $this->Endpoint
            ?? $this->EnrollmentRequest
            ?? $this->EnrollmentResponse
            ?? $this->EpisodeOfCare
            ?? $this->EventDefinition
            ?? $this->Evidence
            ?? $this->EvidenceVariable
            ?? $this->ExampleScenario
            ?? $this->ExplanationOfBenefit
            ?? $this->FamilyMemberHistory
            ?? $this->Flag
            ?? $this->Goal
            ?? $this->GraphDefinition
            ?? $this->Group
            ?? $this->GuidanceResponse
            ?? $this->HealthcareService
            ?? $this->ImagingStudy
            ?? $this->Immunization
            ?? $this->ImmunizationEvaluation
            ?? $this->ImmunizationRecommendation
            ?? $this->ImplementationGuide
            ?? $this->InsurancePlan
            ?? $this->Invoice
            ?? $this->Library
            ?? $this->Linkage
            ?? $this->List
            ?? $this->Location
            ?? $this->Measure
            ?? $this->MeasureReport
            ?? $this->Media
            ?? $this->Medication
            ?? $this->MedicationAdministration
            ?? $this->MedicationDispense
            ?? $this->MedicationKnowledge
            ?? $this->MedicationRequest
            ?? $this->MedicationStatement
            ?? $this->MedicinalProduct
            ?? $this->MedicinalProductAuthorization
            ?? $this->MedicinalProductContraindication
            ?? $this->MedicinalProductIndication
            ?? $this->MedicinalProductIngredient
            ?? $this->MedicinalProductInteraction
            ?? $this->MedicinalProductManufactured
            ?? $this->MedicinalProductPackaged
            ?? $this->MedicinalProductPharmaceutical
            ?? $this->MedicinalProductUndesirableEffect
            ?? $this->MessageDefinition
            ?? $this->MessageHeader
            ?? $this->MolecularSequence
            ?? $this->NamingSystem
            ?? $this->NutritionOrder
            ?? $this->Observation
            ?? $this->ObservationDefinition
            ?? $this->OperationDefinition
            ?? $this->OperationOutcome
            ?? $this->Organization
            ?? $this->OrganizationAffiliation
            ?? $this->Patient
            ?? $this->PaymentNotice
            ?? $this->PaymentReconciliation
            ?? $this->Person
            ?? $this->PlanDefinition
            ?? $this->Practitioner
            ?? $this->PractitionerRole
            ?? $this->Procedure
            ?? $this->Provenance
            ?? $this->Questionnaire
            ?? $this->QuestionnaireResponse
            ?? $this->RelatedPerson
            ?? $this->RequestGroup
            ?? $this->ResearchDefinition
            ?? $this->ResearchElementDefinition
            ?? $this->ResearchStudy
            ?? $this->ResearchSubject
            ?? $this->RiskAssessment
            ?? $this->RiskEvidenceSynthesis
            ?? $this->Schedule
            ?? $this->SearchParameter
            ?? $this->ServiceRequest
            ?? $this->Slot
            ?? $this->Specimen
            ?? $this->SpecimenDefinition
            ?? $this->StructureDefinition
            ?? $this->StructureMap
            ?? $this->Subscription
            ?? $this->Substance
            ?? $this->SubstanceNucleicAcid
            ?? $this->SubstancePolymer
            ?? $this->SubstanceProtein
            ?? $this->SubstanceReferenceInformation
            ?? $this->SubstanceSourceMaterial
            ?? $this->SubstanceSpecification
            ?? $this->SupplyDelivery
            ?? $this->SupplyRequest
            ?? $this->Task
            ?? $this->TerminologyCapabilities
            ?? $this->TestReport
            ?? $this->TestScript
            ?? $this->ValueSet
            ?? $this->VerificationResult
            ?? $this->VisionPrescription
            ?? $this->Parameters
            ?? null;
    }

    /**
     * @param bool $returnSXE
     * @param \SimpleXMLElement $sxe
     * @return string|\SimpleXMLElement
     */
    public function xmlSerialize($returnSXE = false, $sxe = null)
    {
        $sxe ??= new \SimpleXMLElement('<ResourceContainer xmlns="http://hl7.org/fhir"></ResourceContainer>');
        if (isset($this->Account)) {
            $this->Account->xmlSerialize(true, $sxe->addChild('Account'));
        } elseif (isset($this->ActivityDefinition)) {
            $this->ActivityDefinition->xmlSerialize(true, $sxe->addChild('ActivityDefinition'));
        } elseif (isset($this->AdverseEvent)) {
            $this->AdverseEvent->xmlSerialize(true, $sxe->addChild('AdverseEvent'));
        } elseif (isset($this->AllergyIntolerance)) {
            $this->AllergyIntolerance->xmlSerialize(true, $sxe->addChild('AllergyIntolerance'));
        } elseif (isset($this->Appointment)) {
            $this->Appointment->xmlSerialize(true, $sxe->addChild('Appointment'));
        } elseif (isset($this->AppointmentResponse)) {
            $this->AppointmentResponse->xmlSerialize(true, $sxe->addChild('AppointmentResponse'));
        } elseif (isset($this->AuditEvent)) {
            $this->AuditEvent->xmlSerialize(true, $sxe->addChild('AuditEvent'));
        } elseif (isset($this->Basic)) {
            $this->Basic->xmlSerialize(true, $sxe->addChild('Basic'));
        } elseif (isset($this->Binary)) {
            $this->Binary->xmlSerialize(true, $sxe->addChild('Binary'));
        } elseif (isset($this->BiologicallyDerivedProduct)) {
            $this->BiologicallyDerivedProduct->xmlSerialize(true, $sxe->addChild('BiologicallyDerivedProduct'));
        } elseif (isset($this->BodyStructure)) {
            $this->BodyStructure->xmlSerialize(true, $sxe->addChild('BodyStructure'));
        } elseif (isset($this->Bundle)) {
            $this->Bundle->xmlSerialize(true, $sxe->addChild('Bundle'));
        } elseif (isset($this->CapabilityStatement)) {
            $this->CapabilityStatement->xmlSerialize(true, $sxe->addChild('CapabilityStatement'));
        } elseif (isset($this->CarePlan)) {
            $this->CarePlan->xmlSerialize(true, $sxe->addChild('CarePlan'));
        } elseif (isset($this->CareTeam)) {
            $this->CareTeam->xmlSerialize(true, $sxe->addChild('CareTeam'));
        } elseif (isset($this->CatalogEntry)) {
            $this->CatalogEntry->xmlSerialize(true, $sxe->addChild('CatalogEntry'));
        } elseif (isset($this->ChargeItem)) {
            $this->ChargeItem->xmlSerialize(true, $sxe->addChild('ChargeItem'));
        } elseif (isset($this->ChargeItemDefinition)) {
            $this->ChargeItemDefinition->xmlSerialize(true, $sxe->addChild('ChargeItemDefinition'));
        } elseif (isset($this->Claim)) {
            $this->Claim->xmlSerialize(true, $sxe->addChild('Claim'));
        } elseif (isset($this->ClaimResponse)) {
            $this->ClaimResponse->xmlSerialize(true, $sxe->addChild('ClaimResponse'));
        } elseif (isset($this->ClinicalImpression)) {
            $this->ClinicalImpression->xmlSerialize(true, $sxe->addChild('ClinicalImpression'));
        } elseif (isset($this->CodeSystem)) {
            $this->CodeSystem->xmlSerialize(true, $sxe->addChild('CodeSystem'));
        } elseif (isset($this->Communication)) {
            $this->Communication->xmlSerialize(true, $sxe->addChild('Communication'));
        } elseif (isset($this->CommunicationRequest)) {
            $this->CommunicationRequest->xmlSerialize(true, $sxe->addChild('CommunicationRequest'));
        } elseif (isset($this->CompartmentDefinition)) {
            $this->CompartmentDefinition->xmlSerialize(true, $sxe->addChild('CompartmentDefinition'));
        } elseif (isset($this->Composition)) {
            $this->Composition->xmlSerialize(true, $sxe->addChild('Composition'));
        } elseif (isset($this->ConceptMap)) {
            $this->ConceptMap->xmlSerialize(true, $sxe->addChild('ConceptMap'));
        } elseif (isset($this->Condition)) {
            $this->Condition->xmlSerialize(true, $sxe->addChild('Condition'));
        } elseif (isset($this->Consent)) {
            $this->Consent->xmlSerialize(true, $sxe->addChild('Consent'));
        } elseif (isset($this->Contract)) {
            $this->Contract->xmlSerialize(true, $sxe->addChild('Contract'));
        } elseif (isset($this->Coverage)) {
            $this->Coverage->xmlSerialize(true, $sxe->addChild('Coverage'));
        } elseif (isset($this->CoverageEligibilityRequest)) {
            $this->CoverageEligibilityRequest->xmlSerialize(true, $sxe->addChild('CoverageEligibilityRequest'));
        } elseif (isset($this->CoverageEligibilityResponse)) {
            $this->CoverageEligibilityResponse->xmlSerialize(true, $sxe->addChild('CoverageEligibilityResponse'));
        } elseif (isset($this->DetectedIssue)) {
            $this->DetectedIssue->xmlSerialize(true, $sxe->addChild('DetectedIssue'));
        } elseif (isset($this->Device)) {
            $this->Device->xmlSerialize(true, $sxe->addChild('Device'));
        } elseif (isset($this->DeviceDefinition)) {
            $this->DeviceDefinition->xmlSerialize(true, $sxe->addChild('DeviceDefinition'));
        } elseif (isset($this->DeviceMetric)) {
            $this->DeviceMetric->xmlSerialize(true, $sxe->addChild('DeviceMetric'));
        } elseif (isset($this->DeviceRequest)) {
            $this->DeviceRequest->xmlSerialize(true, $sxe->addChild('DeviceRequest'));
        } elseif (isset($this->DeviceUseStatement)) {
            $this->DeviceUseStatement->xmlSerialize(true, $sxe->addChild('DeviceUseStatement'));
        } elseif (isset($this->DiagnosticReport)) {
            $this->DiagnosticReport->xmlSerialize(true, $sxe->addChild('DiagnosticReport'));
        } elseif (isset($this->DocumentManifest)) {
            $this->DocumentManifest->xmlSerialize(true, $sxe->addChild('DocumentManifest'));
        } elseif (isset($this->DocumentReference)) {
            $this->DocumentReference->xmlSerialize(true, $sxe->addChild('DocumentReference'));
        } elseif (isset($this->EffectEvidenceSynthesis)) {
            $this->EffectEvidenceSynthesis->xmlSerialize(true, $sxe->addChild('EffectEvidenceSynthesis'));
        } elseif (isset($this->Encounter)) {
            $this->Encounter->xmlSerialize(true, $sxe->addChild('Encounter'));
        } elseif (isset($this->Endpoint)) {
            $this->Endpoint->xmlSerialize(true, $sxe->addChild('Endpoint'));
        } elseif (isset($this->EnrollmentRequest)) {
            $this->EnrollmentRequest->xmlSerialize(true, $sxe->addChild('EnrollmentRequest'));
        } elseif (isset($this->EnrollmentResponse)) {
            $this->EnrollmentResponse->xmlSerialize(true, $sxe->addChild('EnrollmentResponse'));
        } elseif (isset($this->EpisodeOfCare)) {
            $this->EpisodeOfCare->xmlSerialize(true, $sxe->addChild('EpisodeOfCare'));
        } elseif (isset($this->EventDefinition)) {
            $this->EventDefinition->xmlSerialize(true, $sxe->addChild('EventDefinition'));
        } elseif (isset($this->Evidence)) {
            $this->Evidence->xmlSerialize(true, $sxe->addChild('Evidence'));
        } elseif (isset($this->EvidenceVariable)) {
            $this->EvidenceVariable->xmlSerialize(true, $sxe->addChild('EvidenceVariable'));
        } elseif (isset($this->ExampleScenario)) {
            $this->ExampleScenario->xmlSerialize(true, $sxe->addChild('ExampleScenario'));
        } elseif (isset($this->ExplanationOfBenefit)) {
            $this->ExplanationOfBenefit->xmlSerialize(true, $sxe->addChild('ExplanationOfBenefit'));
        } elseif (isset($this->FamilyMemberHistory)) {
            $this->FamilyMemberHistory->xmlSerialize(true, $sxe->addChild('FamilyMemberHistory'));
        } elseif (isset($this->Flag)) {
            $this->Flag->xmlSerialize(true, $sxe->addChild('Flag'));
        } elseif (isset($this->Goal)) {
            $this->Goal->xmlSerialize(true, $sxe->addChild('Goal'));
        } elseif (isset($this->GraphDefinition)) {
            $this->GraphDefinition->xmlSerialize(true, $sxe->addChild('GraphDefinition'));
        } elseif (isset($this->Group)) {
            $this->Group->xmlSerialize(true, $sxe->addChild('Group'));
        } elseif (isset($this->GuidanceResponse)) {
            $this->GuidanceResponse->xmlSerialize(true, $sxe->addChild('GuidanceResponse'));
        } elseif (isset($this->HealthcareService)) {
            $this->HealthcareService->xmlSerialize(true, $sxe->addChild('HealthcareService'));
        } elseif (isset($this->ImagingStudy)) {
            $this->ImagingStudy->xmlSerialize(true, $sxe->addChild('ImagingStudy'));
        } elseif (isset($this->Immunization)) {
            $this->Immunization->xmlSerialize(true, $sxe->addChild('Immunization'));
        } elseif (isset($this->ImmunizationEvaluation)) {
            $this->ImmunizationEvaluation->xmlSerialize(true, $sxe->addChild('ImmunizationEvaluation'));
        } elseif (isset($this->ImmunizationRecommendation)) {
            $this->ImmunizationRecommendation->xmlSerialize(true, $sxe->addChild('ImmunizationRecommendation'));
        } elseif (isset($this->ImplementationGuide)) {
            $this->ImplementationGuide->xmlSerialize(true, $sxe->addChild('ImplementationGuide'));
        } elseif (isset($this->InsurancePlan)) {
            $this->InsurancePlan->xmlSerialize(true, $sxe->addChild('InsurancePlan'));
        } elseif (isset($this->Invoice)) {
            $this->Invoice->xmlSerialize(true, $sxe->addChild('Invoice'));
        } elseif (isset($this->Library)) {
            $this->Library->xmlSerialize(true, $sxe->addChild('Library'));
        } elseif (isset($this->Linkage)) {
            $this->Linkage->xmlSerialize(true, $sxe->addChild('Linkage'));
        } elseif (isset($this->List)) {
            $this->List->xmlSerialize(true, $sxe->addChild('List'));
        } elseif (isset($this->Location)) {
            $this->Location->xmlSerialize(true, $sxe->addChild('Location'));
        } elseif (isset($this->Measure)) {
            $this->Measure->xmlSerialize(true, $sxe->addChild('Measure'));
        } elseif (isset($this->MeasureReport)) {
            $this->MeasureReport->xmlSerialize(true, $sxe->addChild('MeasureReport'));
        } elseif (isset($this->Media)) {
            $this->Media->xmlSerialize(true, $sxe->addChild('Media'));
        } elseif (isset($this->Medication)) {
            $this->Medication->xmlSerialize(true, $sxe->addChild('Medication'));
        } elseif (isset($this->MedicationAdministration)) {
            $this->MedicationAdministration->xmlSerialize(true, $sxe->addChild('MedicationAdministration'));
        } elseif (isset($this->MedicationDispense)) {
            $this->MedicationDispense->xmlSerialize(true, $sxe->addChild('MedicationDispense'));
        } elseif (isset($this->MedicationKnowledge)) {
            $this->MedicationKnowledge->xmlSerialize(true, $sxe->addChild('MedicationKnowledge'));
        } elseif (isset($this->MedicationRequest)) {
            $this->MedicationRequest->xmlSerialize(true, $sxe->addChild('MedicationRequest'));
        } elseif (isset($this->MedicationStatement)) {
            $this->MedicationStatement->xmlSerialize(true, $sxe->addChild('MedicationStatement'));
        } elseif (isset($this->MedicinalProduct)) {
            $this->MedicinalProduct->xmlSerialize(true, $sxe->addChild('MedicinalProduct'));
        } elseif (isset($this->MedicinalProductAuthorization)) {
            $this->MedicinalProductAuthorization->xmlSerialize(true, $sxe->addChild('MedicinalProductAuthorization'));
        } elseif (isset($this->MedicinalProductContraindication)) {
            $this->MedicinalProductContraindication->xmlSerialize(true, $sxe->addChild('MedicinalProductContraindication'));
        } elseif (isset($this->MedicinalProductIndication)) {
            $this->MedicinalProductIndication->xmlSerialize(true, $sxe->addChild('MedicinalProductIndication'));
        } elseif (isset($this->MedicinalProductIngredient)) {
            $this->MedicinalProductIngredient->xmlSerialize(true, $sxe->addChild('MedicinalProductIngredient'));
        } elseif (isset($this->MedicinalProductInteraction)) {
            $this->MedicinalProductInteraction->xmlSerialize(true, $sxe->addChild('MedicinalProductInteraction'));
        } elseif (isset($this->MedicinalProductManufactured)) {
            $this->MedicinalProductManufactured->xmlSerialize(true, $sxe->addChild('MedicinalProductManufactured'));
        } elseif (isset($this->MedicinalProductPackaged)) {
            $this->MedicinalProductPackaged->xmlSerialize(true, $sxe->addChild('MedicinalProductPackaged'));
        } elseif (isset($this->MedicinalProductPharmaceutical)) {
            $this->MedicinalProductPharmaceutical->xmlSerialize(true, $sxe->addChild('MedicinalProductPharmaceutical'));
        } elseif (isset($this->MedicinalProductUndesirableEffect)) {
            $this->MedicinalProductUndesirableEffect->xmlSerialize(true, $sxe->addChild('MedicinalProductUndesirableEffect'));
        } elseif (isset($this->MessageDefinition)) {
            $this->MessageDefinition->xmlSerialize(true, $sxe->addChild('MessageDefinition'));
        } elseif (isset($this->MessageHeader)) {
            $this->MessageHeader->xmlSerialize(true, $sxe->addChild('MessageHeader'));
        } elseif (isset($this->MolecularSequence)) {
            $this->MolecularSequence->xmlSerialize(true, $sxe->addChild('MolecularSequence'));
        } elseif (isset($this->NamingSystem)) {
            $this->NamingSystem->xmlSerialize(true, $sxe->addChild('NamingSystem'));
        } elseif (isset($this->NutritionOrder)) {
            $this->NutritionOrder->xmlSerialize(true, $sxe->addChild('NutritionOrder'));
        } elseif (isset($this->Observation)) {
            $this->Observation->xmlSerialize(true, $sxe->addChild('Observation'));
        } elseif (isset($this->ObservationDefinition)) {
            $this->ObservationDefinition->xmlSerialize(true, $sxe->addChild('ObservationDefinition'));
        } elseif (isset($this->OperationDefinition)) {
            $this->OperationDefinition->xmlSerialize(true, $sxe->addChild('OperationDefinition'));
        } elseif (isset($this->OperationOutcome)) {
            $this->OperationOutcome->xmlSerialize(true, $sxe->addChild('OperationOutcome'));
        } elseif (isset($this->Organization)) {
            $this->Organization->xmlSerialize(true, $sxe->addChild('Organization'));
        } elseif (isset($this->OrganizationAffiliation)) {
            $this->OrganizationAffiliation->xmlSerialize(true, $sxe->addChild('OrganizationAffiliation'));
        } elseif (isset($this->Patient)) {
            $this->Patient->xmlSerialize(true, $sxe->addChild('Patient'));
        } elseif (isset($this->PaymentNotice)) {
            $this->PaymentNotice->xmlSerialize(true, $sxe->addChild('PaymentNotice'));
        } elseif (isset($this->PaymentReconciliation)) {
            $this->PaymentReconciliation->xmlSerialize(true, $sxe->addChild('PaymentReconciliation'));
        } elseif (isset($this->Person)) {
            $this->Person->xmlSerialize(true, $sxe->addChild('Person'));
        } elseif (isset($this->PlanDefinition)) {
            $this->PlanDefinition->xmlSerialize(true, $sxe->addChild('PlanDefinition'));
        } elseif (isset($this->Practitioner)) {
            $this->Practitioner->xmlSerialize(true, $sxe->addChild('Practitioner'));
        } elseif (isset($this->PractitionerRole)) {
            $this->PractitionerRole->xmlSerialize(true, $sxe->addChild('PractitionerRole'));
        } elseif (isset($this->Procedure)) {
            $this->Procedure->xmlSerialize(true, $sxe->addChild('Procedure'));
        } elseif (isset($this->Provenance)) {
            $this->Provenance->xmlSerialize(true, $sxe->addChild('Provenance'));
        } elseif (isset($this->Questionnaire)) {
            $this->Questionnaire->xmlSerialize(true, $sxe->addChild('Questionnaire'));
        } elseif (isset($this->QuestionnaireResponse)) {
            $this->QuestionnaireResponse->xmlSerialize(true, $sxe->addChild('QuestionnaireResponse'));
        } elseif (isset($this->RelatedPerson)) {
            $this->RelatedPerson->xmlSerialize(true, $sxe->addChild('RelatedPerson'));
        } elseif (isset($this->RequestGroup)) {
            $this->RequestGroup->xmlSerialize(true, $sxe->addChild('RequestGroup'));
        } elseif (isset($this->ResearchDefinition)) {
            $this->ResearchDefinition->xmlSerialize(true, $sxe->addChild('ResearchDefinition'));
        } elseif (isset($this->ResearchElementDefinition)) {
            $this->ResearchElementDefinition->xmlSerialize(true, $sxe->addChild('ResearchElementDefinition'));
        } elseif (isset($this->ResearchStudy)) {
            $this->ResearchStudy->xmlSerialize(true, $sxe->addChild('ResearchStudy'));
        } elseif (isset($this->ResearchSubject)) {
            $this->ResearchSubject->xmlSerialize(true, $sxe->addChild('ResearchSubject'));
        } elseif (isset($this->RiskAssessment)) {
            $this->RiskAssessment->xmlSerialize(true, $sxe->addChild('RiskAssessment'));
        } elseif (isset($this->RiskEvidenceSynthesis)) {
            $this->RiskEvidenceSynthesis->xmlSerialize(true, $sxe->addChild('RiskEvidenceSynthesis'));
        } elseif (isset($this->Schedule)) {
            $this->Schedule->xmlSerialize(true, $sxe->addChild('Schedule'));
        } elseif (isset($this->SearchParameter)) {
            $this->SearchParameter->xmlSerialize(true, $sxe->addChild('SearchParameter'));
        } elseif (isset($this->ServiceRequest)) {
            $this->ServiceRequest->xmlSerialize(true, $sxe->addChild('ServiceRequest'));
        } elseif (isset($this->Slot)) {
            $this->Slot->xmlSerialize(true, $sxe->addChild('Slot'));
        } elseif (isset($this->Specimen)) {
            $this->Specimen->xmlSerialize(true, $sxe->addChild('Specimen'));
        } elseif (isset($this->SpecimenDefinition)) {
            $this->SpecimenDefinition->xmlSerialize(true, $sxe->addChild('SpecimenDefinition'));
        } elseif (isset($this->StructureDefinition)) {
            $this->StructureDefinition->xmlSerialize(true, $sxe->addChild('StructureDefinition'));
        } elseif (isset($this->StructureMap)) {
            $this->StructureMap->xmlSerialize(true, $sxe->addChild('StructureMap'));
        } elseif (isset($this->Subscription)) {
            $this->Subscription->xmlSerialize(true, $sxe->addChild('Subscription'));
        } elseif (isset($this->Substance)) {
            $this->Substance->xmlSerialize(true, $sxe->addChild('Substance'));
        } elseif (isset($this->SubstanceNucleicAcid)) {
            $this->SubstanceNucleicAcid->xmlSerialize(true, $sxe->addChild('SubstanceNucleicAcid'));
        } elseif (isset($this->SubstancePolymer)) {
            $this->SubstancePolymer->xmlSerialize(true, $sxe->addChild('SubstancePolymer'));
        } elseif (isset($this->SubstanceProtein)) {
            $this->SubstanceProtein->xmlSerialize(true, $sxe->addChild('SubstanceProtein'));
        } elseif (isset($this->SubstanceReferenceInformation)) {
            $this->SubstanceReferenceInformation->xmlSerialize(true, $sxe->addChild('SubstanceReferenceInformation'));
        } elseif (isset($this->SubstanceSourceMaterial)) {
            $this->SubstanceSourceMaterial->xmlSerialize(true, $sxe->addChild('SubstanceSourceMaterial'));
        } elseif (isset($this->SubstanceSpecification)) {
            $this->SubstanceSpecification->xmlSerialize(true, $sxe->addChild('SubstanceSpecification'));
        } elseif (isset($this->SupplyDelivery)) {
            $this->SupplyDelivery->xmlSerialize(true, $sxe->addChild('SupplyDelivery'));
        } elseif (isset($this->SupplyRequest)) {
            $this->SupplyRequest->xmlSerialize(true, $sxe->addChild('SupplyRequest'));
        } elseif (isset($this->Task)) {
            $this->Task->xmlSerialize(true, $sxe->addChild('Task'));
        } elseif (isset($this->TerminologyCapabilities)) {
            $this->TerminologyCapabilities->xmlSerialize(true, $sxe->addChild('TerminologyCapabilities'));
        } elseif (isset($this->TestReport)) {
            $this->TestReport->xmlSerialize(true, $sxe->addChild('TestReport'));
        } elseif (isset($this->TestScript)) {
            $this->TestScript->xmlSerialize(true, $sxe->addChild('TestScript'));
        } elseif (isset($this->ValueSet)) {
            $this->ValueSet->xmlSerialize(true, $sxe->addChild('ValueSet'));
        } elseif (isset($this->VerificationResult)) {
            $this->VerificationResult->xmlSerialize(true, $sxe->addChild('VerificationResult'));
        } elseif (isset($this->VisionPrescription)) {
            $this->VisionPrescription->xmlSerialize(true, $sxe->addChild('VisionPrescription'));
        } elseif (isset($this->Parameters)) {
            $this->Parameters->xmlSerialize(true, $sxe->addChild('Parameters'));
        }
        if ($returnSXE) {
            return $sxe;
        }
        return $sxe->saveXML();
    }

    /**
     * @return mixed
     */
    public function getResource()
    {
        return $this->jsonSerialize();
    }
}
