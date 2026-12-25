<?php

/**
 * Converts internal clinical data to a C-CDA document.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR <https://opencoreemr.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cda;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use OpenEMR\Cqm\Cql\Ucum\Ucum;
use OpenEMR\Services\CodeTypesService;
use Ramsey\Uuid\Uuid;

class InternalToCdaConverter
{
    private const NS_CDA = 'urn:hl7-org:v3';
    private const NS_SDTC = 'urn:hl7-org:sdtc';
    private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const DEFAULT_FACILITY_OID = '2.16.840.1.113883.19.5.99999.1';

    private DOMDocument $output;
    private DOMDocument $input;
    private DOMXPath $inputXpath;
    private int $clinicalNoteRefCounter = 0;
    /** Set while rendering the separate unstructured document. */
    private ?string $docTypeOverride = null;

    public function convert(string $internalXml): string
    {
        $root = $this->startDocument($internalXml);
        $this->renderHeader($root);
        $this->renderBody($root);
        return $this->serializeDocument();
    }

    /**
     * Build the separate unstructured document that carries the patient files
     * exported with a C-CDA (/CCDA/patient_files), or return '' when the input
     * has none. Node returned this as a second ClinicalDocument alongside the
     * main one; it shares the main document's header under the unstructured
     * document template and carries one nonXMLBody component per file, as
     * Node did.
     */
    public function convertUnstructured(string $internalXml): string
    {
        $root = $this->startDocument($internalXml);
        $files = $this->xpath('/CCDA/patient_files/component');
        if ($files->length === 0) {
            return '';
        }

        $this->docTypeOverride = 'unstructured';
        try {
            $this->renderHeader($root);
        } finally {
            $this->docTypeOverride = null;
        }
        foreach ($files as $file) {
            $root->appendChild($this->importIntoCdaNamespace($file));
        }
        return $this->serializeDocument();
    }

    private function startDocument(string $internalXml): DOMElement
    {
        $this->input = new DOMDocument();
        $result = $this->input->loadXML($internalXml, LIBXML_NONET);
        if ($result === false) {
            throw new \InvalidArgumentException('Failed to parse input XML');
        }
        $this->inputXpath = new DOMXPath($this->input);

        $this->output = new DOMDocument('1.0', 'UTF-8');
        $this->output->formatOutput = true;

        $xsl = $this->output->createProcessingInstruction(
            'xml-stylesheet',
            'type="text/xsl" href="CDA.xsl"'
        );
        $this->output->appendChild($xsl);

        $root = $this->createRootElement();
        $this->output->appendChild($root);
        return $root;
    }

    private function serializeDocument(): string
    {
        // II/@extension has a minimum length of 1 in the CDA schema: an empty one is dropped, not written.
        $xpath = new DOMXPath($this->output);
        foreach ($xpath->query('//id[@extension=""]') ?: [] as $emptyExtension) {
            if ($emptyExtension instanceof DOMElement) {
                $emptyExtension->removeAttribute('extension');
            }
        }
        $xml = $this->output->saveXML();
        if ($xml === false) {
            throw new \RuntimeException('Failed to serialize XML');
        }
        return $xml;
    }

    /**
     * Copy an input element and its subtree into the output document, placing
     * each element in the CDA namespace.
     */
    private function importIntoCdaNamespace(DOMElement $source): DOMElement
    {
        $copy = $this->output->createElementNS(self::NS_CDA, $source->nodeName);
        foreach ($source->attributes ?? [] as $attribute) {
            $copy->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
        }
        foreach ($source->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $copy->appendChild($this->importIntoCdaNamespace($child));
            } elseif ($child instanceof \DOMText) {
                $copy->appendChild($this->output->createTextNode($child->data));
            }
        }
        return $copy;
    }

    private function createRootElement(): DOMElement
    {
        $root = $this->output->createElementNS(self::NS_CDA, 'ClinicalDocument');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:voc', 'urn:hl7-org:v3/voc');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sdtc', self::NS_SDTC);
        return $root;
    }

    private function renderHeader(DOMElement $root): void
    {
        $this->renderDocumentMetadata($root);
        $this->renderRecordTarget($root);
        $this->renderAuthor($root);
        $this->renderCustodian($root);
        $this->renderInformationRecipient($root);
        $this->renderParticipants($root);
        $this->renderDocumentationOf($root);
        $this->renderComponentOf($root);
    }

    private function renderDocumentMetadata(DOMElement $root): void
    {
        $docType = $this->docTypeOverride ?? $this->xpathValue('/CCDA/doc_type');

        $docCode = '34133-9';
        $docName = 'Summarization of Episode Note';
        $docOid = '2.16.840.1.113883.10.20.22.1.2';

        if ($docType === 'referral') {
            $docCode = '57133-1';
            $docName = 'Referral Note';
            $docOid = '2.16.840.1.113883.10.20.22.1.14';
        } elseif ($docType === 'unstructured') {
            $docCode = '34133-9';
            $docName = 'Patient Documents';
            $docOid = '2.16.840.1.113883.10.20.22.1.10';
        }

        $realmCode = $this->createElement('realmCode');
        $realmCode->setAttribute('code', 'US');
        $root->appendChild($realmCode);

        $typeId = $this->createElement('typeId');
        $typeId->setAttribute('root', '2.16.840.1.113883.1.3');
        $typeId->setAttribute('extension', 'POCD_HD000040');
        $root->appendChild($typeId);

        // One plain US Realm Header templateId; appendVersionedTemplateId emits
        // the plain root too, so it is used for the first version only.
        $this->appendVersionedTemplateId($root, '2.16.840.1.113883.10.20.22.1.1', '2023-05-01');
        $this->appendTemplateId($root, '2.16.840.1.113883.10.20.22.1.1', '2015-08-01');
        $this->appendVersionedTemplateId($root, $docOid, '2015-08-01');

        // ClinicalDocument/id identifies this document instance and must be
        // unique (CDA R2); Node gave every document the same OE-DOC-0001. Each
        // export is a new document, so it also starts a new set at version 1.
        $this->appendId($root, $this->generateUuid());

        $code = $this->createElement('code');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', 'LOINC');
        $code->setAttribute('code', $docCode);
        $code->setAttribute('displayName', $docName);
        $root->appendChild($code);

        $root->appendChild($this->createElement('title', $docName));

        $createdTime = $this->xpathValue('/CCDA/created_time_timezone');
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setTimestampAttribute($effectiveTime, $createdTime);
        $root->appendChild($effectiveTime);

        $confidentiality = $this->createElement('confidentialityCode');
        $confidentiality->setAttribute('displayName', 'Normal');
        $confidentiality->setAttribute('code', 'N');
        $confidentiality->setAttribute('codeSystem', '2.16.840.1.113883.5.25');
        $confidentiality->setAttribute('codeSystemName', 'Confidentiality Code');
        $root->appendChild($confidentiality);

        $languageCode = $this->createElement('languageCode');
        $languageCode->setAttribute('code', 'en-US');
        $root->appendChild($languageCode);

        $setId = $this->createElement('setId');
        $setId->setAttribute('root', $this->generateUuid());
        $root->appendChild($setId);

        $versionNumber = $this->createElement('versionNumber');
        $versionNumber->setAttribute('value', '1');
        $root->appendChild($versionNumber);
    }

    private function renderRecordTarget(DOMElement $root): void
    {
        $recordTarget = $this->createElement('recordTarget');
        $patientRole = $this->createElement('patientRole');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid === '') {
            $facilityOid = self::DEFAULT_FACILITY_OID;
        }

        $patientUuid = $this->xpathValue('/CCDA/patient/uuid');
        $this->appendId($patientRole, $facilityOid, $patientUuid);

        $this->appendPatientAddress($patientRole);
        $this->appendPatientTelecoms($patientRole);
        $this->appendPatientDemographics($patientRole);
        $this->appendProviderOrganization($patientRole);

        $recordTarget->appendChild($patientRole);
        $root->appendChild($recordTarget);
    }

    private function appendPatientAddress(DOMElement $patientRole): void
    {
        $addr = $this->createElement('addr');
        $use = $this->xpathValue('/CCDA/patient/use');
        if ($use !== '') {
            $addr->setAttribute('use', $use);
        }

        $street = $this->xpathValue('/CCDA/patient/street[1]');
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }

        $city = $this->xpathValue('/CCDA/patient/city');
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }

        $state = $this->xpathValue('/CCDA/patient/state');
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }

        $postalCode = $this->xpathValue('/CCDA/patient/postalCode');
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }

        $country = $this->xpathValue('/CCDA/patient/country');
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));

        $useablePeriod = $this->output->createElement('useablePeriod');
        $this->setXsiType($useablePeriod, 'IVL_TS');
        $low = $this->createElement('low');
        $low->setAttribute('nullFlavor', 'UNK');
        $useablePeriod->appendChild($low);
        $addr->appendChild($useablePeriod);

        $patientRole->appendChild($addr);
    }

    private function appendPatientTelecoms(DOMElement $patientRole): void
    {
        $phoneHome = $this->xpathValue('/CCDA/patient/phone_home');
        if ($phoneHome !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phoneHome);
            $telecom->setAttribute('use', 'HP');
            $patientRole->appendChild($telecom);
        }

        $phoneMobile = $this->xpathValue('/CCDA/patient/phone_mobile');
        if ($phoneMobile !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phoneMobile);
            $telecom->setAttribute('use', 'MC');
            $patientRole->appendChild($telecom);
        }

        $phoneWork = $this->xpathValue('/CCDA/patient/phone_work');
        if ($phoneWork !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phoneWork);
            $telecom->setAttribute('use', 'WP');
            $patientRole->appendChild($telecom);
        }

        $phoneEmergency = $this->xpathValue('/CCDA/patient/phone_emergency');
        if ($phoneEmergency !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phoneEmergency);
            $telecom->setAttribute('use', 'EC');
            $patientRole->appendChild($telecom);
        }

        $email = $this->xpathValue('/CCDA/patient/email');
        if ($email !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'mailto:' . $email);
            $patientRole->appendChild($telecom);
        }

        // patientRole telecom is SHALL 1..* (CONF:1198-5280). Node emits none
        // when the patient has no phone or email, which fails validation, so
        // the unknown contact is carried as nullFlavor.
        if ($patientRole->getElementsByTagName('telecom')->length === 0) {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('nullFlavor', 'UNK');
            $patientRole->appendChild($telecom);
        }
    }

    private function appendPatientDemographics(DOMElement $patientRole): void
    {
        $patient = $this->createElement('patient');

        $patient->appendChild($this->createPersonName(
            family: $this->xpathValue('/CCDA/patient/lname'),
            given: $this->xpathValue('/CCDA/patient/fname'),
            middle: $this->xpathValue('/CCDA/patient/mname'),
            use: 'L',
            prefix: $this->xpathValue('/CCDA/patient/prefix'),
            suffix: $this->xpathValue('/CCDA/patient/suffix'),
        ));

        $genderCode = $this->xpathValue('/CCDA/patient/gender_code');
        $gender = $this->xpathValue('/CCDA/patient/gender');
        $adminGender = $this->createElement('administrativeGenderCode');
        $adminGender->setAttribute('code', $genderCode);
        $adminGender->setAttribute('codeSystem', '2.16.840.1.113883.5.1');
        $adminGender->setAttribute('codeSystemName', 'HL7 AdministrativeGender');
        $adminGender->setAttribute('displayName', strtoupper($gender));
        $patient->appendChild($adminGender);

        $dob = $this->xpathValue('/CCDA/patient/dob');
        $birthTime = $this->createElement('birthTime');
        $birthTime->setAttribute('value', $dob);
        $patient->appendChild($birthTime);

        $maritalStatus = $this->xpathValue('/CCDA/patient/status');
        $maritalStatusCode = $this->xpathValue('/CCDA/patient/status_code');
        // Only output maritalStatusCode if there's a valid status (not empty, not "0")
        if ($maritalStatus !== '' && $maritalStatusCode !== '' && $maritalStatusCode !== '0') {
            $maritalEl = $this->createElement('maritalStatusCode');
            $maritalEl->setAttribute('code', substr($maritalStatusCode, 0, 1));
            $maritalEl->setAttribute('displayName', strtoupper($maritalStatus));
            $maritalEl->setAttribute('codeSystem', '2.16.840.1.113883.5.2');
            $maritalEl->setAttribute('codeSystemName', 'HL7 Marital Status');
            $patient->appendChild($maritalEl);
        }

        $raceCode = $this->xpathValue('/CCDA/patient/race_code');
        $race = $this->xpathValue('/CCDA/patient/race');
        $raceEl = $this->createElement('raceCode');
        $this->applyCodedOrNullFlavor($raceEl, $raceCode, $race, '2.16.840.1.113883.6.238', 'Race and Ethnicity - CDC');
        $patient->appendChild($raceEl);

        $sdtcRace = $this->output->createElementNS(self::NS_SDTC, 'sdtc:raceCode');
        $raceGroupCode = $this->xpathValue('/CCDA/patient/race_group_code');
        if ($raceGroupCode !== '') {
            $sdtcRace->setAttribute('code', $raceGroupCode);
            $sdtcRace->setAttribute('codeSystem', '2.16.840.1.113883.6.238');
        } else {
            $sdtcRace->setAttribute('nullFlavor', 'UNK');
        }
        $patient->appendChild($sdtcRace);

        $ethnicityCode = $this->xpathValue('/CCDA/patient/ethnicity_code');
        $ethnicity = $this->xpathValue('/CCDA/patient/ethnicity');
        $ethnicEl = $this->createElement('ethnicGroupCode');
        $this->applyCodedOrNullFlavor($ethnicEl, $ethnicityCode, $ethnicity, '2.16.840.1.113883.6.238', 'Race and Ethnicity - CDC');
        $patient->appendChild($ethnicEl);

        $this->appendLanguageCommunication($patient);

        $patientRole->appendChild($patient);
    }

    private function appendLanguageCommunication(DOMElement $patient): void
    {
        $langCode = $this->xpathValue('/CCDA/patient/language_code');
        if ($langCode === '') {
            return;
        }

        $langComm = $this->createElement('languageCommunication');

        // The language code is emitted as supplied. Node passes it through
        // unchanged (headerLevel.js languageCommunication, leafLevel.input);
        // appending a region turned a scenario's "en" into "en-US".
        $code = $this->createElement('languageCode');
        $code->setAttribute('code', $langCode);
        $langComm->appendChild($code);

        $modeCode = $this->createElement('modeCode');
        $modeCode->setAttribute('displayName', 'Expressed spoken');
        $modeCode->setAttribute('code', 'ESP');
        $modeCode->setAttribute('codeSystem', '2.16.840.1.113883.5.60');
        $modeCode->setAttribute('codeSystemName', 'LanguageAbilityMode');
        $langComm->appendChild($modeCode);

        $proficiency = $this->createElement('proficiencyLevelCode');
        $proficiency->setAttribute('code', 'G');
        $proficiency->setAttribute('displayName', 'Good');
        $proficiency->setAttribute('codeSystem', '2.16.840.1.113883.5.61');
        $proficiency->setAttribute('codeSystemName', 'LanguageAbilityProficiency');
        $langComm->appendChild($proficiency);

        $pref = $this->createElement('preferenceInd');
        $pref->setAttribute('value', 'true');
        $langComm->appendChild($pref);

        $patient->appendChild($langComm);
    }

    /**
     * Append a work address. When no street/city/state/postalCode is known the
     * node service collapses the whole element to <addr nullFlavor="NI"/> rather
     * than emitting empty ST parts (which are IG datatype violations). Populated
     * addresses omit any individually empty part.
     */
    private function appendWorkAddress(
        DOMElement $parent,
        string $street,
        string $city,
        string $state,
        string $postalCode,
        string $country,
        bool $workUse = true,
    ): void {
        $addr = $this->createElement('addr');
        if ($street === '' && $city === '' && $state === '' && $postalCode === '') {
            $addr->setAttribute('nullFlavor', 'NI');
            $parent->appendChild($addr);
            return;
        }
        if ($workUse) {
            $addr->setAttribute('use', 'WP');
        }
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }
        $parent->appendChild($addr);
    }

    private function appendProviderOrganization(DOMElement $patientRole): void
    {
        $provOrg = $this->createElement('providerOrganization');

        $npi = $this->xpathValue('/CCDA/encounter_provider/facility_npi');
        $id = $this->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.4.6');
        if ($npi !== '') {
            $id->setAttribute('extension', $npi);
        }
        $provOrg->appendChild($id);

        // providerOrganization name and telecom are both SHALL 1..* (CONF:5419,
        // CONF:5420). Node omits the telecom when the facility has no phone and
        // emits an empty <name/>; both fail validation, so an unknown value is
        // carried as nullFlavor rather than omitted or emitted empty.
        $name = $this->xpathValue('/CCDA/encounter_provider/facility_name');
        if ($name !== '') {
            $provOrg->appendChild($this->createElement('name', $name));
        } else {
            $nameEl = $this->createElement('name');
            $nameEl->setAttribute('nullFlavor', 'UNK');
            $provOrg->appendChild($nameEl);
        }

        $phone = $this->xpathValue('/CCDA/encounter_provider/facility_phone');
        $telecom = $this->createElement('telecom');
        if ($phone !== '') {
            // A TEL value is a URL; Node omitted the tel: scheme here only.
            $telecom->setAttribute('use', 'WP');
            $telecom->setAttribute('value', 'tel:' . $phone);
        } else {
            $telecom->setAttribute('nullFlavor', 'UNK');
        }
        $provOrg->appendChild($telecom);

        $this->appendWorkAddress(
            $provOrg,
            $this->xpathValue('/CCDA/encounter_provider/facility_street'),
            $this->xpathValue('/CCDA/encounter_provider/facility_city'),
            $this->xpathValue('/CCDA/encounter_provider/facility_state'),
            $this->xpathValue('/CCDA/encounter_provider/facility_postal_code'),
            $this->xpathValue('/CCDA/encounter_provider/facility_country_code'),
        );

        $patientRole->appendChild($provOrg);
    }

    private function renderAuthor(DOMElement $root): void
    {
        $author = $this->createElement('author');

        // Document-level provenance: ClinicalDocument/author/time is when the
        // content was authored, not when the document was rendered. Node uses
        // created_time_timezone (serveccda.js populateHeader), which emits the
        // generation timestamp.
        $time = $this->createElement('time');
        $this->setTimestampAttribute($time, $this->resolveDocumentAuthorTime());
        $author->appendChild($time);

        $assignedAuthor = $this->createElement('assignedAuthor');

        $npi = $this->xpathValue('/CCDA/author/npi');
        $authorUuid = $this->xpathValue('/CCDA/author/id');
        $id = $this->createElement('id');
        if ($npi !== '') {
            $id->setAttribute('root', '2.16.840.1.113883.4.6');
            $id->setAttribute('extension', $npi);
        } else {
            $id->setAttribute('root', $authorUuid);
        }
        $assignedAuthor->appendChild($id);

        // Node guards the author code element with existsWhen propertyNotEmpty
        // ('code') (headerLevel.js:372-375), omitting it entirely when the type
        // code is unknown rather than emitting empty coded attributes.
        $authorTypeCode = $this->xpathValue('/CCDA/author/physician_type_code');
        if ($authorTypeCode !== '') {
            $code = $this->createElement('code');
            $this->applyCodedOrNullFlavor(
                $code,
                $authorTypeCode,
                $this->xpathValue('/CCDA/author/physician_type'),
                $this->xpathValue('/CCDA/author/physician_type_system'),
                $this->xpathValue('/CCDA/author/physician_type_system_name'),
            );
            $assignedAuthor->appendChild($code);
        }

        $this->appendWorkAddress(
            $assignedAuthor,
            $this->xpathValue('/CCDA/author/streetAddressLine'),
            $this->xpathValue('/CCDA/author/city'),
            $this->xpathValue('/CCDA/author/state'),
            $this->xpathValue('/CCDA/author/postalCode'),
            $this->xpathValue('/CCDA/author/country'),
        );

        // assignedAuthor telecom is SHALL 1..* (CONF:1198-5428). Node omits it
        // when no contact number is known, which fails validation, so an
        // unknown number is carried as nullFlavor, as for providerOrganization
        // and the custodian.
        $authorPhone = $this->xpathValue('/CCDA/author/phone');
        if ($authorPhone === '') {
            $authorPhone = $this->xpathValue('/CCDA/author/telecom');
        }
        $authorTelecom = $this->createElement('telecom');
        if ($authorPhone !== '') {
            $authorTelecom->setAttribute('value', 'tel:' . $authorPhone);
            $authorTelecom->setAttribute('use', 'WP');
        } else {
            $authorTelecom->setAttribute('nullFlavor', 'UNK');
        }
        $assignedAuthor->appendChild($authorTelecom);

        $assignedPerson = $this->createElement('assignedPerson');
        $assignedPerson->appendChild($this->createPersonName(
            family: $this->xpathValue('/CCDA/author/lname'),
            given: $this->xpathValue('/CCDA/author/fname'),
        ));
        $assignedAuthor->appendChild($assignedPerson);

        $this->appendRepresentedOrganization($assignedAuthor);

        $author->appendChild($assignedAuthor);
        $root->appendChild($author);
    }

    /**
     * An organization name: the text when known, otherwise nullFlavor="UNK".
     * An empty <name/> fails validateST, and a placeholder asserts a name the
     * record does not hold.
     */
    private function createOrganizationName(string $name): DOMElement
    {
        if ($name !== '') {
            return $this->createElement('name', $name);
        }
        $nameEl = $this->createElement('name');
        $nameEl->setAttribute('nullFlavor', 'UNK');
        return $nameEl;
    }

    private function appendRepresentedOrganization(DOMElement $assignedAuthor): void
    {
        $repOrg = $this->createElement('representedOrganization');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid === '') {
            $facilityOid = self::DEFAULT_FACILITY_OID;
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid);
        $repOrg->appendChild($id);

        $name = $this->xpathValue('/CCDA/encounter_provider/facility_name');
        $repOrg->appendChild($this->createOrganizationName($name));

        $phone = $this->xpathValue('/CCDA/encounter_provider/facility_phone');
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $telecom->setAttribute('use', 'WP');
            $repOrg->appendChild($telecom);
        }

        $this->appendWorkAddress(
            $repOrg,
            $this->xpathValue('/CCDA/encounter_provider/facility_street'),
            $this->xpathValue('/CCDA/encounter_provider/facility_city'),
            $this->xpathValue('/CCDA/encounter_provider/facility_state'),
            $this->xpathValue('/CCDA/encounter_provider/facility_postal_code'),
            $this->xpathValue('/CCDA/encounter_provider/facility_country_code'),
        );

        $assignedAuthor->appendChild($repOrg);
    }

    private function renderCustodian(DOMElement $root): void
    {
        $custodian = $this->createElement('custodian');
        $assignedCustodian = $this->createElement('assignedCustodian');
        $repCustOrg = $this->createElement('representedCustodianOrganization');

        $npi = $this->xpathValue('/CCDA/encounter_provider/facility_npi');
        $id = $this->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.4.6');
        if ($npi !== '') {
            $id->setAttribute('extension', $npi);
        }
        $repCustOrg->appendChild($id);

        // representedCustodianOrganization name is SHALL 1..1 and telecom is
        // SHALL 1..*. An empty <name/> fails validateST, and a bare "tel:" with
        // no number is not a usable TEL value, so an unknown value is carried as
        // nullFlavor rather than emitted empty.
        $name = $this->xpathValue('/CCDA/custodian/name');
        if ($name !== '') {
            $repCustOrg->appendChild($this->createElement('name', $name));
        } else {
            $nameEl = $this->createElement('name');
            $nameEl->setAttribute('nullFlavor', 'UNK');
            $repCustOrg->appendChild($nameEl);
        }

        $phone = $this->xpathValue('/CCDA/custodian/telecom');
        $telecom = $this->createElement('telecom');
        if ($phone !== '') {
            $telecom->setAttribute('value', 'tel:' . $phone);
            $telecom->setAttribute('use', 'WP');
        } else {
            $telecom->setAttribute('nullFlavor', 'UNK');
        }
        $repCustOrg->appendChild($telecom);

        $this->appendWorkAddress(
            $repCustOrg,
            $this->xpathValue('/CCDA/custodian/streetAddressLine'),
            $this->xpathValue('/CCDA/custodian/city'),
            $this->xpathValue('/CCDA/custodian/state'),
            $this->xpathValue('/CCDA/custodian/postalCode'),
            $this->xpathValue('/CCDA/custodian/country'),
            workUse: false,
        );

        $assignedCustodian->appendChild($repCustOrg);
        $custodian->appendChild($assignedCustodian);
        $root->appendChild($custodian);
    }

    private function renderInformationRecipient(DOMElement $root): void
    {
        $fname = $this->xpathValue('/CCDA/information_recipient/fname');
        $lname = $this->xpathValue('/CCDA/information_recipient/lname');
        $org = $this->xpathValue('/CCDA/information_recipient/organization');

        $infoRecipient = $this->createElement('informationRecipient');
        $intendedRecipient = $this->createElement('intendedRecipient');

        $recipient = $this->createElement('informationRecipient');
        $name = $this->createElement('name');
        $name->appendChild($this->createElement('family', $lname !== '' ? $lname : null));
        if ($fname !== '') {
            $name->appendChild($this->createElement('given', $fname));
        }
        $recipient->appendChild($name);
        $intendedRecipient->appendChild($recipient);

        $receivedOrg = $this->createElement('receivedOrganization');
        $receivedOrg->appendChild($this->createOrganizationName($org));
        $intendedRecipient->appendChild($receivedOrg);

        $infoRecipient->appendChild($intendedRecipient);
        $root->appendChild($infoRecipient);
    }

    private function renderParticipants(DOMElement $root): void
    {
        // Node merges both sources into the header participant list
        // (serveccda.js populateHeader: document_participants.participant plus
        // patient.related_persons.participant). Related persons carry the
        // Personal Relationship Role Type code (GRPRN, SPS, ...) that the ONC
        // scenarios check for; omitting them drops those findings entirely.
        foreach ($this->xpath('/CCDA/document_participants/participant') as $participantEl) {
            $this->renderParticipant($root, $participantEl);
        }
        foreach ($this->xpath('/CCDA/patient/related_persons/participant') as $participantEl) {
            $this->renderParticipant($root, $participantEl);
        }
    }

    private function renderParticipant(DOMElement $root, DOMElement $participantEl): void
    {
        $type = $this->xpathValue('type', $participantEl);
        if ($type === '') {
            return;
        }

        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', $type);

        $this->appendTemplateId($participant, '2.16.840.1.113883.10.20.22.5.8', '2023-05-01');

        $dateTime = $this->xpathValue('date_time', $participantEl);
        $time = $this->createElement('time');
        $this->setTimestampAttribute($time, $dateTime);
        $participant->appendChild($time);

        $associatedEntity = $this->createElement('associatedEntity');
        // Related persons carry class_code (PRS); document participants default
        // to ASSIGNED, matching node's populateParticipant fallback.
        $classCode = $this->xpathValue('class_code', $participantEl);
        $associatedEntity->setAttribute('classCode', $classCode !== '' ? $classCode : 'ASSIGNED');

        // When an NPI is present the id is the NPI in the CMS root; otherwise it
        // is the organization's own id with its extension. Node keys the whole
        // pair off organization_npi, so the extension must follow the root it
        // belongs to rather than being appended to whichever root was chosen.
        $orgId = $this->xpathValue('organization_id', $participantEl);
        $orgNpi = $this->xpathValue('organization_npi', $participantEl);
        $orgExt = $this->xpathValue('organization_ext', $participantEl);
        $id = $this->createElement('id');
        if ($orgNpi !== '') {
            $id->setAttribute('root', '2.16.840.1.113883.4.6');
            $id->setAttribute('extension', $orgNpi);
        } else {
            $id->setAttribute('root', $orgId);
            if ($orgExt !== '') {
                $id->setAttribute('extension', $orgExt);
            }
        }
        $associatedEntity->appendChild($id);

        $code = $this->createElement('code');
        $taxonomy = $this->xpathValue('organization_taxonomy', $participantEl);
        $relationshipCode = $this->xpathValue('code', $participantEl);
        if ($taxonomy !== '') {
            // Provider taxonomy stays in NUCC (2.16.840.1.113883.6.101). Node
            // labels every participant code with the Personal Relationship Role
            // Type value set regardless of which code it picked; NUCC is the
            // correct system for a taxonomy code, so this is a deliberate
            // divergence from node.
            $code->setAttribute('code', $taxonomy);
            $code->setAttribute('codeSystem', '2.16.840.1.113883.6.101');
            $taxDesc = $this->xpathValue('organization_taxonomy_desc', $participantEl);
            if ($taxDesc !== '') {
                $code->setAttribute('displayName', $taxDesc);
            }
        } elseif ($relationshipCode !== '') {
            // Related person relationship (GRPRN, SPS, ...) from the HL7
            // Personal Relationship Role Type value set.
            $code->setAttribute('code', $this->cleanCode($relationshipCode));
            $code->setAttribute('codeSystem', '2.16.840.1.113883.1.11.19563');
            $code->setAttribute('codeSystemName', 'Personal Relationship Role Type Value Set');
        } else {
            $code->setAttribute('nullFlavor', 'UNK');
        }
        $associatedEntity->appendChild($code);

        $addrUse = $this->xpathValue('address_use', $participantEl);
        $addr = $this->createElement('addr');
        if ($addrUse !== '') {
            $addr->setAttribute('use', $addrUse);
        }
        $street = $this->xpathValue('street', $participantEl);
        $city = $this->xpathValue('city', $participantEl);
        $state = $this->xpathValue('state', $participantEl);
        $postalCode = $this->xpathValue('postalCode', $participantEl);
        if ($postalCode === '') {
            $postalCode = $this->xpathValue('zip', $participantEl);
        }
        $country = $this->xpathValue('country', $participantEl);
        // The IG's Related Person addr wants nullFlavor'd ST parts when unknown,
        // but node emits only the populated parts plus country. Match node; the
        // omitted parts are a spec variation for a follow-up issue.
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));
        $associatedEntity->appendChild($addr);

        $fname = $this->xpathValue('fname', $participantEl);
        $lname = $this->xpathValue('lname', $participantEl);
        if ($fname !== '' || $lname !== '') {
            $assocPerson = $this->createElement('associatedPerson');
            $assocPerson->setAttribute('classCode', 'PSN');
            $assocPerson->setAttribute('determinerCode', 'INSTANCE');
            $name = $this->createElement('name');
            if ($lname !== '') {
                $name->appendChild($this->createElement('family', $lname));
            }
            if ($fname !== '') {
                $name->appendChild($this->createElement('given', $fname));
            }
            $assocPerson->appendChild($name);
            $associatedEntity->appendChild($assocPerson);
        }

        $participant->appendChild($associatedEntity);
        $root->appendChild($participant);
    }

    private function renderDocumentationOf(DOMElement $root): void
    {
        $documentationOf = $this->createElement('documentationOf');
        $documentationOf->setAttribute('typeCode', 'DOC');

        $serviceEvent = $this->createElement('serviceEvent');
        $serviceEvent->setAttribute('classCode', 'PCPR');

        $code = $this->createElement('code');
        $code->setAttribute('nullFlavor', 'UNK');
        $serviceEvent->appendChild($code);

        $effectiveTime = $this->createElement('effectiveTime');
        $timeStart = $this->xpathValue('/CCDA/time_start');
        $timeEnd = $this->xpathValue('/CCDA/time_end');
        $low = $this->createElement('low');
        $this->setTimestampAttribute($low, $timeStart);
        $effectiveTime->appendChild($low);
        $high = $this->createElement('high');
        $this->setTimestampAttribute($high, $timeEnd);
        $effectiveTime->appendChild($high);
        $serviceEvent->appendChild($effectiveTime);

        $this->renderPerformer($serviceEvent);

        $documentationOf->appendChild($serviceEvent);
        $root->appendChild($documentationOf);
    }

    private function renderPerformer(DOMElement $serviceEvent): void
    {
        $performer = $this->createElement('performer');
        $performer->setAttribute('typeCode', 'PRF');

        $assignedEntity = $this->createElement('assignedEntity');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid === '') {
            $facilityOid = self::DEFAULT_FACILITY_OID;
        }

        $providerNpi = $this->xpathValue('/CCDA/primary_care_provider/provider/npi');
        $providerTableId = $this->xpathValue('/CCDA/primary_care_provider/provider/table_id');
        $authorUuid = '';
        $familyName = $this->xpathValue('/CCDA/primary_care_provider/provider/lname');
        $givenName = $this->xpathValue('/CCDA/primary_care_provider/provider/fname');
        $taxonomy = $this->xpathValue('/CCDA/primary_care_provider/provider/taxonomy');
        $taxonomyDesc = $this->xpathValue('/CCDA/primary_care_provider/provider/taxonomy_description');
        // Every field must describe one person, so the author stands in only when
        // the patient has no primary care provider at all.
        if ($providerNpi . $providerTableId . $familyName . $givenName === '') {
            $providerNpi = $this->xpathValue('/CCDA/author/npi');
            $authorUuid = $this->xpathValue('/CCDA/author/id');
            $familyName = $this->xpathValue('/CCDA/author/lname');
            $givenName = $this->xpathValue('/CCDA/author/fname');
            // The author's specialty can also be a SNOMED CT code, which is not a taxonomy code.
            $isTaxonomy = in_array(
                $this->xpathValue('/CCDA/author/physician_type_system'),
                [CodeTypesService::CODE_TYPE_OID_HEALTHCARE_PROVIDER_TAXONOMY, '2.16.840.1.113883.6.101'],
                true
            );
            $taxonomy = $isTaxonomy ? $this->xpathValue('/CCDA/author/physician_type_code') : '';
            $taxonomyDesc = $isTaxonomy ? $this->xpathValue('/CCDA/author/physician_type') : '';
        }

        $id = $this->createElement('id');
        if ($providerNpi !== '') {
            $id->setAttribute('root', '2.16.840.1.113883.4.6');
            $id->setAttribute('extension', $providerNpi);
        } elseif ($authorUuid !== '') {
            $id->setAttribute('root', $authorUuid);
        } else {
            $id->setAttribute('root', $facilityOid);
            $id->setAttribute('extension', $providerTableId !== '' ? $providerTableId : 'NI');
        }
        $assignedEntity->appendChild($id);

        $code = $this->createElement('code');
        $this->applyCodedOrNullFlavor(
            $code,
            $taxonomy,
            $taxonomyDesc,
            '2.16.840.1.113883.6.101',
            'NUCC Health Care Provider Taxonomy',
        );
        $originalText = $this->createElement('originalText', 'Care Team Member');
        $code->appendChild($originalText);
        $assignedEntity->appendChild($code);

        $addr = $this->createElement('addr');
        $street = $this->xpathValue('/CCDA/encounter_provider/facility_street');
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }
        $city = $this->xpathValue('/CCDA/encounter_provider/facility_city');
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }
        $state = $this->xpathValue('/CCDA/encounter_provider/facility_state');
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }
        $postalCode = $this->xpathValue('/CCDA/encounter_provider/facility_postal_code');
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }
        $country = $this->xpathValue('/CCDA/encounter_provider/facility_country_code');
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));
        $assignedEntity->appendChild($addr);

        $phone = $this->xpathValue('/CCDA/encounter_provider/facility_phone');
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $assignedEntity->appendChild($telecom);
        }

        $assignedPerson = $this->createElement('assignedPerson');
        $assignedPerson->appendChild($this->createPersonName(
            family: $familyName,
            given: $givenName,
        ));
        $assignedEntity->appendChild($assignedPerson);

        $performer->appendChild($assignedEntity);
        $serviceEvent->appendChild($performer);
    }

    private function renderComponentOf(DOMElement $root): void
    {
        $encounters = $this->xpath('/CCDA/encounter_list/encounter');
        if ($encounters->length !== 1) {
            return;
        }

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid === '') {
            $facilityOid = self::DEFAULT_FACILITY_OID;
        }

        $componentOf = $this->createElement('componentOf');
        $encompassingEncounter = $this->createElement('encompassingEncounter');

        $patientId = $this->xpathValue('/CCDA/patient/id');
        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid);
        $id->setAttribute('extension', 'PT-' . $patientId);
        $encompassingEncounter->appendChild($id);

        $encounterDate = $this->xpathValue('/CCDA/primary_diagnosis/encounter_date');
        $encounterEndDate = $this->xpathValue('/CCDA/primary_diagnosis/encounter_end_date');
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setTimestampAttribute($low, $encounterDate);
        $effectiveTime->appendChild($low);
        $high = $this->createElement('high');
        $this->setTimestampAttribute($high, $encounterEndDate);
        $effectiveTime->appendChild($high);
        $encompassingEncounter->appendChild($effectiveTime);

        $this->appendResponsibleParty($encompassingEncounter, $facilityOid);
        $this->appendEncounterParticipant($encompassingEncounter, $facilityOid);

        $componentOf->appendChild($encompassingEncounter);
        $root->appendChild($componentOf);
    }

    private function appendResponsibleParty(DOMElement $encompassingEncounter, string $facilityOid): void
    {
        $responsibleParty = $this->createElement('responsibleParty');
        $assignedEntity = $this->createElement('assignedEntity');

        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid);
        $assignedEntity->appendChild($id);

        $assignedPerson = $this->createElement('assignedPerson');
        $assignedPerson->appendChild($this->createPersonName(
            family: $this->xpathValue('/CCDA/author/lname'),
            given: $this->xpathValue('/CCDA/author/fname'),
        ));
        $assignedEntity->appendChild($assignedPerson);

        $responsibleParty->appendChild($assignedEntity);
        $encompassingEncounter->appendChild($responsibleParty);
    }

    private function appendEncounterParticipant(DOMElement $encompassingEncounter, string $facilityOid): void
    {
        $lname = $this->xpathValue('/CCDA/author/lname');
        if ($lname === '') {
            return;
        }

        $encounterParticipant = $this->createElement('encounterParticipant');
        $encounterParticipant->setAttribute('typeCode', 'ATND');
        $assignedEntity = $this->createElement('assignedEntity');

        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid);
        $assignedEntity->appendChild($id);

        $addr = $this->createElement('addr');
        $addr->setAttribute('use', 'WP');
        $street = $this->xpathValue('/CCDA/encounter_provider/facility_street');
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }
        $city = $this->xpathValue('/CCDA/encounter_provider/facility_city');
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }
        $state = $this->xpathValue('/CCDA/encounter_provider/facility_state');
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }
        $postalCode = $this->xpathValue('/CCDA/encounter_provider/facility_postal_code');
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }
        $country = $this->xpathValue('/CCDA/encounter_provider/facility_country_code');
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));
        $assignedEntity->appendChild($addr);

        $phone = $this->xpathValue('/CCDA/encounter_provider/facility_phone');
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $telecom->setAttribute('use', 'WP');
            $assignedEntity->appendChild($telecom);
        }

        $assignedPerson = $this->createElement('assignedPerson');
        // $lname guaranteed non-empty due to early return above
        $assignedPerson->appendChild($this->createPersonName(
            family: $lname,
            given: $this->xpathValue('/CCDA/author/fname'),
        ));
        $assignedEntity->appendChild($assignedPerson);

        $encounterParticipant->appendChild($assignedEntity);
        $encompassingEncounter->appendChild($encounterParticipant);
    }

    private function formatTimestamp(string $input): string
    {
        $input = trim($input);
        // Node.js moment.js produces "Invalid date" for empty/invalid dates
        if ($input === '' || $input === '0000-00-00 00:00:00') {
            return 'Invalid date';
        }

        // Extract timezone offset before stripping characters (handles both + and -)
        $offset = '+0000';
        if (preg_match('/([+-]\d{4})$/', $input, $matches) === 1) {
            $offset = $matches[1];
            $input = substr($input, 0, -5);
        }

        // Strip formatting characters from date/time portion
        $input = str_replace([' ', '-', ':'], '', $input);

        if (strlen($input) >= 12) {
            return substr($input, 0, 12) . $offset;
        }
        return $input;
    }

    private function renderBody(DOMElement $root): void
    {
        $component = $this->createElement('component');
        $structuredBody = $this->createElement('structuredBody');

        $this->renderCareTeamSection($structuredBody);
        $this->renderAllergiesSection($structuredBody);
        $this->renderMedicationsSection($structuredBody);
        $this->renderProblemsSection($structuredBody);
        $this->renderProceduresSection($structuredBody);
        $this->renderResultsSection($structuredBody);
        $this->renderAdvanceDirectivesSection($structuredBody);
        $this->renderFunctionalStatusSection($structuredBody);
        $this->renderClinicalNoteSections($structuredBody);
        $this->renderEncountersSection($structuredBody);
        $this->renderImmunizationsSection($structuredBody);
        $this->renderPayersSection($structuredBody);
        $this->renderAssessmentSection($structuredBody);
        $this->renderPlanOfCareSection($structuredBody);
        $this->renderGoalsSection($structuredBody);
        $this->renderHealthConcernsSection($structuredBody);
        $this->renderReasonForReferralSection($structuredBody);
        $this->renderMentalStatusSection($structuredBody);
        $this->renderSocialHistorySection($structuredBody);
        $this->renderVitalSignsSection($structuredBody);
        $this->renderMedicalEquipmentSection($structuredBody);

        $component->appendChild($structuredBody);
        $root->appendChild($component);
    }

    private function renderCareTeamSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $providers = $this->xpath('/CCDA/care_team/provider');
        $isActive = $this->xpathValue('/CCDA/care_team/is_active');
        $hasActiveTeam = $isActive === 'active' && $providers->length > 0;

        if (!$hasActiveTeam) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.500', '2019-07-01');

        $section->appendChild($this->createLoincCode('85847-2', 'Patient Care Teams'));
        $section->appendChild($this->createElement('title', 'Patient Care Teams'));

        if (!$hasActiveTeam) {
            $section->appendChild($this->createElement('text', 'A Care Team is not assigned.'));
        } else {
            $this->appendCareTeamNarrative($section, $providers);
            $this->appendCareTeamEntry($section, $providers);
        }

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $providers
     */
    private function appendCareTeamNarrative(DOMElement $section, \DOMNodeList $providers): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Name', 'Role', 'Phone']);

        $index = 1;
        foreach ($providers as $provider) {
            $fname = $this->xpathValue('fname', $provider);
            $lname = $this->xpathValue('lname', $provider);
            $name = trim($fname . ' ' . $lname);
            $role = $this->xpathValue('role_display', $provider);
            $phone = $this->xpathValue('telecom', $provider);

            $this->appendTableRow($table, [$name, $role, $phone], 'teamMember' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $providers
     */
    private function appendCareTeamEntry(DOMElement $section, \DOMNodeList $providers): void
    {
        $entry = $this->createElement('entry');

        $organizer = $this->createElement('organizer');
        $organizer->setAttribute('classCode', 'CLUSTER');
        $organizer->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($organizer, '2.16.840.1.113883.10.20.22.4.500', '2019-07-01');

        // uniqueId — Care Team Organizer SHALL contain at least one id
        // (CONF:4435-126); use the facility OID when present, otherwise a
        // generated UUID, so the required id is always emitted.
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid !== '' ? $facilityOid : $this->generateUuid());
        $organizer->appendChild($id);

        $organizer->appendChild($this->createLoincCode('86744-0', 'Care Team Information'));

        $this->appendStatusCode($organizer, ActStatus::Active);

        // effectiveTime from first provider's since date
        $providerSince = '';
        foreach ($providers as $provider) {
            $since = $this->xpathValue('provider_since', $provider);
            if ($since !== '') {
                $providerSince = $since;
                break;
            }
        }
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        if ($providerSince !== '') {
            $low->setAttribute('value', $this->formatDateTime($providerSince));
        } else {
            $low->setAttribute('nullFlavor', 'UNK');
        }
        $effectiveTime->appendChild($low);
        $organizer->appendChild($effectiveTime);

        // Author
        $authorEl = $this->xpath('/CCDA/care_team/author')->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($organizer, $authorEl);
        }

        // Provider components
        $index = 1;
        foreach ($providers as $provider) {
            $this->appendCareTeamProviderComponent($organizer, $provider, $index);
            $index++;
        }

        $entry->appendChild($organizer);
        $section->appendChild($entry);
    }

    private function appendCareTeamProviderComponent(DOMElement $organizer, DOMElement $provider, int $index): void
    {
        $component = $this->createElement('component');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'PCPR');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.500.1', '2019-07-01');

        // uniqueId — Care Team Member Act SHALL contain at least one id
        // (CONF:4435-162); generate a UUID root when no facility OID is present.
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        $id = $this->createElement('id');
        $id->setAttribute('root', $facilityOid !== '' ? $facilityOid : $this->generateUuid());
        $act->appendChild($id);

        $act->appendChild($this->createLoincCode('85847-2', 'Patient Care team information'));

        $status = $this->xpathValue('status', $provider);
        $this->appendStatusCode($act, ActStatus::tryFrom($status) ?? ActStatus::Active);

        $since = $this->xpathValue('provider_since', $provider);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        if ($since !== '') {
            $low->setAttribute('value', $this->formatDateTime($since));
        } else {
            $low->setAttribute('nullFlavor', 'UNK');
        }
        $effectiveTime->appendChild($low);
        $act->appendChild($effectiveTime);

        // Performer
        $performer = $this->createElement('performer');
        $performer->setAttribute('typeCode', 'PRF');

        // Function code
        $roleCode = $this->xpathValue('role_code', $provider);
        $roleDisplay = $this->xpathValue('role_display', $provider);
        if ($roleCode !== '' || $roleDisplay !== '') {
            $functionCode = $this->output->createElement('functionCode');
            $functionCode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns', 'urn:hl7-org:sdtc');
            if ($roleCode !== '') {
                $functionCode->setAttribute('code', $this->cleanCode($roleCode));
            }
            if ($roleDisplay !== '') {
                $functionCode->setAttribute('displayName', $roleDisplay);
            }
            $functionCode->setAttribute('codeSystem', '2.16.840.1.113883.6.101');
            $functionCode->setAttribute('codeSystemName', 'NUCC Health Care Provider Taxonomy');

            $origText = $this->createElement('originalText');
            // Explicit namespace required: functionCode is in sdtc namespace, but
            // originalText must be in hl7 namespace per C-CDA schema.
            $origText->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns', 'urn:hl7-org:v3');
            $ref = $this->createElement('reference');
            $ref->setAttribute('value', '#teamMember' . $index);
            $origText->appendChild($ref);
            $functionCode->appendChild($origText);

            $performer->appendChild($functionCode);
        }

        // Assigned entity
        $assignedEntity = $this->createElement('assignedEntity');

        $npi = $this->xpathValue('npi', $provider);
        $tableId = $this->xpathValue('table_id', $provider);
        $idEl = $this->createElement('id');
        $idEl->setAttribute('root', $npi !== '' ? '2.16.840.1.113883.4.6' : ($facilityOid !== '' ? $facilityOid : 'NI'));
        $idEl->setAttribute('extension', $npi !== '' ? $npi : $tableId);
        $assignedEntity->appendChild($idEl);

        // Address
        $addr = $this->createElement('addr');
        $street = $this->xpathValue('street', $provider);
        $city = $this->xpathValue('city', $provider);
        $state = $this->xpathValue('state', $provider);
        $zip = $this->xpathValue('zip', $provider);
        $addr->appendChild($this->createElement('streetAddressLine', $street !== '' ? $street : null));
        $addr->appendChild($this->createElement('city', $city !== '' ? $city : null));
        $addr->appendChild($this->createElement('state', $state !== '' ? $state : null));
        $addr->appendChild($this->createElement('postalCode', $zip !== '' ? $zip : null));
        $addr->appendChild($this->createElement('country', 'US'));
        $assignedEntity->appendChild($addr);

        // Telecom
        $phone = $this->xpathValue('telecom', $provider);
        $telecom = $this->createElement('telecom');
        if ($phone !== '') {
            $telecom->setAttribute('use', 'WP');
            $telecom->setAttribute('value', 'tel:' . $phone);
        } else {
            $telecom->setAttribute('nullFlavor', 'UNK');
        }
        $assignedEntity->appendChild($telecom);

        // Assigned person
        $assignedPerson = $this->createElement('assignedPerson');
        $name = $this->createElement('name');
        $fname = $this->xpathValue('fname', $provider);
        $lname = $this->xpathValue('lname', $provider);
        $name->appendChild($this->createElement('given', $fname !== '' ? $fname : null));
        $name->appendChild($this->createElement('family', $lname !== '' ? $lname : null));
        $assignedPerson->appendChild($name);
        $assignedEntity->appendChild($assignedPerson);

        $performer->appendChild($assignedEntity);
        $act->appendChild($performer);

        $component->appendChild($act);
        $organizer->appendChild($component);
    }

    private function formatDateTime(string $input): string
    {
        $input = trim($input);
        if ($input === '' || $input === '0000-00-00') {
            return '';
        }
        return str_replace(['-', ' ', ':'], '', $input);
    }

    private function renderAllergiesSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.6.1', '2015-08-01');

        $section->appendChild($this->createLoincCode('48765-2', 'Allergies, adverse reactions, alerts'));
        $section->appendChild($this->createElement('title', 'Allergies, adverse reactions, alerts'));

        $allergies = $this->xpath('/CCDA/allergies/allergy');
        if ($allergies->length === 0) {
            // The no-known-allergies entry references this content, so it needs an ID.
            $text = $this->createElement('text');
            $content = $this->createElement('content', 'No known Allergies and Intolerances');
            $content->setAttribute('ID', 'noallergies');
            $text->appendChild($content);
            $section->appendChild($text);
            $this->appendNoKnownAllergiesEntry($section);
        } else {
            $this->appendAllergiesNarrative($section, $allergies);
            $index = 1;
            foreach ($allergies as $allergy) {
                $this->appendAllergyEntry($section, $allergy, $index);
                $index++;
            }
        }

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $allergies
     */
    private function appendAllergiesNarrative(DOMElement $section, \DOMNodeList $allergies): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Substance', 'Overall Severity', 'Reaction', 'Reaction Severity', 'Status']);

        $index = 1;
        foreach ($allergies as $allergy) {
            $title = $this->xpathValue('title', $allergy);
            $reaction = $this->xpathValue('reaction_text', $allergy);
            $outcome = $this->xpathValue('outcome', $allergy);
            $status = $this->xpathValue('status_table', $allergy);

            $tbody = $this->createElement('tbody');
            $row = $this->createElement('tr');

            $row->appendChild($this->createElement('td', $title));

            $severityIdx = ($index * 2) - 1;
            $overallSeverity = $this->createElement('td', 'No Data Available');
            $overallSeverity->setAttribute('ID', 'severity' . $severityIdx);
            $row->appendChild($overallSeverity);

            $reactionCell = $this->createElement('td', $reaction !== '' ? $reaction : 'No Data Available');
            $reactionCell->setAttribute('ID', 'reaction' . $index);
            $row->appendChild($reactionCell);

            $reactionSeverity = $this->createElement('td', $outcome !== '' ? $outcome : 'No Data Available');
            $reactionSeverity->setAttribute('ID', 'severity' . ($severityIdx + 1));
            $row->appendChild($reactionSeverity);

            $row->appendChild($this->createElement('td', $status !== '' ? $status : 'No Data Available'));

            $tbody->appendChild($row);
            $table->appendChild($tbody);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendAllergyEntry(DOMElement $section, DOMElement $allergy, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($act, '2.16.840.1.113883.10.20.22.4.30', '2015-08-01');

        $shaId = $this->xpathValue('sha_id', $allergy);
        $id = $this->xpathValue('id', $allergy);
        $idEl = $this->createElement('id');
        $idEl->setAttribute('root', $shaId !== '' ? $shaId : 'NI');
        $idEl->setAttribute('extension', $id);
        $act->appendChild($idEl);

        // Allergy Concern Act: the act code is the fixed concern code (CONF:1198-19158), not the section code.
        $concernCode = $this->createElement('code');
        $concernCode->setAttribute('code', 'CONC');
        $concernCode->setAttribute('displayName', 'Concern');
        $concernCode->setAttribute('codeSystem', '2.16.840.1.113883.5.6');
        $concernCode->setAttribute('codeSystemName', 'HL7ActClass');
        $act->appendChild($concernCode);

        $this->appendStatusCode($act, ActStatus::Active);

        $startDate = $this->xpathValue('startdate', $allergy);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $act->appendChild($effectiveTime);

        $authorEl = $this->xpath('author', $allergy)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($act, $authorEl);
        }

        $this->appendAllergyObservation($act, $allergy, $index);

        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function appendAllergyObservation(DOMElement $act, DOMElement $allergy, int $index): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $negationIndicator = $this->xpathValue('negation_indicator', $allergy);
        if ($negationIndicator === 'true' || $negationIndicator === '1') {
            $obs->setAttribute('negationInd', 'true');
        }

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.7', '2014-06-09');

        $shaExt = $this->xpathValue('sha_extension', $allergy);
        $id = $this->xpathValue('id', $allergy);
        $obsId = $this->createElement('id');
        $obsId->setAttribute('root', $shaExt !== '' ? $shaExt : $this->generateUuid());
        $obsId->setAttribute('extension', $id !== '' ? $id . '1' : '');
        $obs->appendChild($obsId);

        $obsCode = $this->createElement('code');
        $obsCode->setAttribute('code', 'ASSERTION');
        $obsCode->setAttribute('displayName', 'Assertion');
        $obsCode->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $obsCode->setAttribute('codeSystemName', 'ActCode');
        $obs->appendChild($obsCode);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $startDate = $this->xpathValue('startdate', $allergy);
        $obsEffTime = $this->createElement('effectiveTime');
        $obsLow = $this->createElement('low');
        $this->setDateAttribute($obsLow, $startDate);
        $obsEffTime->appendChild($obsLow);
        $obs->appendChild($obsEffTime);

        // Intolerance value
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', '420134006');
        $value->setAttribute('displayName', 'Propensity to adverse reactions to drug');
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED CT');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#reaction' . $index);
        $origText->appendChild($ref);
        $value->appendChild($origText);
        $obs->appendChild($value);

        $authorEl = $this->xpath('author', $allergy)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        // Allergen participant
        $this->appendAllergenParticipant($obs, $allergy, $index);

        // Status observation
        $this->appendAllergyStatusObservation($obs, $allergy);

        // Reaction observation with nested severity
        $this->appendAllergyReactionObservation($obs, $allergy, $index);

        // Overall severity observation
        $this->appendAllergySeverityObservation($obs, $allergy, $index);

        $entryRel->appendChild($obs);
        $act->appendChild($entryRel);
    }

    private function appendAllergenParticipant(DOMElement $obs, DOMElement $allergy, int $index): void
    {
        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'CSM');

        $partRole = $this->createElement('participantRole');
        $partRole->setAttribute('classCode', 'MANU');

        $playingEntity = $this->createElement('playingEntity');
        $playingEntity->setAttribute('classCode', 'MMAT');

        $title = $this->xpathValue('title', $allergy);
        $rxnormCode = $this->xpathValue('rxnorm_code', $allergy);
        $rxnormText = $this->xpathValue('rxnorm_code_text', $allergy);
        $snomedCode = $this->xpathValue('snomed_code', $allergy);
        $snomedText = $this->xpathValue('snomed_code_text', $allergy);

        $code = $this->createElement('code');
        if ($rxnormText !== '') {
            $this->applyCodedOrNullFlavor($code, $this->cleanCode($rxnormCode), $title, '2.16.840.1.113883.6.88', 'RXNORM');
        } elseif ($snomedText !== '') {
            $this->applyCodedOrNullFlavor($code, $this->cleanCode($snomedCode), $title, '2.16.840.1.113883.6.96', 'SNOMED CT');
        } else {
            $code->setAttribute('nullFlavor', 'UNK');
        }

        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#reaction' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);

        $playingEntity->appendChild($code);
        $partRole->appendChild($playingEntity);
        $participant->appendChild($partRole);
        $obs->appendChild($participant);
    }

    private function appendAllergyStatusObservation(DOMElement $obs, DOMElement $allergy): void
    {
        $statusTable = $this->xpathValue('status_table', $allergy);
        $statusCode = $this->xpathValue('status_code', $allergy);
        if ($statusTable === '' && $statusCode === '') {
            return;
        }

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $statusObs = $this->createElement('observation');
        $statusObs->setAttribute('classCode', 'OBS');
        $statusObs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($statusObs, '2.16.840.1.113883.10.20.22.4.28');

        $statusObs->appendChild($this->createLoincCode('33999-4', 'Status'));
        $this->appendStatusCode($statusObs, ActStatus::Completed);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CE');
        $this->applyCodedOrNullFlavor($value, $this->cleanCode($statusCode), $statusTable, '2.16.840.1.113883.6.96', 'SNOMED CT');
        $statusObs->appendChild($value);

        $entryRel->appendChild($statusObs);
        $obs->appendChild($entryRel);
    }

    private function appendAllergyReactionObservation(DOMElement $obs, DOMElement $allergy, int $index): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'MFST');
        $entryRel->setAttribute('inversionInd', 'true');

        $reactionObs = $this->createElement('observation');
        $reactionObs->setAttribute('classCode', 'OBS');
        $reactionObs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($reactionObs, '2.16.840.1.113883.10.20.22.4.9', '2014-06-09');

        // The constant root is the assigning-authority namespace; it was emitted
        // with no extension, so every reaction observation in the document
        // carried the same id and a patient with two reactions had two
        // indistinguishable observations. The allergy's own extension plus the
        // reaction index is the local identifier - deterministic, so the same
        // input always produces the same document.
        $id = $this->createElement('id');
        $id->setAttribute('root', '4adc1020-7b14-11db-9fe1-0800200c9a64');
        $allergyExt = $this->xpathValue('extension', $allergy);
        $id->setAttribute(
            'extension',
            ($allergyExt !== '' ? $allergyExt : 'reaction') . '-' . $index
        );
        $reactionObs->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', 'ASSERTION');
        $code->setAttribute('displayName', 'Assertion');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $code->setAttribute('codeSystemName', 'ActCode');
        $reactionObs->appendChild($code);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#reaction' . $index);
        $text->appendChild($ref);
        $reactionObs->appendChild($text);

        $this->appendStatusCode($reactionObs, ActStatus::Completed);

        $startDate = $this->xpathValue('startdate', $allergy);
        $endDate = $this->xpathValue('enddate', $allergy);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $high = $this->createElement('high');
        $this->setDateAttribute($high, $endDate !== '' ? $endDate : $startDate);
        $effectiveTime->appendChild($high);
        $reactionObs->appendChild($effectiveTime);

        $reactionText = $this->xpathValue('reaction_text', $allergy);
        $reactionCode = $this->xpathValue('reaction_code', $allergy);
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        if ($reactionCode !== '' || $reactionText !== '') {
            $codeType = $this->xpathValue('reaction_code_type', $allergy);
            $this->applyCodedOrNullFlavor(
                $value,
                $this->cleanCode($reactionCode),
                $reactionText,
                '2.16.840.1.113883.6.96',
                $codeType !== '' ? $codeType : 'SNOMED CT',
            );
        } else {
            $value->setAttribute('nullFlavor', 'UNK');
        }
        $reactionObs->appendChild($value);

        $this->appendNestedSeverityObservation($reactionObs, $allergy, $index);

        $entryRel->appendChild($reactionObs);
        $obs->appendChild($entryRel);
    }

    private function appendNestedSeverityObservation(DOMElement $reactionObs, DOMElement $allergy, int $index): void
    {
        // Node.js only renders severity observation when outcome_code exists
        $outcomeCode = $this->xpathValue('outcome_code', $allergy);
        if ($outcomeCode === '') {
            return;
        }

        $severityIdx = ($index * 2) - 1;
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $sevObs = $this->createElement('observation');
        $sevObs->setAttribute('classCode', 'OBS');
        $sevObs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($sevObs, '2.16.840.1.113883.10.20.22.4.8', '2014-06-09');

        $code = $this->createElement('code');
        $code->setAttribute('code', 'SEV');
        $code->setAttribute('displayName', 'Severity Observation');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $code->setAttribute('codeSystemName', 'ActCode');
        $sevObs->appendChild($code);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#severity' . $severityIdx);
        $text->appendChild($ref);
        $sevObs->appendChild($text);

        $this->appendStatusCode($sevObs, ActStatus::Completed);

        $outcome = $this->xpathValue('outcome', $allergy);
        $value = $this->output->createElement('value');
        // value is SHALL 1..1 with xsi:type="CD" (CONF:1098-7356), and CDA's
        // ANY type is abstract, so a value without xsi:type fails the schema.
        // Node drops the xsi:type on the nullFlavor branch; it is kept on both.
        $this->setXsiType($value, 'CD');
        $cleanedOutcome = $this->cleanCode($outcomeCode);
        if ($outcomeCode === '0' || $cleanedOutcome === '') {
            // The "0" outcome sentinel means no real SNOMED severity is known.
            $value->setAttribute('nullFlavor', 'UNK');
        } else {
            $value->setAttribute('code', $cleanedOutcome);
            if ($outcome !== '') {
                $value->setAttribute('displayName', $outcome);
            }
            $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
            $value->setAttribute('codeSystemName', 'SNOMED CT');
        }
        $sevObs->appendChild($value);

        $entryRel->appendChild($sevObs);
        $reactionObs->appendChild($entryRel);
    }

    private function appendAllergySeverityObservation(DOMElement $obs, DOMElement $allergy, int $index): void
    {
        // Node.js only renders severity observation when outcome_code exists
        $outcomeCode = $this->xpathValue('outcome_code', $allergy);
        if ($outcomeCode === '') {
            return;
        }

        $outcome = $this->xpathValue('outcome', $allergy);
        $severityIdx = $index * 2;

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $sevObs = $this->createElement('observation');
        $sevObs->setAttribute('classCode', 'OBS');
        $sevObs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($sevObs, '2.16.840.1.113883.10.20.22.4.8', '2014-06-09');

        $code = $this->createElement('code');
        $code->setAttribute('code', 'SEV');
        $code->setAttribute('displayName', 'Severity Observation');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $code->setAttribute('codeSystemName', 'ActCode');
        $sevObs->appendChild($code);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#severity' . $severityIdx);
        $text->appendChild($ref);
        $sevObs->appendChild($text);

        $this->appendStatusCode($sevObs, ActStatus::Completed);

        $value = $this->output->createElement('value');
        // value is SHALL 1..1 with xsi:type="CD" (CONF:1098-7356), and CDA's
        // ANY type is abstract, so a value without xsi:type fails the schema.
        // Node drops the xsi:type on the nullFlavor branch; it is kept on both.
        $this->setXsiType($value, 'CD');
        $cleanedOutcome = $this->cleanCode($outcomeCode);
        if ($outcomeCode === '0' || $cleanedOutcome === '') {
            // The "0" outcome sentinel means no real SNOMED severity is known.
            $value->setAttribute('nullFlavor', 'UNK');
        } else {
            $value->setAttribute('code', $cleanedOutcome);
            if ($outcome !== '') {
                $value->setAttribute('displayName', $outcome);
            }
            $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
            $value->setAttribute('codeSystemName', 'SNOMED CT');
        }
        $sevObs->appendChild($value);

        $entryRel->appendChild($sevObs);
        $obs->appendChild($entryRel);
    }

    private function appendNoKnownAllergiesEntry(DOMElement $section): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($act, '2.16.840.1.113883.10.20.22.4.30', '2015-08-01');

        $id = $this->createElement('id');
        $id->setAttribute('nullFlavor', 'UNK');
        $act->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', 'CONC');
        $code->setAttribute('displayName', 'Concerns');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.6');
        $act->appendChild($code);

        $this->appendStatusCode($act, ActStatus::Active);

        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $low->setAttribute('nullFlavor', 'UNK');
        $effectiveTime->appendChild($low);
        $act->appendChild($effectiveTime);

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');
        $obs->setAttribute('negationInd', 'true');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.7', '2014-06-09');

        $obsId = $this->createElement('id');
        $obsId->setAttribute('nullFlavor', 'UNK');
        $obs->appendChild($obsId);

        $obsCode = $this->createElement('code');
        $obsCode->setAttribute('code', 'ASSERTION');
        $obsCode->setAttribute('displayName', 'Assertion');
        $obsCode->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $obsCode->setAttribute('codeSystemName', 'ActCode');
        $obs->appendChild($obsCode);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $obsEffTime = $this->createElement('effectiveTime');
        $obsLow = $this->createElement('low');
        $obsLow->setAttribute('nullFlavor', 'UNK');
        $obsEffTime->appendChild($obsLow);
        $obs->appendChild($obsEffTime);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', '419199007');
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED-CT');
        $value->setAttribute('displayName', 'Allergy to substance (disorder)');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#noallergies');
        $origText->appendChild($ref);
        $value->appendChild($origText);
        $obs->appendChild($value);

        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'CSM');
        $partRole = $this->createElement('participantRole');
        $partRole->setAttribute('classCode', 'MANU');
        $playingEntity = $this->createElement('playingEntity');
        $playingEntity->setAttribute('classCode', 'MMAT');
        $peCode = $this->createElement('code');
        $peCode->setAttribute('nullFlavor', 'NA');
        $playingEntity->appendChild($peCode);
        $partRole->appendChild($playingEntity);
        $participant->appendChild($partRole);
        $obs->appendChild($participant);

        $entryRel->appendChild($obs);
        $act->appendChild($entryRel);
        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function renderMedicationsSection(DOMElement $structuredBody): void
    {
        [$component, $section] = $this->createSection(
            '2.16.840.1.113883.10.20.22.2.1.1',
            '2014-06-09',
            '10160-0',
            'History of medication use',
        );

        $medications = $this->xpath('/CCDA/medications/medication');
        if ($medications->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendMedicationsNarrative($section, $medications);
            $index = 1;
            foreach ($medications as $med) {
                $this->appendMedicationEntry($section, $med, $index);
                $index++;
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $medications
     */
    private function appendMedicationsNarrative(DOMElement $section, \DOMNodeList $medications): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Medication Class', '# fills', 'Last fill date']);

        $index = 1;
        foreach ($medications as $med) {
            $startDate = $this->xpathValue('start_date_formatted', $med);
            // Node renders an absent narrative date as the literal moment.js
            // "Invalid date" string rather than a nullFlavor or blank. We mirror
            // that certified behavior verbatim; it is a spec variation worth a
            // follow-up issue rather than a fabricated fallback date.
            $this->appendTableRow(
                $table,
                [$this->xpathValue('drug', $med), '0', $startDate !== '' ? $startDate : 'Invalid date'],
                'medinfo' . $index,
            );
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    /**
     * Append how often the patient takes the medication.
     *
     * Appends nothing when the interval has no fixed schedule. The entry's text
     * still carries the direction as the prescriber entered it.
     */
    private function appendDosingPeriod(DOMElement $subAdmin, DOMElement $med): void
    {
        $code = $this->xpathValue('interval_code', $med);
        // The interval element holds the title in the export language, so match the
        // untranslated title when the document carries one.
        $title = $this->xpathValue('interval_title', $med);
        $title = $title !== '' ? $title : $this->xpathValue('interval', $med);

        if (strtoupper($code) === 'Q1H' || ($code === '' && $title === 'h')) {
            // The list has no "every N hours" entry for most N, so users enter N as
            // the dosage: 24 with "h" means every 24 hours. A dosage that is not one
            // number, such as "2-4" or "1/2", gives no N.
            $dosage = $this->xpathValue('dosage', $med);
            $value = is_numeric($dosage) && is_finite((float) $dosage) ? (float) $dosage : 0;
            $unit = 'h';
            $institutionSpecified = false;
        } else {
            $interval = DosingInterval::fromListOption($code, $title);
            $value = $interval?->periodValue() ?? 0;
            $unit = $interval?->periodUnit() ?? '';
            $institutionSpecified = $interval?->isInstitutionSpecified() ?? false;
        }
        if ($value <= 0) {
            return;
        }

        $effectiveTime = $this->output->createElement('effectiveTime');
        $this->setXsiType($effectiveTime, 'PIVL_TS');
        $effectiveTime->setAttribute('institutionSpecified', $institutionSpecified ? 'true' : 'false');
        $effectiveTime->setAttribute('operator', 'A');
        $period = $this->createElement('period');
        $period->setAttribute('value', (string) $value);
        $period->setAttribute('unit', $unit);
        $effectiveTime->appendChild($period);
        $subAdmin->appendChild($effectiveTime);
    }

    private function appendMedicationEntry(DOMElement $section, DOMElement $med, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $subAdmin = $this->createElement('substanceAdministration');
        $subAdmin->setAttribute('classCode', 'SBADM');
        // moodCode should probably be INT for active/prescribed, EVN for completed,
        // but Node.js hardcodes status to 'Completed' (serveccda.js:287) so we match that.
        $subAdmin->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($subAdmin, '2.16.840.1.113883.10.20.22.4.16', '2014-06-09');

        $shaExt = $this->xpathValue('sha_extension', $med);
        $ext = $this->xpathValue('extension', $med);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $subAdmin->appendChild($id);

        $direction = $this->xpathValue('direction', $med);
        $subAdmin->appendChild($this->createElement('text', $direction));

        $this->appendStatusCode($subAdmin, ActStatus::Completed);

        $startDate = $this->xpathValue('start_date', $med);
        $endDate = $this->xpathValue('end_date', $med);
        $effTime1 = $this->output->createElement('effectiveTime');
        $this->setXsiType($effTime1, 'IVL_TS');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effTime1->appendChild($low);
        $high = $this->createElement('high');
        $this->setDateAttribute($high, $endDate);
        $effTime1->appendChild($high);
        $subAdmin->appendChild($effTime1);

        $this->appendDosingPeriod($subAdmin, $med);

        $routeCode = $this->createElement('routeCode');
        $route = $this->mapRouteCode($this->xpathValue('route_code', $med));
        if ($route !== '') {
            $routeCode->setAttribute('code', $route);
            $routeCode->setAttribute('codeSystem', '2.16.840.1.113883.3.26.1.1');
            $routeCode->setAttribute('codeSystemName', 'Medication Route FDA');
            $routeCode->setAttribute('displayName', $this->getRouteDisplayName($route));
        } else {
            $routeCode->setAttribute('nullFlavor', 'UNK');
        }
        $subAdmin->appendChild($routeCode);

        $size = $this->xpathValue('size', $med);
        $unit = $this->xpathValue('unit', $med);
        $sizeFloat = floatval($size);
        $doseQuantity = $this->createElement('doseQuantity');
        if ($sizeFloat > 0) {
            $doseQuantity->setAttribute('value', (string) $sizeFloat);
        }
        if ($unit !== '') {
            $doseQuantity->setAttribute('unit', $unit);
        }
        $subAdmin->appendChild($doseQuantity);

        $this->appendMedicationConsumable($subAdmin, $med, $index);
        $this->appendMedicationAuthor($subAdmin, $med);

        $entry->appendChild($subAdmin);
        $section->appendChild($entry);
    }

    private function appendMedicationConsumable(DOMElement $subAdmin, DOMElement $med, int $index): void
    {
        $consumable = $this->createElement('consumable');
        $mfgProduct = $this->createElement('manufacturedProduct');
        $mfgProduct->setAttribute('classCode', 'MANU');

        $this->appendVersionedTemplateId($mfgProduct, '2.16.840.1.113883.10.20.22.4.23', '2014-06-09');

        $shaExt = $this->xpathValue('sha_extension', $med);
        $ext = $this->xpathValue('extension', $med);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext . '1');
        $mfgProduct->appendChild($id);

        $mfgMaterial = $this->createElement('manufacturedMaterial');
        $drug = $this->xpathValue('drug', $med);
        $rxnorm = $this->xpathValue('rxnorm', $med);
        $code = $this->createElement('code');
        $this->applyCodedOrNullFlavor($code, $this->cleanCode($rxnorm), $drug, '2.16.840.1.113883.6.88', 'RXNORM');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#medinfo' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);
        $mfgMaterial->appendChild($code);

        $mfgProduct->appendChild($mfgMaterial);

        $manufacturer = $this->xpathValue('manufacturer', $med);
        if ($manufacturer !== '') {
            $mfgOrg = $this->createElement('manufacturerOrganization');
            $mfgOrg->appendChild($this->createElement('name', $manufacturer));
            $mfgProduct->appendChild($mfgOrg);
        }

        $consumable->appendChild($mfgProduct);
        $subAdmin->appendChild($consumable);
    }

    private function appendMedicationAuthor(DOMElement $subAdmin, DOMElement $med): void
    {
        $authorEl = $this->xpath('author', $med)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($subAdmin, $authorEl);
        }
    }

    /**
     * Whether a source date/timestamp carries no usable value. The node service
     * treats each of these as unknown and renders @nullFlavor rather than
     * fabricating a value.
     */
    private function isBlankDate(string $date): bool
    {
        $trimmed = trim($date);
        return in_array($trimmed, ['', '0000-00-00', '0000-00-00 00:00:00'], true)
            || (int) $trimmed === 0;
    }

    /**
     * Set a date-bearing element to either @value (formatted YYYYMMDD) or, when
     * the source date is absent, @nullFlavor="UNK" — matching the node service,
     * which never fabricates a date for unknown values.
     */
    private function setDateAttribute(DOMElement $element, string $date): void
    {
        if ($this->isBlankDate($date)) {
            $element->setAttribute('nullFlavor', 'UNK');
            return;
        }
        $element->setAttribute('value', $this->formatDateOnly($date));
    }

    /**
     * Timestamp counterpart to setDateAttribute for elements carrying a full
     * HL7 datetime (e.g. author/@time).
     */
    private function setTimestampAttribute(DOMElement $element, string $timestamp): void
    {
        if ($this->isBlankDate($timestamp)) {
            $element->setAttribute('nullFlavor', 'UNK');
            return;
        }
        $element->setAttribute('value', $this->formatTimestamp($timestamp));
    }

    private function formatDateOnly(string $input): string
    {
        $input = trim($input);
        if ($input === '' || $input === '0000-00-00' || (int) $input === 0) {
            return date('Ymd');
        }
        // Bare HL7 date/datetime already leads with YYYYMMDD.
        if (preg_match('/^\\d{8}/', $input) === 1) {
            return substr($input, 0, 8);
        }
        // Parse recognizable separated formats (e.g. MM/DD/YYYY, YYYY-MM-DD)
        // and normalize to the HL7 TS date form YYYYMMDD.
        $timestamp = strtotime($input);
        if ($timestamp !== false) {
            return date('Ymd', $timestamp);
        }
        // Last resort: keep digits; if we have a full date assume YYYYMMDD.
        $digits = preg_replace('/\\D+/', '', $input) ?? '';
        if (strlen($digits) >= 8) {
            return substr($digits, 0, 8);
        }
        return date('Ymd');
    }

    private function renderProblemsSection(DOMElement $structuredBody): void
    {
        [$component, $section] = $this->createSection(
            '2.16.840.1.113883.10.20.22.2.5.1',
            '2015-08-01',
            '11450-4',
            'Problem List',
        );

        $problems = $this->xpath('/CCDA/problem_lists/problem');
        // A section with no entries and no nullFlavor fails the entries-required
        // conformance, and its narrative table would carry a thead with no tbody
        // (cvc-complex-type.2.4.b).
        if ($problems->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
            $section->appendChild($this->createElement('text', 'Not Available'));
            $this->appendSection($structuredBody, $component, $section);
            return;
        }

        $this->appendProblemsNarrative($section, $problems);

        $index = 1;
        foreach ($problems as $problem) {
            $this->appendProblemEntry($section, $problem, $index);
            $index++;
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $problems
     */
    private function appendProblemsNarrative(DOMElement $section, \DOMNodeList $problems): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Concern', 'Last Observation', 'Reported']);

        $index = 1;
        foreach ($problems as $problem) {
            $title = $this->xpathValue('title', $problem);
            $observation = $this->xpathValue('observation', $problem);
            $startDate = $this->xpathValue('start_date_table', $problem);
            $dateOnly = $startDate !== '' ? substr(str_replace(['-', ' ', ':'], '', $startDate), 0, 10) : '';
            $formattedDate = $dateOnly !== '' ? substr($dateOnly, 0, 4) . '-' . substr($dateOnly, 4, 2) . '-' . substr($dateOnly, 6, 2) : '';
            if ($formattedDate === '') {
                // Match node's moment.js "Invalid date" narrative for unknown dates.
                $formattedDate = 'Invalid date';
            }

            $tbody = $this->createElement('tbody');
            $row = $this->createElement('tr');

            $cell1 = $this->createElement('td', $title);
            $cell1->setAttribute('ID', 'problem' . $index);
            $row->appendChild($cell1);

            $cell2 = $this->createElement('td', $observation !== '' ? $observation : 'No Data Available');
            $cell2->setAttribute('ID', 'healthStatus' . $index);
            $row->appendChild($cell2);

            $row->appendChild($this->createElement('td', $formattedDate));

            $tbody->appendChild($row);
            $table->appendChild($tbody);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendProblemEntry(DOMElement $section, DOMElement $problem, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($act, '2.16.840.1.113883.10.20.22.4.3', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $problem);
        $ext = $this->xpathValue('extension', $problem);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $act->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', 'CONC');
        $code->setAttribute('displayName', 'Concern');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.6');
        $code->setAttribute('codeSystemName', 'HL7ActClass');
        $act->appendChild($code);

        $this->appendStatusCode($act, ActStatus::Completed);

        $startDate = $this->xpathValue('start_date', $problem);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $act->appendChild($effectiveTime);

        $authorEl = $this->xpath('author', $problem)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($act, $authorEl);
        }

        $this->appendProblemObservation($act, $problem, $index);

        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function appendProblemObservation(DOMElement $act, DOMElement $problem, int $index): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $negationIndicator = $this->xpathValue('negation_indicator', $problem);
        if ($negationIndicator === 'true' || $negationIndicator === '1') {
            $obs->setAttribute('negationInd', 'true');
        }

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.4', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $problem);
        $ext = $this->xpathValue('extension', $problem);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $obs->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', '64572001');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('displayName', 'Condition');
        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '75323-6');
        $translation->setAttribute('displayName', 'Condition');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $code->appendChild($translation);
        $obs->appendChild($code);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#problem' . $index);
        $text->appendChild($ref);
        $obs->appendChild($text);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $startDate = $this->xpathValue('start_date', $problem);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $obs->appendChild($effectiveTime);

        $title = $this->xpathValue('title', $problem);
        $problemCode = $this->xpathValue('code', $problem);
        $codeType = $this->xpathValue('code_type', $problem);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        if ($problemCode !== '') {
            $codeSystemInfo = $this->mapCodeTypeToSystem($codeType);
            $normalizedCode = $this->normalizeCodeForSystem($problemCode, $codeType);
            $this->applyCodedOrNullFlavor($value, $normalizedCode, $title, $codeSystemInfo['oid'], $codeSystemInfo['name']);
        } else {
            $value->setAttribute('nullFlavor', 'UNK');
        }
        $obs->appendChild($value);

        $authorEl = $this->xpath('author', $problem)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $this->appendProblemStatus($obs, $problem);
        $this->appendAgeAtOnset($obs, $problem);
        $this->appendHealthStatus($obs, $index, $problem);

        $entryRel->appendChild($obs);
        $act->appendChild($entryRel);
    }

    private function appendProblemStatus(DOMElement $obs, DOMElement $problem): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'REFR');

        $statusObs = $this->createElement('observation');
        $statusObs->setAttribute('classCode', 'OBS');
        $statusObs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($statusObs, '2.16.840.1.113883.10.20.22.4.6');

        $shaExt = $this->xpathValue('sha_extension', $problem);
        $ext = $this->xpathValue('extension', $problem);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $statusObs->appendChild($id);

        $statusObs->appendChild($this->createLoincCode('33999-4', 'Status'));
        $this->appendStatusCode($statusObs, ActStatus::Completed);

        $startDate = $this->xpathValue('start_date', $problem);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $statusObs->appendChild($effectiveTime);

        $statusTable = $this->xpathValue('status_table', $problem);
        $statusCode = $this->xpathValue('status_code', $problem);
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        if ($statusTable === 'Resolved') {
            $value->setAttribute('code', '413322009');
            $value->setAttribute('displayName', 'Resolved');
        } elseif ($statusTable === 'Inactive') {
            $value->setAttribute('code', '73425007');
            $value->setAttribute('displayName', 'Inactive');
        } else {
            $value->setAttribute('code', $statusCode !== '' ? $statusCode : '55561003');
            $value->setAttribute('displayName', $statusTable !== '' ? $statusTable : 'Active');
        }
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED CT');
        $statusObs->appendChild($value);

        $entryRel->appendChild($statusObs);
        $obs->appendChild($entryRel);
    }

    private function appendHealthStatus(DOMElement $obs, int $index, DOMElement $problem): void
    {
        $observation = $this->xpathValue('observation', $problem);
        // Node omits the Health Status observation entirely when no status is
        // recorded rather than emitting one with an empty displayName.
        if ($observation === '') {
            return;
        }

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'REFR');

        $healthObs = $this->createElement('observation');
        $healthObs->setAttribute('classCode', 'OBS');
        $healthObs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($healthObs, '2.16.840.1.113883.10.20.22.4.5');

        $healthObs->appendChild($this->createLoincCode('11323-3', 'Health status'));

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#healthStatus' . $index);
        $text->appendChild($ref);
        $healthObs->appendChild($text);

        $this->appendStatusCode($healthObs, ActStatus::Completed);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', '81323004');
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED CT');
        $value->setAttribute('displayName', $observation);
        $healthObs->appendChild($value);

        $entryRel->appendChild($healthObs);
        $obs->appendChild($entryRel);
    }

    private function appendAgeAtOnset(DOMElement $obs, DOMElement $problem): void
    {
        $age = $this->xpathValue('age', $problem);
        if ($age === '') {
            return;
        }

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SUBJ');
        $entryRel->setAttribute('inversionInd', 'true');

        $ageObs = $this->createElement('observation');
        $ageObs->setAttribute('classCode', 'OBS');
        $ageObs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($ageObs, '2.16.840.1.113883.10.20.22.4.31');

        $code = $this->createElement('code');
        $code->setAttribute('code', '445518008');
        $code->setAttribute('displayName', 'Age At Onset');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED-CT');
        $ageObs->appendChild($code);

        $this->appendStatusCode($ageObs, ActStatus::Completed);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'PQ');
        $value->setAttribute('value', $age);
        $value->setAttribute('unit', 'a');
        $ageObs->appendChild($value);

        $entryRel->appendChild($ageObs);
        $obs->appendChild($entryRel);
    }

    private function renderProceduresSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.7');
        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.7.1');

        $section->appendChild($this->createLoincCode('47519-4', 'History of Procedures'));
        $section->appendChild($this->createElement('title', 'History of Procedures'));

        $procedures = $this->xpath('/CCDA/procedures/procedure');
        if ($procedures->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendProceduresNarrative($section, $procedures);

            $index = 1;
            foreach ($procedures as $proc) {
                $this->appendProcedureEntry($section, $proc, $index);
                $index++;
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $procedures
     */
    private function appendProceduresNarrative(DOMElement $section, \DOMNodeList $procedures): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Service', 'Procedure code', 'Service date', 'Servicing provider', 'Phone#']);

        $index = 1;
        foreach ($procedures as $proc) {
            $description = $this->xpathValue('description', $proc);
            $code = $this->xpathValue('code', $proc);
            $codeType = $this->xpathValue('code_type', $proc);
            $date = $this->xpathValue('date', $proc);
            $facilityName = $this->xpathValue('facility_name', $proc);
            $facilityPhone = $this->xpathValue('facility_phone', $proc);

            // ICD9 codes have dots removed
            if ($codeType === 'ICD9') {
                $code = str_replace('.', '', $code);
            }

            $tbody = $this->createElement('tbody');
            $row = $this->createElement('tr');

            $cell1 = $this->createElement('td', $description !== '' ? $description : 'No Data Available');
            $cell1->setAttribute('ID', 'procedure' . $index);
            $row->appendChild($cell1);

            $row->appendChild($this->createElement('td', $code));
            $row->appendChild($this->createElement('td', $date));
            $row->appendChild($this->createElement('td', $facilityName !== '' ? $facilityName : 'No Data Available'));
            $row->appendChild($this->createElement('td', $facilityPhone !== '' ? $facilityPhone : 'No Data Available'));

            $tbody->appendChild($row);
            $table->appendChild($tbody);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendProcedureEntry(DOMElement $section, DOMElement $proc, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $procedure = $this->createElement('procedure');
        $procedure->setAttribute('classCode', 'PROC');
        $procedure->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($procedure, '2.16.840.1.113883.10.20.22.4.14');

        $shaExt = $this->xpathValue('sha_extension', $proc);
        $ext = $this->xpathValue('extension', $proc);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $procedure->appendChild($id);

        $codeVal = $this->xpathValue('code', $proc);
        $description = $this->xpathValue('description', $proc);
        $codeType = $this->xpathValue('code_type', $proc);
        $code = $this->createElement('code');
        // Normalize code and set attributes based on code type
        if ($codeType === 'CPT4') {
            $this->applyCodedOrNullFlavor($code, $codeVal, '', '2.16.840.1.113883.6.12', $codeType);
        } elseif ($codeType === 'ICD9') {
            // ICD9 codes have dots removed and no codeSystem attribute
            $this->applyCodedOrNullFlavor($code, str_replace('.', '', $codeVal), $description, '', $codeType);
        } else {
            // Node derives codeSystem from the code type name, so an empty type
            // omits both codeSystem and codeSystemName rather than defaulting.
            $codeSystem = $codeType !== '' ? '2.16.840.1.113883.6.96' : '';
            $this->applyCodedOrNullFlavor($code, $codeVal, $description, $codeSystem, $codeType);
        }
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#procedure' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);
        $procedure->appendChild($code);

        $this->appendStatusCode($procedure, ActStatus::Completed);

        $date = $this->xpathValue('date', $proc);
        $dateFormatted = str_replace('-', '', $date);
        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('value', $dateFormatted);
        $procedure->appendChild($effTime);

        $authorEl = $this->xpath('author', $proc)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($procedure, $authorEl);
        }

        $entry->appendChild($procedure);
        $section->appendChild($entry);
    }

    private function renderResultsSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $results = $this->xpath('/CCDA/results/result');
        if ($results->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.3.1', '2015-08-01');

        $section->appendChild($this->createLoincCode('30954-2', 'Relevant Dx tests/lab data'));
        $section->appendChild($this->createElement('title', 'Relevant Dx tests/lab data'));

        if ($results->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendResultsNarrative($section, $results);
            $this->appendResultsEntry($section, $results);
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $results
     */
    private function appendResultsNarrative(DOMElement $section, \DOMNodeList $results): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Test/Result', 'Value', 'Units', 'Reference Range', 'Interpretation', 'Date']);

        $tbody = $this->createElement('tbody');

        // Single header row using first result's test name (matches Node.js behavior)
        $firstResult = $results->item(0);
        if ($firstResult instanceof DOMElement) {
            $testName = $this->xpathValue('test_name', $firstResult);
            $headerRow = $this->createElement('tr');
            $headerCell = $this->createElement('td', $testName);
            $headerCell->setAttribute('colspan', '7');
            $headerRow->appendChild($headerCell);
            $tbody->appendChild($headerRow);
        }

        $index = 1;
        foreach ($results as $result) {
            $dateOrdered = $this->xpathValue('date_ordered_table', $result);
            $dateDisplay = substr($dateOrdered, 0, 10); // Format: 2018-06-16

            $subtests = $this->xpath('subtest', $result);
            foreach ($subtests as $subtest) {
                $desc = $this->xpathValue('result_desc', $subtest);
                $value = $this->xpathValue('result_value', $subtest);
                $unit = $this->xpathValue('unit', $subtest);

                $row = $this->createElement('tr');

                $row->appendChild($this->createElement('td', $desc));

                $valueCell = $this->createElement('td', $value);
                $valueCell->setAttribute('ID', 'result' . $index);
                $row->appendChild($valueCell);

                $row->appendChild($this->createElement('td', $unit));
                $row->appendChild($this->createElement('td', 'No Data Available'));
                $row->appendChild($this->createElement('td', 'No Data Available'));
                $row->appendChild($this->createElement('td', $dateDisplay));

                $tbody->appendChild($row);
                $index++;
            }
        }

        $table->appendChild($tbody);
        $text->appendChild($table);
        $section->appendChild($text);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $results
     */
    private function appendResultsEntry(DOMElement $section, \DOMNodeList $results): void
    {
        $firstResult = $results->item(0);
        if (!$firstResult instanceof DOMElement) {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $organizer = $this->createElement('organizer');
        $organizer->setAttribute('classCode', 'BATTERY');
        $organizer->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($organizer, '2.16.840.1.113883.10.20.22.4.1', '2015-08-01');

        // uniqueId element (comes before regular id per Node.js blue-button-generate)
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $organizer->appendChild($uniqueId);
        }

        $root = $this->xpathValue('root', $firstResult);
        $ext = $this->xpathValue('extension', $firstResult);
        $id = $this->createElement('id');
        $id->setAttribute('root', $root);
        $id->setAttribute('extension', $ext);
        $organizer->appendChild($id);

        $testCode = $this->xpathValue('test_code', $firstResult);
        $testName = $this->xpathValue('test_name', $firstResult);
        $code = $this->createElement('code');
        $this->applyCodedOrNullFlavor($code, $testCode, $testName, '2.16.840.1.113883.6.1', 'LOINC');
        $organizer->appendChild($code);

        $this->appendStatusCode($organizer, ActStatus::Completed);

        $authorEl = $this->xpath('author', $firstResult)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($organizer, $authorEl);
        }

        // Add all subtests from all results as components
        $index = 1;
        foreach ($results as $result) {
            $subtests = $this->xpath('subtest', $result);
            $dateOrdered = $this->xpathValue('date_ordered', $result);
            foreach ($subtests as $subtest) {
                $this->appendResultComponent($organizer, $subtest, $dateOrdered, $index);
                $index++;
            }
        }

        $entry->appendChild($organizer);
        $section->appendChild($entry);
    }

    private function appendResultComponent(DOMElement $organizer, DOMElement $subtest, string $dateOrdered, int $index): void
    {
        $component = $this->createElement('component');
        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.2', '2015-08-01');

        $root = $this->xpathValue('root', $subtest);
        $ext = $this->xpathValue('extension', $subtest);
        $id = $this->createElement('id');
        $id->setAttribute('root', $root);
        $id->setAttribute('extension', $ext);
        $obs->appendChild($id);

        $code = $this->xpathValue('result_code', $subtest);
        $desc = $this->xpathValue('result_desc', $subtest);
        $codeEl = $this->createElement('code');
        $this->applyCodedOrNullFlavor($codeEl, $code, $desc, '2.16.840.1.113883.6.1', 'LOINC');
        $obs->appendChild($codeEl);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#result' . $index);
        $text->appendChild($ref);
        $obs->appendChild($text);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('value', $dateOrdered);
        $obs->appendChild($effTime);

        $resultValue = $this->xpathValue('result_value', $subtest);
        $unit = $this->xpathValue('unit', $subtest);
        $range = $this->xpathValue('range', $subtest);

        // Determine value type: PQ for numeric with unit, ST for string, CO for "NEGATIVE"
        // Note: range_type is separate from value type - range="NEGATIVE" affects the
        // reference range display, not the value element
        $valueType = 'PQ';
        if (!is_numeric($resultValue) || $unit === '') {
            $valueType = 'ST';
        }
        if (strtoupper($resultValue) === 'NEGATIVE') {
            $valueType = 'CO';
        }
        $rangeType = strtoupper($range) === 'NEGATIVE' ? 'CO' : $valueType;

        $value = $this->output->createElement('value');
        $this->setXsiType($value, $valueType);
        if ($valueType === 'PQ') {
            $this->setQuantity($value, $resultValue, $unit);
        } elseif ($valueType === 'CO') {
            $value->setAttribute('code', '260385009');
            $value->setAttribute('codeSystemName', 'SNOMED-CT');
            $value->setAttribute('displayName', 'Negative');
            $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        } else {
            $value->nodeValue = $resultValue;
        }
        $obs->appendChild($value);

        // Interpretation code based on abnormal_flag
        $abnormalFlag = strtoupper($this->xpathValue('abnormal_flag', $subtest));
        if ($abnormalFlag !== '') {
            // OpenEMR's proc_res_abnormal list in HL7 ObservationInterpretation.
            // Node mapped only yes/no, so high, low, vhigh and vlow results got an
            // interpretationCode with neither a code nor a nullFlavor.
            [$interpCode, $interpName] = match ($abnormalFlag) {
                'NO' => ['N', 'Normal'],
                'YES', 'ABNORMAL' => ['A', 'Abnormal'],
                'HIGH' => ['H', 'High'],
                'LOW' => ['L', 'Low'],
                'VHIGH' => ['HH', 'Critical high'],
                'VLOW' => ['LL', 'Critical low'],
                'CRITICAL' => ['AA', 'Critical abnormal'],
                default => ['', ''],
            };
            $interp = $this->createElement('interpretationCode');
            if ($interpCode === '') {
                $interp->setAttribute('nullFlavor', 'UNK');
            } else {
                $interp->setAttribute('code', $interpCode);
                $interp->setAttribute('displayName', $interpName);
                $interp->setAttribute('codeSystem', '2.16.840.1.113883.5.83');
            }
            $obs->appendChild($interp);
        }

        // Reference range
        $low = $this->xpathValue('low', $subtest);
        $high = $this->xpathValue('high', $subtest);
        $refRange = $this->createElement('referenceRange');
        $obsRange = $this->createElement('observationRange');

        if ($rangeType === 'CO') {
            $rangeValue = $this->output->createElement('value');
            $this->setXsiType($rangeValue, 'CO');
            $rangeValue->setAttribute('code', '260385009');
            $rangeValue->setAttribute('codeSystemName', 'SNOMED-CT');
            $rangeValue->setAttribute('displayName', 'Negative');
            $rangeValue->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
            $obsRange->appendChild($rangeValue);
        } elseif (($low !== '' || $high !== '') && $unit !== '') {
            $rangeValue = $this->output->createElement('value');
            $this->setXsiType($rangeValue, 'IVL_PQ');
            if ($low !== '') {
                $lowEl = $this->createElement('low');
                $this->setQuantity($lowEl, $low, $unit);
                $rangeValue->appendChild($lowEl);
            }
            if ($high !== '') {
                $highEl = $this->createElement('high');
                $this->setQuantity($highEl, $high, $unit);
                $rangeValue->appendChild($highEl);
            }
            $obsRange->appendChild($rangeValue);
        } elseif ($low !== '' || $high !== '') {
            $rangeValue = $this->output->createElement('value');
            $this->setXsiType($rangeValue, 'IVL_PQ');
            if ($low !== '') {
                $lowEl = $this->createElement('low');
                $lowEl->setAttribute('value', $low);
                $rangeValue->appendChild($lowEl);
            }
            if ($high !== '') {
                $highEl = $this->createElement('high');
                $highEl->setAttribute('value', $high);
                $rangeValue->appendChild($highEl);
            }
            $obsRange->appendChild($rangeValue);
        } elseif ($range !== '') {
            $rangeText = $this->createElement('text', $range);
            $obsRange->appendChild($rangeText);
        } else {
            $rangeValue = $this->output->createElement('value');
            $this->setXsiType($rangeValue, 'IVL_PQ');
            $obsRange->appendChild($rangeValue);
        }
        $refRange->appendChild($obsRange);
        $obs->appendChild($refRange);

        $component->appendChild($obs);
        $organizer->appendChild($component);
    }

    private function renderEncountersSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.22.1', '2015-08-01');

        $section->appendChild($this->createLoincCode('46240-8', 'Encounters'));
        $section->appendChild($this->createElement('title', 'Encounters'));

        $encounters = $this->xpath('/CCDA/encounter_list/encounter');
        // A section with no entries and no nullFlavor fails the entries-required
        // conformance, and its narrative table would carry a thead with no tbody
        // (cvc-complex-type.2.4.b).
        if ($encounters->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
            $section->appendChild($this->createElement('text', 'Not Available'));
            $this->appendSection($structuredBody, $component, $section);
            return;
        }

        $this->appendEncountersNarrative($section, $encounters);

        $index = 1;
        foreach ($encounters as $encounter) {
            $this->appendEncounterEntry($section, $encounter, $index);
            $index++;
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $encounters
     */
    private function appendEncountersNarrative(DOMElement $section, \DOMNodeList $encounters): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Type', 'Facility', 'Date of Service', 'Diagnosis/Complaint']);

        $index = 1;
        foreach ($encounters as $enc) {
            $visitCategory = $this->xpathValue('visit_category', $enc);
            $reason = $this->xpathValue('encounter_reason', $enc);
            $displayText = "$visitCategory | $reason";
            $date = $this->xpathValue('date', $enc);
            // Format date as MM/DD/YYYY
            $dateFormatted = $this->formatEncounterDate($date);

            $tbody = $this->createElement('tbody');
            $row = $this->createElement('tr');

            $cell1 = $this->createElement('td', $displayText);
            $cell1->setAttribute('ID', 'Encounter' . $index);
            $row->appendChild($cell1);

            $facilityName = $this->xpathValue('/CCDA/encounter_provider/facility_name');
            $row->appendChild($this->createElement('td', $facilityName !== '' ? $facilityName : 'No Data Available'));
            $row->appendChild($this->createElement('td', $dateFormatted));
            $row->appendChild($this->createElement('td', 'No Data Available'));

            $tbody->appendChild($row);
            $table->appendChild($tbody);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function formatEncounterDate(string $date): string
    {
        // Input: "2001-06-06 21:30:39+0000"
        // Output: "06/06/2001"
        $parts = explode(' ', $date);
        $dateParts = explode('-', $parts[0]);
        if (count($dateParts) !== 3) {
            return '';
        }
        return sprintf('%s/%s/%s', $dateParts[1], $dateParts[2], $dateParts[0]);
    }

    private function appendEncounterEntry(DOMElement $section, DOMElement $enc, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $encounter = $this->createElement('encounter');
        $encounter->setAttribute('classCode', 'ENC');
        $encounter->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($encounter, '2.16.840.1.113883.10.20.22.4.49', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $enc);
        $ext = $this->xpathValue('extension', $enc);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $encounter->appendChild($id);

        $procedureCode = $this->xpathValue('encounter_procedures/procedures/code', $enc);
        $visitCategory = $this->xpathValue('visit_category', $enc);
        $reason = $this->xpathValue('encounter_reason', $enc);
        $codeType = $this->xpathValue('encounter_procedures/procedures/code_type', $enc);
        $displayText = "$visitCategory | $reason";

        $code = $this->createElement('code');
        // Node.js uses encounter_procedures.procedures.code with fallback to 185347001
        $code->setAttribute('code', $procedureCode !== '' ? $procedureCode : '185347001');
        $code->setAttribute('displayName', $displayText);
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', $codeType !== '' ? $codeType : 'SNOMED CT');

        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#Encounter' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);

        $translation = $this->createElement('translation');
        $translation->setAttribute('code', 'AMB');
        $translation->setAttribute('displayName', 'Ambulatory');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $translation->setAttribute('codeSystemName', 'ActCode');
        $code->appendChild($translation);

        $encounter->appendChild($code);

        $date = $this->xpathValue('date', $enc);
        $effTime = $this->createElement('effectiveTime');
        $this->setTimestampAttribute($effTime, $date);
        $encounter->appendChild($effTime);

        $this->appendEncounterPerformer($encounter, $enc);
        $this->appendEncounterLocation($encounter, $enc);
        $this->appendEncounterDiagnoses($encounter, $enc);

        $entry->appendChild($encounter);
        $section->appendChild($entry);
    }

    private function appendEncounterDiagnoses(DOMElement $encounter, DOMElement $enc): void
    {
        $problems = $this->xpath('encounter_problems/problem', $enc);
        foreach ($problems as $problem) {
            $code = $this->xpathValue('code', $problem);
            if ($code === '') {
                continue;
            }

            $entryRel = $this->createElement('entryRelationship');
            $entryRel->setAttribute('typeCode', 'SUBJ');

            $act = $this->createElement('act');
            $act->setAttribute('classCode', 'ACT');
            $act->setAttribute('moodCode', 'EVN');

            $this->appendVersionedTemplateId($act, '2.16.840.1.113883.10.20.22.4.80', '2015-08-01');
            $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.19');

            $shaExt = $this->xpathValue('sha_extension', $enc);
            $ext = $this->xpathValue('extension', $problem);
            $id = $this->createElement('id');
            $id->setAttribute('root', $shaExt);
            if ($ext !== '') {
                $id->setAttribute('extension', $ext);
            }
            $act->appendChild($id);

            $actCode = $this->createElement('code');
            $this->setXsiType($actCode, 'CE');
            $actCode->setAttribute('code', '29308-4');
            $actCode->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
            $actCode->setAttribute('codeSystemName', 'LOINC');
            $actCode->setAttribute('displayName', 'ENCOUNTER DIAGNOSIS');
            $act->appendChild($actCode);

            $date = $this->xpathValue('date', $enc);
            if ($date !== '') {
                $effTime = $this->createElement('effectiveTime');
                $low = $this->createElement('low');
                $this->setDateAttribute($low, $date);
                $effTime->appendChild($low);
                $act->appendChild($effTime);
            }

            $this->appendEncounterDiagnosisObservation($act, $enc, $problem);

            $entryRel->appendChild($act);
            $encounter->appendChild($entryRel);
        }
    }

    private function appendEncounterDiagnosisObservation(DOMElement $act, DOMElement $enc, DOMElement $problem): void
    {
        $innerEntryRel = $this->createElement('entryRelationship');
        $innerEntryRel->setAttribute('typeCode', 'SUBJ');
        $innerEntryRel->setAttribute('inversionInd', 'false');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');
        $obs->setAttribute('negationInd', 'false');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.4', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $enc);
        $ext = $this->xpathValue('extension', $problem);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        if ($ext !== '') {
            $id->setAttribute('extension', $ext);
        }
        $obs->appendChild($id);

        $obsCode = $this->createElement('code');
        $obsCode->setAttribute('code', '404684003');
        $obsCode->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $obsCode->setAttribute('codeSystemName', 'SNOMED CT');
        $obsCode->setAttribute('displayName', 'Finding');

        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '75321-0');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $translation->setAttribute('displayName', 'Clinical finding');
        $obsCode->appendChild($translation);
        $obs->appendChild($obsCode);

        $statusCode = $this->createElement('statusCode');
        $statusCode->setAttribute('code', 'completed');
        $obs->appendChild($statusCode);

        $date = $this->xpathValue('date', $enc);
        if ($date !== '') {
            $effTime = $this->createElement('effectiveTime');
            $low = $this->createElement('low');
            $this->setDateAttribute($low, $date);
            $effTime->appendChild($low);
            $obs->appendChild($effTime);
        }

        $code = $this->xpathValue('code', $problem);
        $text = $this->xpathValue('text', $problem);
        $codeType = $this->xpathValue('code_type', $problem);
        $codeSystemInfo = $this->mapCodeTypeToSystem($codeType);

        $value = $this->createElement('value');
        $this->setXsiType($value, 'CD');
        $this->applyCodedOrNullFlavor($value, $code, $text, $codeSystemInfo['oid'], $codeSystemInfo['name']);
        $obs->appendChild($value);

        $innerEntryRel->appendChild($obs);
        $act->appendChild($innerEntryRel);
    }

    private function appendEncounterPerformer(DOMElement $encounter, DOMElement $enc): void
    {
        $performer = $this->createElement('performer');
        $assignedEntity = $this->createElement('assignedEntity');

        $npi = $this->xpathValue('npi', $enc);
        $id = $this->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.4.6');
        if ($npi !== '') {
            $id->setAttribute('extension', $npi);
        }
        $assignedEntity->appendChild($id);

        $code = $this->createElement('code');
        $this->applyCodedOrNullFlavor(
            $code,
            $this->xpathValue('physician_type_code', $enc),
            $this->xpathValue('physician_type', $enc),
            '2.16.840.1.113883.6.96',
            $this->xpathValue('physician_code_type', $enc),
        );
        $assignedEntity->appendChild($code);

        $assignedPerson = $this->createElement('assignedPerson');
        $assignedPerson->appendChild($this->createPersonName(
            family: $this->xpathValue('lname', $enc),
            given: $this->xpathValue('fname', $enc),
        ));
        $assignedEntity->appendChild($assignedPerson);

        $performer->appendChild($assignedEntity);
        $encounter->appendChild($performer);
    }

    private function appendEncounterLocation(DOMElement $encounter, DOMElement $enc): void
    {
        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'LOC');

        $role = $this->createElement('participantRole');
        $role->setAttribute('classCode', 'SDLOC');

        $this->appendTemplateId($role, '2.16.840.1.113883.10.20.22.4.32');

        $locationDetails = $this->xpathValue('location_details', $enc);
        $code = $this->createElement('code');
        $code->setAttribute('code', '1160-1');
        // Node.js includes trailing space only when location details are empty (just commas)
        $hasActualData = trim(str_replace(',', '', $locationDetails)) !== '';
        $code->setAttribute('displayName', $hasActualData ? $locationDetails : $locationDetails . ' ');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.259');
        $code->setAttribute('codeSystemName', 'HealthcareServiceLocation');
        $role->appendChild($code);

        // Address from encounter provider facility
        $street = $this->xpathValue('/CCDA/encounter_provider/facility_street');
        $city = $this->xpathValue('/CCDA/encounter_provider/facility_city');
        $state = $this->xpathValue('/CCDA/encounter_provider/facility_state');
        $postalCode = $this->xpathValue('/CCDA/encounter_provider/facility_postal_code');
        $country = $this->xpathValue('/CCDA/encounter_provider/facility_country_code');
        $addr = $this->createElement('addr');
        if ($street !== '') {
            $addr->appendChild($this->createElement('streetAddressLine', $street));
        }
        if ($city !== '') {
            $addr->appendChild($this->createElement('city', $city));
        }
        if ($state !== '') {
            $addr->appendChild($this->createElement('state', $state));
        }
        if ($postalCode !== '') {
            $addr->appendChild($this->createElement('postalCode', $postalCode));
        }
        $addr->appendChild($this->createElement('country', $country !== '' ? $country : 'US'));
        $role->appendChild($addr);

        // Telecom
        $phone = $this->xpathValue('/CCDA/encounter_provider/facility_phone');
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('use', 'WP');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $role->appendChild($telecom);
        }

        // Node omits the playingEntity entirely when no facility name is
        // available rather than emitting an empty <name/>.
        $facilityName = $this->xpathValue('/CCDA/encounter_provider/facility_name');
        if ($facilityName !== '') {
            $playingEntity = $this->createElement('playingEntity');
            $playingEntity->setAttribute('classCode', 'PLC');
            $playingEntity->appendChild($this->createElement('name', $facilityName));
            $role->appendChild($playingEntity);
        }

        $participant->appendChild($role);
        $encounter->appendChild($participant);
    }

    private function renderImmunizationsSection(DOMElement $structuredBody): void
    {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $immunizations = $this->xpath('/CCDA/immunizations/immunization');
        if ($immunizations->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.2');
        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.2.1');

        $section->appendChild($this->createLoincCode('11369-6', 'Immunizations'));
        $section->appendChild($this->createElement('title', 'Immunizations'));

        if ($immunizations->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendImmunizationsNarrative($section, $immunizations);

            $index = 1;
            foreach ($immunizations as $imm) {
                $this->appendImmunizationEntry($section, $imm, $index);
                $index++;
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $immunizations
     */
    private function appendImmunizationsNarrative(DOMElement $section, \DOMNodeList $immunizations): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Vaccine', 'Date', 'Status']);

        $index = 1;
        foreach ($immunizations as $imm) {
            $codeText = $this->xpathValue('code_text', $imm);
            $administeredOn = $this->xpathValue('administered_on', $imm);
            $status = $this->xpathValue('status', $imm);
            // Node.js service displays "completed" as "complete"
            if ($status === 'completed') {
                $status = 'complete';
            }

            $tbody = $this->createElement('tbody');
            $row = $this->createElement('tr');

            $cell1 = $this->createElement('td', $codeText);
            $cell1->setAttribute('ID', 'immunization' . $index);
            $row->appendChild($cell1);

            $row->appendChild($this->createElement('td', $administeredOn));
            $row->appendChild($this->createElement('td', $status));

            $tbody->appendChild($row);
            $table->appendChild($tbody);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendImmunizationEntry(DOMElement $section, DOMElement $imm, int $index): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $status = $this->xpathValue('status', $imm);
        [$moodCode, $negationInd] = $this->getImmunizationMoodAttributes($status);

        $subAdmin = $this->createElement('substanceAdministration');
        $subAdmin->setAttribute('classCode', 'SBADM');
        $subAdmin->setAttribute('moodCode', $moodCode);
        $subAdmin->setAttribute('negationInd', $negationInd);

        $this->appendVersionedTemplateId($subAdmin, '2.16.840.1.113883.10.20.22.4.52', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $imm);
        $ext = $this->xpathValue('extension', $imm);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $subAdmin->appendChild($id);

        $text = $this->createElement('text');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#immunization' . $index);
        $text->appendChild($ref);
        $subAdmin->appendChild($text);

        $this->appendStatusCode($subAdmin, ActStatus::Completed);

        $administeredFormatted = $this->xpathValue('administered_formatted', $imm);
        $effTime = $this->output->createElement('effectiveTime');
        $this->setXsiType($effTime, 'IVL_TS');
        $low = $this->createElement('low');
        $low->setAttribute('value', $administeredFormatted);
        $effTime->appendChild($low);
        $subAdmin->appendChild($effTime);

        $sequenceNumber = $this->xpathValue('sequence_number', $imm);
        if ($sequenceNumber !== '') {
            $repeatNumber = $this->createElement('repeatNumber');
            $repeatNumber->setAttribute('value', $sequenceNumber);
            $subAdmin->appendChild($repeatNumber);
        }

        $routeCode = $this->createElement('routeCode');
        $route = $this->mapRouteCode($this->xpathValue('route_code', $imm));
        if ($route !== '') {
            $routeCode->setAttribute('code', $route);
            $routeCode->setAttribute('codeSystem', '2.16.840.1.113883.3.26.1.1');
        } else {
            $routeCode->setAttribute('nullFlavor', 'UNK');
        }
        $subAdmin->appendChild($routeCode);

        $this->appendImmunizationApproachSite($subAdmin, $imm);
        $this->appendImmunizationDoseQuantity($subAdmin, $imm);
        $this->appendImmunizationConsumable($subAdmin, $imm, $index);
        $this->appendImmunizationPerformer($subAdmin, $imm);

        $authorEl = $this->xpath('author', $imm)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($subAdmin, $authorEl);
        }

        $this->appendImmunizationEducation($subAdmin);

        if ($status === 'refused') {
            $this->appendImmunizationRefusalReason($subAdmin, $imm);
        }

        $entry->appendChild($subAdmin);
        $section->appendChild($entry);
    }

    private function appendImmunizationEducation(DOMElement $subAdmin): void
    {
        $entryRelationship = $this->createElement('entryRelationship');
        $entryRelationship->setAttribute('typeCode', 'SUBJ');
        $entryRelationship->setAttribute('inversionInd', 'true');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'INT');

        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.20');

        $code = $this->createElement('code');
        $code->setAttribute('code', '171044003');
        $code->setAttribute('displayName', 'immunization education');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $act->appendChild($code);

        $this->appendStatusCode($act, ActStatus::Completed);

        $entryRelationship->appendChild($act);
        $subAdmin->appendChild($entryRelationship);
    }

    private function appendImmunizationConsumable(DOMElement $subAdmin, DOMElement $imm, int $index): void
    {
        $consumable = $this->createElement('consumable');
        $mfgProduct = $this->createElement('manufacturedProduct');
        $mfgProduct->setAttribute('classCode', 'MANU');

        $this->appendVersionedTemplateId($mfgProduct, '2.16.840.1.113883.10.20.22.4.54', '2014-06-09');

        $id = $this->createElement('id');
        $id->setAttribute('nullFlavor', 'UNK');
        $mfgProduct->appendChild($id);

        $mfgMaterial = $this->createElement('manufacturedMaterial');
        $cvxCode = $this->xpathValue('cvx_code', $imm);
        $codeText = $this->xpathValue('code_text', $imm);
        $code = $this->createElement('code');
        $this->applyCodedOrNullFlavor($code, $cvxCode, $codeText, '2.16.840.1.113883.12.292', 'CVX');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        // The immunizations narrative identifies each vaccine cell as
        // immunizationN; Node referenced #imminfoN, which no element carries.
        $ref->setAttribute('value', '#immunization' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);
        $mfgMaterial->appendChild($code);

        $lotNumber = $this->xpathValue('lot_number', $imm);
        if ($lotNumber !== '') {
            $mfgMaterial->appendChild($this->createElement('lotNumberText', $lotNumber));
        }

        $mfgProduct->appendChild($mfgMaterial);

        $manufacturer = $this->xpathValue('manufacturer', $imm);
        if ($manufacturer !== '') {
            $mfgOrg = $this->createElement('manufacturerOrganization');
            $mfgOrg->appendChild($this->createElement('name', $manufacturer));
            $mfgProduct->appendChild($mfgOrg);
        }

        $consumable->appendChild($mfgProduct);
        $subAdmin->appendChild($consumable);
    }

    private function appendImmunizationPerformer(DOMElement $subAdmin, DOMElement $imm): void
    {
        $performer = $this->createElement('performer');
        $assignedEntity = $this->createElement('assignedEntity');

        $npi = $this->xpathValue('npi', $imm);
        $id = $this->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.4.6');
        if ($npi !== '') {
            $id->setAttribute('extension', $npi);
        }
        $assignedEntity->appendChild($id);

        $addr = $this->createElement('addr');
        $addr->appendChild($this->createElement('country', 'US'));
        $assignedEntity->appendChild($addr);

        $assignedPerson = $this->createElement('assignedPerson');
        $assignedPerson->appendChild($this->createPersonName(
            family: $this->xpathValue('lname', $imm),
            given: $this->xpathValue('fname', $imm),
        ));
        $assignedEntity->appendChild($assignedPerson);

        // Node omits the representedOrganization when no facility name is known
        // rather than emitting an empty <name/>.
        $facilityName = $this->xpathValue('facility_name', $imm);
        if ($facilityName !== '') {
            $repOrg = $this->createElement('representedOrganization');
            $repOrg->appendChild($this->createElement('name', $facilityName));
            $assignedEntity->appendChild($repOrg);
        }

        $performer->appendChild($assignedEntity);
        $subAdmin->appendChild($performer);
    }

    /**
     * @return array{string, string} [moodCode, negationInd]
     */
    private function getImmunizationMoodAttributes(string $status): array
    {
        return match ($status) {
            'refused' => ['EVN', 'true'],
            'pending' => ['INT', 'false'],
            default => ['EVN', 'false'],
        };
    }

    private function appendImmunizationApproachSite(DOMElement $subAdmin, DOMElement $imm): void
    {
        $bodySiteCode = $this->xpathValue('body_site_code', $imm);
        $bodySiteName = $this->xpathValue('body_site', $imm);
        if ($bodySiteCode === '' && $bodySiteName === '') {
            return;
        }

        $approachSiteCode = $this->createElement('approachSiteCode');
        if ($bodySiteCode !== '') {
            $approachSiteCode->setAttribute('code', $bodySiteCode);
            $approachSiteCode->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
            $approachSiteCode->setAttribute('codeSystemName', 'SNOMED CT');
        }
        if ($bodySiteName !== '') {
            $approachSiteCode->setAttribute('displayName', $bodySiteName);
        }
        $subAdmin->appendChild($approachSiteCode);
    }

    private function appendImmunizationDoseQuantity(DOMElement $subAdmin, DOMElement $imm): void
    {
        $doseValue = $this->xpathValue('dose_value', $imm);
        $doseUnit = $this->xpathValue('dose_unit', $imm);
        if ($doseValue === '' && $doseUnit === '') {
            return;
        }

        $doseQuantity = $this->createElement('doseQuantity');
        if ($doseValue !== '') {
            $doseQuantity->setAttribute('value', $doseValue);
        }
        if ($doseUnit !== '') {
            $doseQuantity->setAttribute('unit', $doseUnit);
        }
        $subAdmin->appendChild($doseQuantity);
    }

    private function appendImmunizationRefusalReason(DOMElement $subAdmin, DOMElement $imm): void
    {
        $refusalReasonCode = $this->xpathValue('refusal_reason_code', $imm);
        $refusalReasonName = $this->xpathValue('refusal_reason', $imm);
        if ($refusalReasonCode === '' && $refusalReasonName === '') {
            return;
        }

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'RSON');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.53');

        $obsId = $this->createElement('id');
        $obsId->setAttribute('nullFlavor', 'UNK');
        $obs->appendChild($obsId);

        $code = $this->createElement('code');
        if ($refusalReasonCode !== '') {
            $code->setAttribute('code', $refusalReasonCode);
            $code->setAttribute('codeSystem', '2.16.840.1.113883.5.8');
        }
        if ($refusalReasonName !== '') {
            $code->setAttribute('displayName', $refusalReasonName);
        }
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $entryRel->appendChild($obs);
        $subAdmin->appendChild($entryRel);
    }

    private function renderVitalSignsSection(DOMElement $structuredBody): void
    {
        [$component, $section] = $this->createSection(
            '2.16.840.1.113883.10.20.22.2.4.1',
            '2015-08-01',
            '8716-3',
            'Vital Signs',
        );

        $vitals = $this->xpath('/CCDA/history_physical/vitals_list/vitals');
        // A section with no entries and no nullFlavor fails the entries-required
        // conformance, and its narrative table would carry a thead with no tbody
        // (cvc-complex-type.2.4.b).
        if ($vitals->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
            $section->appendChild($this->createElement('text', 'Not Available'));
            $this->appendSection($structuredBody, $component, $section);
            return;
        }

        // The narrative and the entries are built from one measurement list, so
        // each observation's originalText references the cell showing its own
        // value. Node rendered seven fixed columns whose headers did not match
        // the values beneath them (BMI under "Body Temperature") and numbered
        // the entry references independently of the cells, so most references
        // pointed at another measurement or at no cell at all.
        $rows = [];
        $refIndex = 1;
        foreach ($vitals as $vital) {
            $measurements = [];
            foreach ($this->vitalMeasurements($vital) as $measurement) {
                $measurement['refId'] = 'vital' . $refIndex++;
                $measurements[] = $measurement;
            }
            $rows[] = [$vital, $measurements];
        }

        $this->appendVitalsNarrative($section, $rows);
        foreach ($rows as [$vital, $measurements]) {
            $this->appendVitalOrganizer($section, $vital, $measurements);
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * The measurements recorded on one vitals form, in entry order.
     *
     * @return list<array{loinc: string, name: string, value: string, unit: string, extension: string, root: string, interpretation: string}>
     */
    private function vitalMeasurements(DOMElement $vital): array
    {
        $shaExt = $this->xpathValue('sha_extension', $vital);
        // Respiratory rate and temperature carry their own id roots, as in Node.
        $definitions = [
            ['bps', '8480-6', 'Blood Pressure Systolic', 'mm[Hg]', $shaExt],
            ['bpd', '8462-4', 'Blood Pressure Diastolic', 'mm[Hg]', $shaExt],
            ['bp_avg', '96607-7', 'Average Blood Pressure', 'mm[Hg]', $shaExt],
            ['avg_systolic', '96608-5', 'Average Systolic Blood Pressure', 'mm[Hg]', $shaExt],
            ['avg_diastolic', '96609-3', 'Average Diastolic Blood Pressure', 'mm[Hg]', $shaExt],
            ['height', '8302-2', 'Height', $this->xpathValue('unit_height', $vital), $shaExt],
            ['weight', '29463-7', 'Weight Measured', $this->xpathValue('unit_weight', $vital), $shaExt],
            ['BMI', '39156-5', 'BMI (Body Mass Index)', 'kg/m2', $shaExt],
            ['pulse', '8867-4', 'Heart Rate', '/min', $shaExt],
            ['breath', '9279-1', 'Respiratory Rate', '/min', '2.16.840.1.113883.3.140.1.0.6.10.14.2'],
            ['temperature', '8310-5', 'Body Temperature', $this->xpathValue('unit_temperature', $vital), '2.16.840.1.113883.3.140.1.0.6.10.14.3'],
            ['oxygen_saturation', '59408-5', 'O2 % BldC Oximetry', '%', $shaExt],
            ['ped_weight_height', '77606-2', 'Weight for Height Percentile', '%', $shaExt],
            ['inhaled_oxygen_concentration', '3150-0', 'Inhaled Oxygen Concentration', '%', $shaExt],
            ['ped_bmi', '59576-9', 'BMI Percentile', '%', $shaExt],
            ['ped_head_circ', '8289-1', 'Head Occipital-frontal Circumference Percentile', '%', $shaExt],
        ];

        $measurements = [];
        foreach ($definitions as [$key, $loinc, $name, $unit, $root]) {
            $value = $this->xpathValue($key, $vital);
            if ($value === '') {
                continue;
            }
            // Values are sent as recorded. Node rounded the temperature up to a
            // whole degree (37.8 Cel became 38, 98.6 [degF] became 99).
            $interpretation = 'Normal';
            if ($key === 'BMI') {
                $interpretation = match ($this->xpathValue('BMI_status', $vital)) {
                    'Overweight' => 'High',
                    'Underweight' => 'Low',
                    default => 'Normal',
                };
            }
            $measurements[] = [
                'loinc' => $loinc,
                'name' => $name,
                'value' => $value,
                'unit' => $unit,
                'extension' => $this->xpathValue('extension_' . $key, $vital),
                'root' => $root,
                'interpretation' => $interpretation,
            ];
        }
        return $measurements;
    }

    /**
     * One row per recorded measurement; the value cell carries the ID its
     * observation references.
     *
     * @param list<array{DOMElement, list<array{loinc: string, name: string, value: string, unit: string, extension: string, root: string, interpretation: string, refId: string}>}> $rows
     */
    private function appendVitalsNarrative(DOMElement $section, array $rows): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Date', 'Vital Sign', 'Value']);

        foreach ($rows as [$vital, $measurements]) {
            $tbody = $this->createElement('tbody');
            $date = $this->xpathValue('date', $vital);
            if ($measurements === []) {
                $row = $this->createElement('tr');
                $row->appendChild($this->createElement('td', $date));
                $row->appendChild($this->createElement('td', 'No Data Available'));
                $row->appendChild($this->createElement('td', 'No Data Available'));
                $tbody->appendChild($row);
            }
            foreach ($measurements as $measurement) {
                $row = $this->createElement('tr');
                $row->appendChild($this->createElement('td', $date));
                $row->appendChild($this->createElement('td', $measurement['name']));
                $valueCell = $this->createElement('td', trim($measurement['value'] . ' ' . $measurement['unit']));
                $valueCell->setAttribute('ID', $measurement['refId']);
                $row->appendChild($valueCell);
                $tbody->appendChild($row);
            }
            $table->appendChild($tbody);
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    /**
     * @param list<array{loinc: string, name: string, value: string, unit: string, extension: string, root: string, interpretation: string, refId: string}> $measurements
     */
    private function appendVitalOrganizer(DOMElement $section, DOMElement $vital, array $measurements): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $organizer = $this->createElement('organizer');
        $organizer->setAttribute('classCode', 'CLUSTER');
        $organizer->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($organizer, '2.16.840.1.113883.10.20.22.4.26', '2015-08-01');

        $shaExt = $this->xpathValue('sha_extension', $vital);
        $ext = $this->xpathValue('extension', $vital);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt);
        $id->setAttribute('extension', $ext);
        $organizer->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', '46680005');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED-CT');
        $code->setAttribute('displayName', 'Vital signs');
        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '74728-7');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $translation->setAttribute('displayName', 'Vital signs');
        $code->appendChild($translation);
        $organizer->appendChild($code);

        $this->appendStatusCode($organizer, ActStatus::Completed);

        $date = $this->xpathValue('date', $vital);
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $date);
        $organizer->appendChild($effectiveTime);

        foreach ($measurements as $measurement) {
            $this->appendVitalObservation(
                $organizer,
                $vital,
                $measurement['value'],
                $measurement['unit'],
                $measurement['extension'],
                $measurement['root'],
                $measurement['loinc'],
                $measurement['name'],
                $measurement['refId'],
                $measurement['interpretation'],
            );
        }

        $entry->appendChild($organizer);
        $section->appendChild($entry);
    }

    private function appendVitalObservation(
        DOMElement $organizer,
        DOMElement $vital,
        string $value,
        string $unit,
        string $extension,
        string $root,
        string $loincCode,
        string $displayName,
        string $refId,
        string $interpretation = 'Normal',
    ): void {
        $component = $this->createElement('component');
        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.27', '2014-06-09');

        $id = $this->createElement('id');
        $id->setAttribute('root', $root);
        $id->setAttribute('extension', $extension);
        $obs->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', $loincCode);
        $code->setAttribute('displayName', $displayName);
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', 'LOINC');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#' . $refId);
        $origText->appendChild($ref);
        $code->appendChild($origText);
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $date = $this->xpathValue('date', $vital);
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $date);
        $obs->appendChild($effectiveTime);

        $valueEl = $this->output->createElement('value');
        $this->setXsiType($valueEl, 'PQ');
        $valueEl->setAttribute('value', $value);
        if ($unit !== '') {
            $valueEl->setAttribute('unit', $unit);
        }
        $obs->appendChild($valueEl);

        $interpCode = match ($interpretation) {
            'High' => 'H',
            'Low' => 'L',
            default => 'N',
        };
        $interp = $this->createElement('interpretationCode');
        $interp->setAttribute('displayName', $interpretation);
        $interp->setAttribute('code', $interpCode);
        $interp->setAttribute('codeSystem', '2.16.840.1.113883.5.83');
        $interp->setAttribute('codeSystemName', 'HL7 Result Interpretation');
        $obs->appendChild($interp);

        $authorEl = $this->xpath('author', $vital)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $component->appendChild($obs);
        $organizer->appendChild($component);
    }

    private function renderSocialHistorySection(DOMElement $structuredBody): void
    {
        $socialHistory = $this->xpath('/CCDA/history_physical/social_history/history_element');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        // Check for USCDI data - matches Node.js logic that only generates
        // social history section when there are history items OR sex_observation is present
        $patientGender = $this->xpathValue('/CCDA/patient/gender');
        $sexObservation = $this->xpathValue('/CCDA/patient/sex_observation');
        $occupationCode = $this->xpathValue('/CCDA/occupation/occupation_code');
        // The internal XML carries three sibling tribal elements: tribal_code (the
        // numeric TribalEntityUS code, e.g. "65"), tribal_title (the display name,
        // e.g. "Coquille Indian Tribe") and tribal (an internal slug, e.g.
        // "coquille"). Only tribal_code is a valid @code for the CD value; the slug
        // is not a code in any system. Fall back to the slug only so a document with
        // no coded tribal data still round-trips as it did before.
        $tribalCode = $this->xpathValue('/CCDA/patient/tribal_code');
        $tribalTitle = $this->xpathValue('/CCDA/patient/tribal_title');
        if ($tribalCode === '') {
            $tribalCode = $this->xpathValue('/CCDA/patient/tribal');
            $tribalTitle = $tribalTitle !== '' ? $tribalTitle : $tribalCode;
        }
        $pregnancyCode = $this->xpathValue('/CCDA/sdoh_data/pregnancy_code');
        $hungerRiskCode = $this->xpathValue('/CCDA/social_history_sdoh/hunger_vital_signs/risk_status/answer_code');
        // Disability status is NOT a social history observation. The Node service
        // renders it as a Disability Status Observation (2.16.840.1.113883.10.20.22.4.505)
        // in the Functional Status section; see renderFunctionalStatusSection(). The
        // Social History Observation (...4.38) shape this section previously used for
        // disability has no counterpart in the Node section trees --
        // socialHistoryEntryLevel.disabilityAssessmentObservation is exported but never
        // referenced by any section, so it is never emitted.
        // Note: patientGender alone does NOT trigger social history generation per Node.js logic
        $hasUscdiData = $sexObservation !== '' || $occupationCode !== '' || $tribalCode !== '' || $pregnancyCode !== '' || $hungerRiskCode !== '';

        if ($socialHistory->length === 0 && !$hasUscdiData) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.17', '2015-08-01');

        $section->appendChild($this->createLoincCode('29762-2', 'Social History'));
        $section->appendChild($this->createElement('title', 'Social History'));

        if ($socialHistory->length === 0 && !$hasUscdiData) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendSocialHistoryNarrative($section, $socialHistory);

            // Social history entries from history_element items
            foreach ($socialHistory as $item) {
                $this->appendSocialHistoryEntry($section, $item);
            }

            // USCDI Social History Observations - order matches Node.js
            $this->appendSexAssignedAtBirthEntry($section, $patientGender);
            $this->appendSexualOrientationObservationEntry($section);
            $this->appendGenderIdentityObservationEntry($section);
            $this->appendSexObservationEntry($section, $sexObservation);
            $this->appendOccupationObservationEntry($section, $occupationCode);
            $this->appendTribalAffiliationObservationEntry($section, $tribalCode, $tribalTitle);
            $this->appendPregnancyStatusObservationEntry($section, $pregnancyCode);
            $this->appendHungerVitalSignsObservationEntry($section, $hungerRiskCode);
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $items
     */
    private function appendSocialHistoryNarrative(DOMElement $section, \DOMNodeList $items): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Social History Element', 'Description', 'Effective Dates']);

        $index = 1;
        foreach ($items as $item) {
            $element = $this->xpathValue('element', $item);
            $elementLower = strtolower($element);

            // Only include smoking-related items in narrative per Node.js behavior
            if (!str_contains($elementLower, 'smok') && !str_contains($elementLower, 'tobacco')) {
                continue;
            }

            $description = $this->xpathValue('description', $item);
            $date = $this->xpathValue('date', $item);

            $descDisplay = $description !== '' ? $description : 'No Data Available';
            // Match node's moment.js "Invalid date" narrative for unknown dates.
            $dateDisplay = $date !== '' ? $this->formatDateForDisplay($date) : 'Invalid date';

            $this->appendTableRow($table, [$element, $descDisplay, $dateDisplay], 'social' . $index);
            $index++;
        }

        // A table with a thead and no tbody is schema-invalid
        // (cvc-complex-type.2.4.b). The section can be non-empty on its USCDI
        // observations alone while carrying no smoking or tobacco history
        // element, which is the only kind of row this table holds.
        if ($index === 1) {
            $section->appendChild($this->createElement('text', 'Not Available'));
            return;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendSocialHistoryEntry(DOMElement $section, DOMElement $item): void
    {
        // Node.js only generates entries when value contains "smoke"
        $description = $this->xpathValue('description', $item);
        if ($description === '' || !str_contains(strtolower($description), 'smoke')) {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');
        $this->appendSmokingStatusObservation($entry, $item);
        $section->appendChild($entry);
    }

    private function appendSmokingStatusObservation(DOMElement $entry, DOMElement $item): void
    {
        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.78');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($obs, $shaExt, $ext);

        // Code (LOINC for smoking status)
        $obs->appendChild($this->createLoincCode('72166-2', 'Tobacco smoking status'));

        // Status
        $this->appendStatusCode($obs, ActStatus::Completed);

        // Effective time
        $date = $this->xpathValue('date', $item);
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $obs->appendChild($effectiveTime);
        }

        // Value (smoking status code)
        $description = $this->xpathValue('description', $item);
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $smokingCode = $this->mapSmokingStatusCode($description);
        if ($smokingCode['code'] !== null) {
            $value->setAttribute('code', $smokingCode['code']);
        }
        $value->setAttribute('displayName', $smokingCode['displayName']);
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED CT');
        $obs->appendChild($value);

        $entry->appendChild($obs);
    }

    /**
     * Maps smoking status description to SNOMED code.
     *
     * Node.js does exact case-sensitive lookup against OID 2.16.840.1.113883.11.20.9.38
     * value set. If no match, returns the input as displayName with no code.
     *
     * @return array{code: string|null, displayName: string}
     */
    private function mapSmokingStatusCode(string $description): array
    {
        // Reverse lookup table matching Node.js oe-blue-button-meta OID 2.16.840.1.113883.11.20.9.38
        // This is an exact case-sensitive match, same as Node.js displayNameCode()
        $table = [
            'Current every day smoker' => '449868002',
            'Current some day smoker' => '428041000124106',
            'Former smoker' => '8517006',
            'Never smoker' => '266919005',
            'Smoker, current status unknown' => '77176002',
            'Unknown if ever smoked' => '266927001',
            'Tobacco use and exposure' => '229819007',
            'Exercise' => '256235009',
            'Alcohol intake' => '160573003',
            'Nutritional observable' => '364393001',
            'Employment detail' => '364703007',
            'Toxic exposure status' => '425400000',
            'Details of drug misuse behavior' => '363908000',
            'Health-related behavior' => '228272008',
            'Educational Achievement' => '105421008',
        ];

        $code = $table[$description] ?? null;

        return [
            'code' => $code,
            'displayName' => $description,
        ];
    }

    private function appendSexObservationEntry(DOMElement $section, string $sexObservation): void
    {
        if ($sexObservation === '') {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.507', '2023-06-28');

        $this->appendId($obs, $this->generateUuid());

        $obs->appendChild($this->createLoincCode('46098-0', 'Sex'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($effTime);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');

        $sexCode = $this->mapSexObservationCode($sexObservation);
        $value->setAttribute('code', $sexCode['code']);
        $value->setAttribute('codeSystem', $sexCode['codeSystem']);
        $value->setAttribute('displayName', $sexCode['displayName']);
        $obs->appendChild($value);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    /**
     * @return array{code: string, codeSystem: string, displayName: string}
     */
    private function mapSexObservationCode(string $sex): array
    {
        $sex = strtolower(trim($sex));

        return match ($sex) {
            'male', 'm' => [
                'code' => '248153007',
                'codeSystem' => '2.16.840.1.113883.6.96',
                'displayName' => 'Male',
            ],
            'female', 'f' => [
                'code' => '248152002',
                'codeSystem' => '2.16.840.1.113883.6.96',
                'displayName' => 'Female',
            ],
            'nonbinary' => [
                'code' => '33791000087105',
                'codeSystem' => '2.16.840.1.113883.6.96',
                'displayName' => 'Identifies as nonbinary gender (finding)',
            ],
            'asked-declined' => [
                'code' => 'asked-declined',
                'codeSystem' => '2.16.840.1.113883.4.642.4.1048',
                'displayName' => 'Asked But Declined',
            ],
            'unk', 'unknown' => [
                'code' => 'unknown',
                'codeSystem' => '2.16.840.1.113883.4.642.4.1048',
                'displayName' => 'Unknown',
            ],
            default => [
                'code' => 'unknown',
                'codeSystem' => '2.16.840.1.113883.4.642.4.1048',
                'displayName' => 'Unknown',
            ],
        };
    }

    private function appendSexAssignedAtBirthEntry(DOMElement $section, string $gender): void
    {
        if ($gender === '') {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.200', '2016-06-01');

        $obs->appendChild($this->createLoincCode('76689-9', 'Sex Assigned At Birth'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');

        $genderCode = $this->mapAdminGenderCode($gender);
        $value->setAttribute('code', $genderCode['code']);
        $value->setAttribute('codeSystem', $genderCode['codeSystem']);
        $value->setAttribute('codeSystemName', $genderCode['codeSystemName']);
        $value->setAttribute('displayName', $genderCode['displayName']);
        $obs->appendChild($value);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    /**
     * @return array{code: string, codeSystem: string, codeSystemName: string, displayName: string}
     */
    private function mapAdminGenderCode(string $gender): array
    {
        $gender = strtolower(trim($gender));

        return match ($gender) {
            'male', 'm' => [
                'code' => 'M',
                'codeSystem' => '2.16.840.1.113883.5.1',
                'codeSystemName' => 'HL7 AdministrativeGender',
                'displayName' => 'Male',
            ],
            'female', 'f' => [
                'code' => 'F',
                'codeSystem' => '2.16.840.1.113883.5.1',
                'codeSystemName' => 'HL7 AdministrativeGender',
                'displayName' => 'Female',
            ],
            default => [
                'code' => 'UN',
                'codeSystem' => '2.16.840.1.113883.5.1',
                'codeSystemName' => 'HL7 AdministrativeGender',
                'displayName' => 'Undifferentiated',
            ],
        };
    }

    private function appendSexualOrientationObservationEntry(DOMElement $section): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.38');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.501', '2022-06-01');

        $this->appendId($obs, $this->generateUuid());

        $obs->appendChild($this->createLoincCode('76690-7', 'Sexual Orientation'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($effTime);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendGenderIdentityObservationEntry(DOMElement $section): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.38');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.34.3.45', '2022-06-01');

        $this->appendId($obs, $this->generateUuid());

        $obs->appendChild($this->createLoincCode('76691-5', 'Gender Identity'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($effTime);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendOccupationObservationEntry(DOMElement $section, string $occupationCode): void
    {
        if ($occupationCode === '') {
            return;
        }

        $entry = $this->createElement('entry');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.503', '2023-05-01');

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $obs->appendChild($id);

        $obs->appendChild($this->createLoincCode('11341-5', 'History of occupation'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        // Effective time with low/high
        $startDate = $this->xpathValue('/CCDA/occupation/start_date');
        if ($startDate !== '') {
            $effTime = $this->createElement('effectiveTime');
            $low = $this->createElement('low');
            $this->setDateAttribute($low, $startDate);
            $effTime->appendChild($low);
            $obs->appendChild($effTime);
        }

        // Value
        $occupationTitle = $this->xpathValue('/CCDA/occupation/occupation_title');
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $occupationCode);
        $value->setAttribute('displayName', $occupationTitle);
        $value->setAttribute('codeSystem', '2.16.840.1.114222.4.5.327');
        $value->setAttribute('codeSystemName', 'Occupational Data for Health (ODH)');
        $obs->appendChild($value);

        // Industry entryRelationship
        $industryCode = $this->xpathValue('/CCDA/occupation/industry_code');
        if ($industryCode !== '') {
            $this->appendOccupationIndustryObservation($obs);
        }

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendOccupationIndustryObservation(DOMElement $parentObs): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'REFR');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.504', '2023-05-01');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $obs->appendChild($id);

        $obs->appendChild($this->createLoincCode('86188-0', 'History of occupation industry'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $industryStartDate = $this->xpathValue('/CCDA/occupation/industry_start_date');
        if ($industryStartDate !== '') {
            $effTime = $this->createElement('effectiveTime');
            $low = $this->createElement('low');
            $this->setDateAttribute($low, $industryStartDate);
            $effTime->appendChild($low);
            $obs->appendChild($effTime);
        }

        $industryCode = $this->xpathValue('/CCDA/occupation/industry_code');
        $industryTitle = $this->xpathValue('/CCDA/occupation/industry_title');
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $industryCode);
        $value->setAttribute('displayName', $industryTitle);
        $value->setAttribute('codeSystem', '2.16.840.1.114222.4.5.327');
        $value->setAttribute('codeSystemName', 'Occupational Data for Health (ODH)');
        $obs->appendChild($value);

        $entryRel->appendChild($obs);
        $parentObs->appendChild($entryRel);
    }

    private function appendTribalAffiliationObservationEntry(
        DOMElement $section,
        string $tribalCode,
        string $tribalTitle = ''
    ): void
    {
        if ($tribalCode === '') {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.506', '2023-05-01');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $obs->appendChild($id);

        $obs->appendChild($this->createLoincCode('95370-3', 'Tribal affiliation'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($effTime);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $tribalCode);
        $value->setAttribute('codeSystem', '2.16.840.1.113883.5.140');
        $value->setAttribute('codeSystemName', 'Tribal TribalEntityUS');
        $value->setAttribute('displayName', $tribalTitle !== '' ? $tribalTitle : $tribalCode);
        $obs->appendChild($value);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendPregnancyStatusObservationEntry(DOMElement $section, string $pregnancyCode): void
    {
        if ($pregnancyCode === '') {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.15.3.8', '2023-05-01');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $obs->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', 'ASSERTION');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $effTime = $this->createElement('effectiveTime');
        $effTime->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($effTime);

        $pregnancyTitle = $this->xpathValue('/CCDA/sdoh_data/pregnancy_title');
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $pregnancyCode);
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $value->setAttribute('codeSystemName', 'SNOMED-CT');
        $value->setAttribute('displayName', $pregnancyTitle);
        $obs->appendChild($value);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendHungerVitalSignsObservationEntry(DOMElement $section, string $riskCode): void
    {
        if ($riskCode === '') {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        // Outer Social History Observation wrapper
        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        // appendVersionedTemplateId also emits the plain root, so calling it per
        // version repeated the plain 4.38 templateId three times.
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.38');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.38', '2015-08-01');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.38', '2022-06-01');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $obs->appendChild($id);

        // Code for Social / personal history observable
        $code = $this->createElement('code');
        $code->setAttribute('code', '160476009');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $code->setAttribute('displayName', 'Social / personal history observable');

        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '8689-2');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $translation->setAttribute('displayName', 'History of Social function');
        $code->appendChild($translation);
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $assessDate = $this->xpathValue('/CCDA/social_history_sdoh/hunger_vital_signs/assessment_date');
        if ($assessDate !== '') {
            $effTime = $this->createElement('effectiveTime');
            $effTime->setAttribute('value', $assessDate);
            $obs->appendChild($effTime);
        }

        // Nested entryRelationship for Hunger Vital Signs panel
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'SPRT');

        $panelObs = $this->createElement('observation');
        $panelObs->setAttribute('classCode', 'OBS');
        $panelObs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($panelObs, '2.16.840.1.113883.10.20.22.4.69', '2022-06-01');

        if ($facilityOid !== '') {
            $uniqueId2 = $this->createElement('id');
            $uniqueId2->setAttribute('root', $facilityOid);
            $uniqueId2->setAttribute('extension', $this->generateUuid());
            $panelObs->appendChild($uniqueId2);
        }

        $id2 = $this->createElement('id');
        $id2->setAttribute('root', $this->generateUuid());
        $panelObs->appendChild($id2);

        $panelCode = $this->createElement('code');
        $panelCode->setAttribute('code', '88121-9');
        $panelCode->setAttribute('displayName', 'Hunger Vital Signs');
        $panelCode->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $panelCode->setAttribute('codeSystemName', 'LOINC');
        $panelObs->appendChild($panelCode);

        $derivExpr = $this->createElement('derivationExpr');
        $derivExpr->appendChild($this->output->createTextNode('Sum of hunger screening responses'));
        $panelObs->appendChild($derivExpr);

        $this->appendStatusCode($panelObs, ActStatus::Completed);

        if ($assessDate !== '') {
            $panelEffTime = $this->createElement('effectiveTime');
            $panelEffTime->setAttribute('value', $assessDate);
            $panelObs->appendChild($panelEffTime);
        }

        $score = $this->xpathValue('/CCDA/social_history_sdoh/hunger_vital_signs/score');
        $panelValue = $this->output->createElement('value');
        $this->setXsiType($panelValue, 'INT');
        $panelValue->setAttribute('value', $score !== '' ? $score : '0');
        $panelObs->appendChild($panelValue);

        // Question 1
        $q1Code = $this->xpathValue('/CCDA/social_history_sdoh/hunger_vital_signs/question1/code');
        if ($q1Code !== '') {
            $this->appendHungerVitalSignsQuestion($panelObs, 'question1');
        }

        // Question 2
        $q2Code = $this->xpathValue('/CCDA/social_history_sdoh/hunger_vital_signs/question2/code');
        if ($q2Code !== '') {
            $this->appendHungerVitalSignsQuestion($panelObs, 'question2');
        }

        $entryRel->appendChild($panelObs);
        $obs->appendChild($entryRel);

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function appendHungerVitalSignsQuestion(DOMElement $panelObs, string $questionKey): void
    {
        $basePath = '/CCDA/social_history_sdoh/hunger_vital_signs/' . $questionKey;

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'COMP');

        $qObs = $this->createElement('observation');
        $qObs->setAttribute('classCode', 'OBS');
        $qObs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($qObs, '2.16.840.1.113883.10.20.22.4.86');

        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $qObs->appendChild($uniqueId);
        }

        $id = $this->createElement('id');
        $id->setAttribute('root', $this->generateUuid());
        $qObs->appendChild($id);

        $qCode = $this->xpathValue($basePath . '/code');
        $qCodeSystem = $this->xpathValue($basePath . '/code_system');
        $qDisplay = $this->xpathValue($basePath . '/display');

        $code = $this->createElement('code');
        $code->setAttribute('code', $qCode);
        $code->setAttribute('displayName', $qDisplay);
        $code->setAttribute('codeSystem', $qCodeSystem !== '' ? $qCodeSystem : '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', 'LOINC');
        $qObs->appendChild($code);

        $this->appendStatusCode($qObs, ActStatus::Completed);

        $answerCode = $this->xpathValue($basePath . '/answer_code');
        $answerDisplay = $this->xpathValue($basePath . '/answer_display');

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $answerCode);
        $value->setAttribute('displayName', $answerDisplay);
        $value->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $qObs->appendChild($value);

        $entryRel->appendChild($qObs);
        $panelObs->appendChild($entryRel);
    }

    /**
     * Disability Status Observation (C-CDA 2.16.840.1.113883.10.20.22.4.505,
     * extension 2023-05-01).
     *
     * Port of Node functionalStatusEntryLevel.disabilityStatusObservation. Emitted
     * in the Functional Status section, not Social History: the ONC Edge Test Tool
     * enforces this template under Functional Status content validation for the
     * USCDI v3 b(1) ToC scenarios.
     *
     * Gated on overall_status being present, matching the Node template's
     * existsWhen (input.overall_status).
     */
    private function appendDisabilityStatusObservationEntry(DOMElement $section): void
    {
        $base = '/CCDA/sdoh_data/disability_assessment';

        $statusCode = $this->xpathValue($base . '/overall_status/code');
        $statusDisplay = $this->xpathValue($base . '/overall_status/display');
        $answerCode = $this->xpathValue($base . '/overall_status/answer_code');
        $answerDisplay = $this->xpathValue($base . '/overall_status/answer_display');
        $questions = $this->xpath($base . '/disability_questions/question');

        if ($statusCode === '' && $answerCode === '' && $questions->length === 0) {
            return;
        }

        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        // appendVersionedTemplateId emits both the extension form and the plain
        // form; a further appendTemplateId would duplicate the plain one.
        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.505', '2023-05-01');

        // id is SHALL 1..* on this template and on the supporting observations
        // below. Node's fieldLevel.uniqueId omits the id entirely when the
        // document has no root id, which leaves a conformance failure
        // (CONF:16724); fall back to a bare generated root instead, as node's
        // own fieldLevel.uniqueIdRoot does elsewhere.
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        $obs->appendChild($this->createUniqueId($facilityOid));

        // Node takes the code from overall_status.*; the IG example uses LOINC
        // 89571-4 "Disability Status [CUBS]". Fall back to that when the source
        // carries no code so the required <code> is never emitted empty.
        $code = $this->createElement('code');
        $codeSystem = $this->xpathValue($base . '/overall_status/code_system');
        $codeSystemName = $this->xpathValue($base . '/overall_status/code_system_name');
        $code->setAttribute('code', $statusCode !== '' ? $this->cleanCode($statusCode) : '89571-4');
        $code->setAttribute('codeSystem', $codeSystem !== '' ? $codeSystem : '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', $codeSystemName !== '' ? $codeSystemName : 'LOINC');
        if ($statusDisplay !== '') {
            $code->setAttribute('displayName', $statusDisplay);
        } elseif ($statusCode === '') {
            $code->setAttribute('displayName', 'Disability Status [CUBS]');
        }
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $this->xpathValue('/CCDA/created_time_timezone'));
        $obs->appendChild($effectiveTime);

        // value is drawn from the LOINC answer set associated with the status code.
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        if ($answerCode === '') {
            $value->setAttribute('nullFlavor', 'UNK');
        } else {
            $value->setAttribute('code', $this->cleanCode($answerCode));
            $value->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
            $value->setAttribute('codeSystemName', 'LOINC');
            if ($answerDisplay !== '') {
                $value->setAttribute('displayName', $answerDisplay);
            }
        }
        $obs->appendChild($value);

        // Individual disability questions as COMP entryRelationships.
        foreach ($questions as $question) {
            $qCode = $this->xpathValue('code', $question);
            $qAnswerCode = $this->xpathValue('answer_code', $question);

            if ($qCode === '' || $qAnswerCode === '') {
                continue;
            }

            $entryRel = $this->createElement('entryRelationship');
            $entryRel->setAttribute('typeCode', 'COMP');

            $qObs = $this->createElement('observation');
            $qObs->setAttribute('classCode', 'OBS');
            $qObs->setAttribute('moodCode', 'EVN');

            $this->appendTemplateId($qObs, '2.16.840.1.113883.10.20.22.4.86');

            $qObs->appendChild($this->createUniqueId($facilityOid));

            $qCodeSystem = $this->xpathValue('code_system', $question);
            $qCodeSystemName = $this->xpathValue('code_system_name', $question);
            $qCodeEl = $this->createElement('code');
            $qCodeEl->setAttribute('code', $this->cleanCode($qCode));
            $qCodeEl->setAttribute('codeSystem', $qCodeSystem !== '' ? $qCodeSystem : '2.16.840.1.113883.6.1');
            $qCodeEl->setAttribute('codeSystemName', $qCodeSystemName !== '' ? $qCodeSystemName : 'LOINC');
            $qDisplay = $this->xpathValue('display', $question);
            if ($qDisplay !== '') {
                $qCodeEl->setAttribute('displayName', $qDisplay);
            }
            $qObs->appendChild($qCodeEl);

            $this->appendStatusCode($qObs, ActStatus::Completed);

            $qAnswerSystem = $this->xpathValue('answer_code_system', $question);
            $qAnswerDisplay = $this->xpathValue('answer_display', $question);
            $qValue = $this->output->createElement('value');
            $this->setXsiType($qValue, 'CD');
            $qValue->setAttribute('code', $this->cleanCode($qAnswerCode));
            $qValue->setAttribute('codeSystem', $qAnswerSystem !== '' ? $qAnswerSystem : '2.16.840.1.113883.6.1');
            $qValue->setAttribute('codeSystemName', 'LOINC');
            if ($qAnswerDisplay !== '') {
                $qValue->setAttribute('displayName', $qAnswerDisplay);
            }
            $qObs->appendChild($qValue);

            $entryRel->appendChild($qObs);
            $obs->appendChild($entryRel);
        }

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function renderPayersSection(DOMElement $structuredBody): void
    {
        $payers = $this->xpath('/CCDA/payers/payer');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($payers->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.18');
        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.18', '2015-08-01');

        $section->appendChild($this->createLoincCode('48768-6', 'Payers'));
        $section->appendChild($this->createElement('title', 'Payers'));

        if ($payers->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendPayersNarrative($section, $payers);
            foreach ($payers as $payer) {
                $this->appendPayerEntry($section, $payer);
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $payers
     */
    private function appendPayersNarrative(DOMElement $section, \DOMNodeList $payers): void
    {
        $text = $this->createElement('text');
        $table = $this->createElement('table');
        $table->setAttribute('width', '100%');
        $table->setAttribute('border', '1');

        // Two header rows matching Node.js blue-button-generate
        $thead = $this->createElement('thead');
        $tr1 = $this->createElement('tr');
        $th1 = $this->createElement('th', 'Health Insurance Providers');
        $th1->setAttribute('colspan', '5');
        $tr1->appendChild($th1);
        $thead->appendChild($tr1);

        $tr2 = $this->createElement('tr');
        $tr2->appendChild($this->createElement('th', 'Payer Name'));
        $tr2->appendChild($this->createElement('th', 'Group ID'));
        $tr2->appendChild($this->createElement('th', 'Member ID'));
        $tr2->appendChild($this->createElement('th', 'Eligibility Start Date'));
        $tr2->appendChild($this->createElement('th', 'Eligibility End Date'));
        $thead->appendChild($tr2);
        $table->appendChild($thead);

        $tbody = $this->createElement('tbody');
        foreach ($payers as $payer) {
            $orgName = $this->xpathValue('policy/insurance/performer/organization/name', $payer);
            $groupId = $this->xpathValue('policy/identifiers/extension', $payer);
            $memberId = $this->xpathValue('participant/performer/identifiers/extension', $payer);
            $startDate = $this->xpathValue('participant/time_low', $payer);
            $endDate = $this->xpathValue('participant/time_high', $payer);

            $tr = $this->createElement('tr');
            $tr->appendChild($this->createElement('td', $orgName));
            $tr->appendChild($this->createElement('td', $groupId));
            $tr->appendChild($this->createElement('td', $memberId));
            $tr->appendChild($this->createElement('td', $startDate));
            // Match node's moment.js "Invalid date" narrative for unknown dates.
            $tr->appendChild($this->createElement('td', $endDate !== '' ? $endDate : 'Invalid date'));
            $tbody->appendChild($tr);
        }
        $table->appendChild($tbody);

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendPayerEntry(DOMElement $section, DOMElement $payer): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        // Coverage Activity
        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($act, '2.16.840.1.113883.10.20.22.4.60', '2015-08-01');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $act->appendChild($uniqueId);
        }

        // id
        $payerId = $this->xpathValue('identifiers/identifier', $payer);
        $id = $this->createElement('id');
        $id->setAttribute('root', $payerId !== '' ? $payerId : 'NI');
        $act->appendChild($id);

        $act->appendChild($this->createLoincCode('48768-6', 'Payment sources'));

        $this->appendStatusCode($act, ActStatus::Completed);

        // Policy Activity entryRelationship
        $this->appendPolicyActivity($act, $payer);

        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function appendPolicyActivity(DOMElement $act, DOMElement $payer): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'COMP');

        $policyAct = $this->createElement('act');
        $policyAct->setAttribute('classCode', 'ACT');
        $policyAct->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($policyAct, '2.16.840.1.113883.10.20.22.4.61', '2015-08-01');

        // id
        $policyId = $this->xpathValue('policy/identifiers/identifier', $payer);
        $policyExt = $this->xpathValue('policy/identifiers/extension', $payer);
        $id = $this->createElement('id');
        $id->setAttribute('root', $policyId !== '' ? $policyId : 'NI');
        $id->setAttribute('extension', $policyExt);
        $policyAct->appendChild($id);

        // Code - policy type (attributes on the code element)
        $policyCode = $this->xpathValue('policy/code/@code', $payer);
        $policyName = $this->xpathValue('policy/code/@name', $payer);
        $policyCodeSystem = $this->xpathValue('policy/code/@code_system', $payer);
        $policyCodeSystemName = $this->xpathValue('policy/code/@code_system_name', $payer);
        // Coverage type in Source of Payment Typology (2.16.840.1.113883.3.221.5).
        // Node defaults a missing type to 72 (PPO) named "Self"; an unknown
        // coverage type is carried as nullFlavor instead of asserting one.
        $payerCodeEl = $this->createPayerCode(
            $policyCode,
            $policyName,
            $policyCodeSystem !== '' ? $policyCodeSystem : '2.16.840.1.113883.3.221.5',
            $policyCodeSystemName !== '' ? $policyCodeSystemName : 'Source of Payment Typology',
        );
        // CONF:1198-32852: the policy code SHALL carry at least one translation (Payer value set). The outer code
        // is already a Source of Payment Typology code, but the builder writes the same default (72) for every
        // policy, so copying it here would only repeat that default. The per-payer value is the insurance
        // company's cqm_sop; until the payer input carries it, the translation is stated as nullFlavor.
        $payerTranslation = $this->createElement('translation');
        $payerTranslation->setAttribute('nullFlavor', 'UNK');
        $payerCodeEl->appendChild($payerTranslation);
        $policyAct->appendChild($payerCodeEl);

        $this->appendStatusCode($policyAct, ActStatus::Completed);

        // Performer - Insurance (Payer)
        $this->appendPayerPerformer($policyAct, $payer);

        // Performer - Guarantor
        $this->appendGuarantorPerformer($policyAct, $payer);

        // Participant - Covered party (COV)
        $this->appendPayerParticipant($policyAct, $payer);

        // Participant - Policy Holder (HLD)
        $this->appendPolicyHolderParticipant($policyAct, $payer);

        // EntryRelationship - Policy Reference
        $this->appendPolicyReference($policyAct, $payer);

        $entryRel->appendChild($policyAct);
        $act->appendChild($entryRel);
    }

    /**
     * A payer-section code: nullFlavor="UNK" when no code is known, otherwise
     * the code with whichever display name and system the input supplies.
     */
    private function createPayerCode(string $value, string $name, string $system, string $systemName): DOMElement
    {
        $code = $this->createElement('code');
        if ($value === '') {
            $code->setAttribute('nullFlavor', 'UNK');
            return $code;
        }
        $code->setAttribute('code', $value);
        if ($name !== '') {
            $code->setAttribute('displayName', $name);
        }
        if ($system !== '') {
            $code->setAttribute('codeSystem', $system);
        }
        if ($systemName !== '') {
            $code->setAttribute('codeSystemName', $systemName);
        }
        return $code;
    }

    private function appendPayerPerformer(DOMElement $policyAct, DOMElement $payer): void
    {
        $performer = $this->createElement('performer');
        $performer->setAttribute('typeCode', 'PRF');

        // Template ID for Payer Performer
        $this->appendTemplateId($performer, '2.16.840.1.113883.10.20.22.4.87');

        $assignedEntity = $this->createElement('assignedEntity');

        $performerId = $this->xpathValue('policy/insurance/performer/identifiers/identifier', $payer);
        $id = $this->createElement('id');
        $id->setAttribute('root', $performerId !== '' ? $performerId : 'NI');
        $assignedEntity->appendChild($id);

        // Code - read from input or default
        $insuranceCode = $this->xpathValue('policy/insurance/code/code', $payer);
        $insuranceCodeSystem = $this->xpathValue('policy/insurance/code/code_system', $payer);
        $insuranceCodeSystemName = $this->xpathValue('policy/insurance/code/code_system_name', $payer);
        $insuranceName = $this->xpathValue('policy/insurance/code/name', $payer);
        $code = $this->createElement('code');
        $code->setAttribute('code', $insuranceCode !== '' ? $insuranceCode : 'PAYOR');
        $code->setAttribute('displayName', $insuranceName !== '' ? $insuranceName : 'Invoice Payor');
        $code->setAttribute('codeSystem', $insuranceCodeSystem !== '' ? $insuranceCodeSystem : '2.16.840.1.113883.5.110');
        $code->setAttribute('codeSystemName', $insuranceCodeSystemName !== '' ? $insuranceCodeSystemName : 'RoleCode');
        $assignedEntity->appendChild($code);

        // Address
        $street = $this->xpathValue('policy/insurance/performer/address/street_lines', $payer);
        $city = $this->xpathValue('policy/insurance/performer/address/city', $payer);
        $state = $this->xpathValue('policy/insurance/performer/address/state', $payer);
        $zip = $this->xpathValue('policy/insurance/performer/address/zip', $payer);
        $country = $this->xpathValue('policy/insurance/performer/address/country', $payer);
        if ($street !== '' || $city !== '') {
            $addr = $this->createElement('addr');
            $addr->setAttribute('use', 'WP');
            if ($street !== '') {
                $addr->appendChild($this->createElement('streetAddressLine', $street));
            }
            if ($city !== '') {
                $addr->appendChild($this->createElement('city', $city));
            }
            if ($state !== '') {
                $addr->appendChild($this->createElement('state', $state));
            }
            if ($zip !== '') {
                $addr->appendChild($this->createElement('postalCode', $zip));
            }
            if ($country !== '') {
                $addr->appendChild($this->createElement('country', $country));
            }
            $assignedEntity->appendChild($addr);
        }

        // Phone
        $phone = $this->xpathValue('policy/insurance/performer/phone/number', $payer);
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $telecom->setAttribute('use', 'WP');
            $assignedEntity->appendChild($telecom);
        }

        // Organization
        $orgName = $this->xpathValue('policy/insurance/performer/organization/name', $payer);
        $repOrg = $this->createElement('representedOrganization');
        $repOrg->appendChild($this->createOrganizationName($orgName));
        $assignedEntity->appendChild($repOrg);

        $performer->appendChild($assignedEntity);
        $policyAct->appendChild($performer);
    }

    private function appendPayerParticipant(DOMElement $policyAct, DOMElement $payer): void
    {
        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'COV');

        $this->appendTemplateId($participant, '2.16.840.1.113883.10.20.22.4.89');

        // Time - always include both low and high
        $timeLow = $this->xpathValue('participant/time_low', $payer);
        $timeHigh = $this->xpathValue('participant/time_high', $payer);
        $time = $this->createElement('time');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $timeLow);
        $time->appendChild($low);
        $high = $this->createElement('high');
        $this->setDateAttribute($high, $timeHigh);
        $time->appendChild($high);
        $participant->appendChild($time);

        $participantRole = $this->createElement('participantRole');
        $participantRole->setAttribute('classCode', 'PAT');

        // ID from participant/performer/identifiers
        $participantIdRoot = $this->xpathValue('participant/performer/identifiers/identifier', $payer);
        $participantIdExt = $this->xpathValue('participant/performer/identifiers/extension', $payer);
        $id = $this->createElement('id');
        $id->setAttribute('root', $participantIdRoot !== '' ? $participantIdRoot : 'NI');
        $id->setAttribute('extension', $participantIdExt);
        $participantRole->appendChild($id);

        // Relationship to the subscriber, Coverage Role Type (CONF:1198-16078).
        // The internal XML carries it as attributes on participant/code; the
        // previous child-element path never matched, so every covered party
        // came out as SELF. An unknown relationship is nullFlavor, not SELF.
        $participantRole->appendChild($this->createPayerCode(
            $this->xpathValue('participant/code/@code', $payer),
            $this->xpathValue('participant/code/@name', $payer),
            trim($this->xpathValue('participant/code/@code_system', $payer), '"'),
            $this->xpathValue('participant/code/@code_system_name', $payer),
        ));

        // Address from participant/performer/address
        $street = $this->xpathValue('participant/performer/address/street_lines', $payer);
        $city = $this->xpathValue('participant/performer/address/city', $payer);
        $state = $this->xpathValue('participant/performer/address/state', $payer);
        $zip = $this->xpathValue('participant/performer/address/zip', $payer);
        $country = $this->xpathValue('participant/performer/address/country', $payer);
        if ($street !== '' || $city !== '') {
            $addr = $this->createElement('addr');
            $addr->setAttribute('use', 'HP');
            if ($street !== '') {
                $addr->appendChild($this->createElement('streetAddressLine', $street));
            }
            if ($city !== '') {
                $addr->appendChild($this->createElement('city', $city));
            }
            if ($state !== '') {
                $addr->appendChild($this->createElement('state', $state));
            }
            if ($zip !== '') {
                $addr->appendChild($this->createElement('postalCode', $zip));
            }
            if ($country !== '') {
                $addr->appendChild($this->createElement('country', $country));
            }
            $participantRole->appendChild($addr);
        }

        // PlayingEntity with name and birthTime
        $firstName = $this->xpathValue('participant/name/first', $payer);
        $middleName = $this->xpathValue('participant/name/middle', $payer);
        $lastName = $this->xpathValue('participant/name/last', $payer);
        $birthTime = $this->xpathValue('/CCDA/patient/dob');
        if ($firstName !== '' || $lastName !== '') {
            $playingEntity = $this->createElement('playingEntity');
            $playingEntity->appendChild($this->createPersonName(
                family: $lastName,
                given: $firstName,
                middle: $middleName,
            ));

            if ($birthTime !== '') {
                $bt = $this->output->createElementNS(self::NS_SDTC, 'sdtc:birthTime');
                $this->setDateAttribute($bt, $birthTime);
                $playingEntity->appendChild($bt);
            }
            $participantRole->appendChild($playingEntity);
        }

        $participant->appendChild($participantRole);
        $policyAct->appendChild($participant);
    }

    private function appendGuarantorPerformer(DOMElement $policyAct, DOMElement $payer): void
    {
        $guarantorId = $this->xpathValue('guarantor/identifiers/identifier', $payer);
        if ($guarantorId === '') {
            return;
        }

        $performer = $this->createElement('performer');
        $performer->setAttribute('typeCode', 'PRF');

        $this->appendTemplateId($performer, '2.16.840.1.113883.10.20.22.4.88');

        $assignedEntity = $this->createElement('assignedEntity');

        $id = $this->createElement('id');
        $id->setAttribute('root', $guarantorId);
        $assignedEntity->appendChild($id);

        // Code - GUAR
        $code = $this->createElement('code');
        $code->setAttribute('code', 'GUAR');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.5.110');
        $code->setAttribute('codeSystemName', 'HL7 Role');
        $assignedEntity->appendChild($code);

        // Address
        $street = $this->xpathValue('guarantor/address/street_lines', $payer);
        $city = $this->xpathValue('guarantor/address/city', $payer);
        $state = $this->xpathValue('guarantor/address/state', $payer);
        $zip = $this->xpathValue('guarantor/address/zip', $payer);
        $country = $this->xpathValue('guarantor/address/country', $payer);
        if ($street !== '' || $city !== '') {
            $addr = $this->createElement('addr');
            $addr->setAttribute('use', 'HP');
            if ($street !== '') {
                $addr->appendChild($this->createElement('streetAddressLine', $street));
            }
            if ($city !== '') {
                $addr->appendChild($this->createElement('city', $city));
            }
            if ($state !== '') {
                $addr->appendChild($this->createElement('state', $state));
            }
            if ($zip !== '') {
                $addr->appendChild($this->createElement('postalCode', $zip));
            }
            if ($country !== '') {
                $addr->appendChild($this->createElement('country', $country));
            }
            $assignedEntity->appendChild($addr);
        }

        // Telecom
        $phone = $this->xpathValue('guarantor/phone/number', $payer);
        if ($phone !== '') {
            $telecom = $this->createElement('telecom');
            $telecom->setAttribute('value', 'tel:' . $phone);
            $telecom->setAttribute('use', 'HP');
            $assignedEntity->appendChild($telecom);
        }

        // AssignedPerson with name
        $firstName = $this->xpathValue('guarantor/name/first', $payer);
        $middleName = $this->xpathValue('guarantor/name/middle', $payer);
        $lastName = $this->xpathValue('guarantor/name/last', $payer);
        $prefix = $this->xpathValue('guarantor/name/prefix', $payer);
        if ($firstName !== '' || $lastName !== '') {
            $assignedPerson = $this->createElement('assignedPerson');
            $assignedPerson->appendChild($this->createPersonName(
                family: $lastName,
                given: $firstName,
                middle: $middleName,
                prefix: $prefix,
            ));
            $assignedEntity->appendChild($assignedPerson);
        }

        $performer->appendChild($assignedEntity);
        $policyAct->appendChild($performer);
    }

    private function appendPolicyHolderParticipant(DOMElement $policyAct, DOMElement $payer): void
    {
        // Use policy_holder/performer data for HLD participant
        $policyHolderId = $this->xpathValue('policy_holder/performer/identifiers/identifier', $payer);
        $policyHolderExt = $this->xpathValue('policy_holder/performer/identifiers/extension', $payer);
        if ($policyHolderId === '' && $policyHolderExt === '') {
            return;
        }

        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'HLD');

        $this->appendTemplateId($participant, '2.16.840.1.113883.10.20.22.4.90');

        $participantRole = $this->createElement('participantRole');

        // ID
        $id = $this->createElement('id');
        $id->setAttribute('root', $policyHolderId !== '' ? $policyHolderId : 'NI');
        $id->setAttribute('extension', $policyHolderExt);
        $participantRole->appendChild($id);

        // Address from policy_holder/performer/address
        $street = $this->xpathValue('policy_holder/performer/address/street_lines', $payer);
        $city = $this->xpathValue('policy_holder/performer/address/city', $payer);
        $state = $this->xpathValue('policy_holder/performer/address/state', $payer);
        $zip = $this->xpathValue('policy_holder/performer/address/zip', $payer);
        $country = $this->xpathValue('policy_holder/performer/address/country', $payer);
        if ($street !== '' || $city !== '') {
            $addr = $this->createElement('addr');
            $addr->setAttribute('use', 'HP');
            if ($street !== '') {
                $addr->appendChild($this->createElement('streetAddressLine', $street));
            }
            if ($city !== '') {
                $addr->appendChild($this->createElement('city', $city));
            }
            if ($state !== '') {
                $addr->appendChild($this->createElement('state', $state));
            }
            if ($zip !== '') {
                $addr->appendChild($this->createElement('postalCode', $zip));
            }
            if ($country !== '') {
                $addr->appendChild($this->createElement('country', $country));
            }
            $participantRole->appendChild($addr);
        }

        $participant->appendChild($participantRole);
        $policyAct->appendChild($participant);
    }

    private function appendPolicyReference(DOMElement $policyAct, DOMElement $payer): void
    {
        $planName = $this->xpathValue('policy/plan_name', $payer);
        $policyId = $this->xpathValue('policy/identifiers/identifier', $payer);
        if ($planName === '' && $policyId === '') {
            return;
        }

        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'REFR');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'DEF');

        // ID
        $id = $this->createElement('id');
        $id->setAttribute('root', $policyId !== '' ? $policyId : $this->generateUuid());
        $act->appendChild($id);

        // Code - policy type. The internal XML carries it as an attribute on
        // policy/code; the child-element path never matched, so every policy
        // reference came out as 72. An unknown type is nullFlavor, not 72.
        $act->appendChild($this->createPayerCode(
            $this->xpathValue('policy/code/@code', $payer),
            'Health Insurance Plan Policy',
            '2.16.840.1.113883.3.221.5',
            'Source of Payment Typology',
        ));

        // Text - plan name
        if ($planName !== '') {
            $act->appendChild($this->createElement('text', $planName));
        }

        $entryRel->appendChild($act);
        $policyAct->appendChild($entryRel);
    }

    private function renderMedicalEquipmentSection(DOMElement $structuredBody): void
    {
        $devices = $this->xpath('/CCDA/medical_devices/device');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($devices->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.23', '2014-06-09');

        $section->appendChild($this->createLoincCode('46264-8', 'Medical Equipment'));
        $section->appendChild($this->createElement('title', 'Medical Equipment'));

        if ($devices->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendMedicalEquipmentNarrative($section, $devices);
            $index = 1;
            foreach ($devices as $device) {
                $this->appendMedicalEquipmentEntry($section, $device, $index);
                $index++;
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $devices
     */
    private function appendMedicalEquipmentNarrative(DOMElement $section, \DOMNodeList $devices): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Device', 'UDI', 'Start Date']);

        $index = 1;
        foreach ($devices as $device) {
            $codeText = $this->xpathValue('code_text', $device);
            $udi = $this->xpathValue('udi', $device);
            $startDate = $this->xpathValue('start_date', $device);

            $this->appendTableRow($table, [$codeText, $udi, $startDate], 'device' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendMedicalEquipmentEntry(DOMElement $section, DOMElement $device, int $index): void
    {
        $entry = $this->createElement('entry');

        $procedure = $this->createElement('procedure');
        $procedure->setAttribute('classCode', 'PROC');
        $procedure->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($procedure, '2.16.840.1.113883.10.20.22.4.14', '2014-06-09');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $procedure->appendChild($uniqueId);
        }

        // id
        $shaExt = $this->xpathValue('sha_extension', $device);
        $ext = $this->xpathValue('extension', $device);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt !== '' ? $shaExt : 'NI');
        $id->setAttribute('extension', $ext);
        $procedure->appendChild($id);

        // Code
        $deviceCode = $this->xpathValue('code', $device);
        $codeText = $this->xpathValue('code_text', $device);
        $code = $this->createElement('code');
        if ($deviceCode !== '') {
            $code->setAttribute('code', $this->cleanCode($deviceCode));
        }
        if ($codeText !== '') {
            $code->setAttribute('displayName', $codeText);
        }
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $origText = $this->createElement('originalText');
        $ref = $this->createElement('reference');
        $ref->setAttribute('value', '#device' . $index);
        $origText->appendChild($ref);
        $code->appendChild($origText);
        $procedure->appendChild($code);

        $this->appendStatusCode($procedure, ActStatus::Completed);

        $startDate = $this->xpathValue('start_date', $device);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $startDate);
        $effectiveTime->appendChild($low);
        $procedure->appendChild($effectiveTime);

        // Author
        $authorEl = $this->xpath('author', $device)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($procedure, $authorEl);
        }

        // Participant (device)
        $this->appendDeviceParticipant($procedure, $device);

        $entry->appendChild($procedure);
        $section->appendChild($entry);
    }

    private function appendDeviceParticipant(DOMElement $procedure, DOMElement $device): void
    {
        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'DEV');

        $participantRole = $this->createElement('participantRole');
        $participantRole->setAttribute('classCode', 'MANU');

        $this->appendTemplateId($participantRole, '2.16.840.1.113883.10.20.22.4.37');

        $udi = $this->xpathValue('udi', $device);
        $id = $this->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.3.3719');
        $id->setAttribute('extension', $udi);
        $participantRole->appendChild($id);

        $playingDevice = $this->createElement('playingDevice');
        $deviceCode = $this->xpathValue('code', $device);
        $codeText = $this->xpathValue('code_text', $device);
        $code = $this->createElement('code');
        if ($deviceCode !== '') {
            $code->setAttribute('code', $this->cleanCode($deviceCode));
        }
        if ($codeText !== '') {
            $code->setAttribute('displayName', $codeText);
        }
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $playingDevice->appendChild($code);
        $participantRole->appendChild($playingDevice);

        $scopingEntity = $this->createElement('scopingEntity');
        $scopingId = $this->createElement('id');
        $scopingId->setAttribute('root', '2.16.840.1.113883.3.3719');
        $scopingEntity->appendChild($scopingId);
        $participantRole->appendChild($scopingEntity);

        $participant->appendChild($participantRole);
        $procedure->appendChild($participant);
    }

    private function renderFunctionalStatusSection(DOMElement $structuredBody): void
    {
        $functionalStatus = $this->xpath('/CCDA/functional_status/item');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($functionalStatus->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.14', '2014-06-09');

        $section->appendChild($this->createLoincCode('47420-5', 'Functional Status'));
        $section->appendChild($this->createElement('title', 'Functional Status'));

        if ($functionalStatus->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendFunctionalStatusNarrative($section, $functionalStatus);
            foreach ($functionalStatus as $item) {
                $this->appendFunctionalStatusEntry($section, $item);
            }
        }

        // Disability Status Observation is a sibling entry of the functional status
        // organizer, gated independently on its own data (Node: sectionLevel2
        // functionalStatusSection, dataKey "disability_status"). It is therefore
        // emitted even when there are no functional_status items and the section
        // carries nullFlavor="NI" -- matching the Node engine, which computes the
        // section attributes from the functional_status key alone but still renders
        // entry content.
        $this->appendDisabilityStatusObservationEntry($section);

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $items
     */
    private function appendFunctionalStatusNarrative(DOMElement $section, \DOMNodeList $items): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Functional Status', 'Date']);

        $index = 1;
        foreach ($items as $item) {
            $codeText = $this->xpathValue('code_text', $item);
            $date = $this->xpathValue('date', $item);
            $displayText = $codeText !== '' && $codeText !== 'NULL' ? $codeText : '';
            $this->appendTableRow($table, [$displayText, $date], 'functional_status' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendFunctionalStatusEntry(DOMElement $section, DOMElement $item): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $organizer = $this->createElement('organizer');
        $organizer->setAttribute('classCode', 'CLUSTER');
        $organizer->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($organizer, '2.16.840.1.113883.10.20.22.4.66', '2014-06-09');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $organizer->appendChild($uniqueId);
        }

        // id
        $ext = $this->xpathValue('extension', $item);
        // The constant root is an assigning-authority namespace and the record's
        // own extension is the local identifier, which is the correct II shape.
        // With no extension a root-only II means "this exact identifier", so the
        // shared constant would make every such observation carry the same id,
        // within a document and across installations. Fall back to a generated
        // root instead.
        $id = $this->createElement('id');
        if ($ext !== '') {
            $id->setAttribute('root', '9a6d1bac-17d3-4195-89a4-1121bc809000');
            $id->setAttribute('extension', $ext);
        } else {
            $id->setAttribute('root', $this->generateUuid());
        }
        $organizer->appendChild($id);

        // Code - Self-Care from ICF
        $code = $this->createElement('code');
        $code->setAttribute('code', 'd5');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.254');
        $code->setAttribute('codeSystemName', 'ICF');
        $code->setAttribute('displayName', 'Self-Care');
        $organizer->appendChild($code);

        $this->appendStatusCode($organizer, ActStatus::Completed);

        // Author from global author
        $authorEl = $this->xpath('/CCDA/author')->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($organizer, $authorEl);
        }

        // Observation component
        $this->appendFunctionalStatusObservation($organizer, $item);

        // Self Care Activities (ADL and IADL): a distinct member observation
        // conforming to template 2.16.840.1.113883.10.20.22.4.128.
        $this->appendFunctionalStatusSelfCareObservation($organizer, $item);

        $entry->appendChild($organizer);
        $section->appendChild($entry);
    }

    private function appendFunctionalStatusObservation(DOMElement $organizer, DOMElement $item): void
    {
        $component = $this->createElement('component');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.67', '2014-06-09');

        $ext = $this->xpathValue('extension', $item);
        // The constant root is an assigning-authority namespace and the record's
        // own extension is the local identifier, which is the correct II shape.
        // With no extension a root-only II means "this exact identifier", so the
        // shared constant would make every such observation carry the same id,
        // within a document and across installations. Fall back to a generated
        // root instead.
        $id = $this->createElement('id');
        if ($ext !== '') {
            $id->setAttribute('root', '9a6d1bac-17d3-4195-89a4-1121bc8090ab');
            $id->setAttribute('extension', $ext);
        } else {
            $id->setAttribute('root', $this->generateUuid());
        }
        $obs->appendChild($id);

        // Code
        $obs->appendChild($this->createLoincCode('54522-8', 'Functional status'));
        $this->appendStatusCode($obs, ActStatus::Completed);

        $date = $this->xpathValue('date', $item);
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $date);
        $obs->appendChild($effectiveTime);

        // Value
        $itemCode = $this->xpathValue('code', $item);
        $codeText = $this->xpathValue('code_text', $item);
        $codeType = $this->xpathValue('code_type', $item);

        if ($itemCode !== '' || ($codeText !== '' && $codeText !== 'NULL')) {
            $value = $this->output->createElement('value');
            $this->setXsiType($value, 'CD');
            if ($itemCode !== '') {
                $value->setAttribute('code', $this->cleanCode($itemCode));
            }
            if ($codeText !== '' && $codeText !== 'NULL') {
                $value->setAttribute('displayName', $codeText);
            }
            $codeSystemName = $codeType !== '' ? $codeType : 'SNOMED CT';
            if ($codeSystemName === 'SNOMED-CT') {
                $codeSystemName = 'SNOMED CT';
            }
            $value->setAttribute('codeSystemName', $codeSystemName);
            if ($codeSystemName === 'SNOMED CT') {
                $value->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
            }
            $obs->appendChild($value);
        }

        // Author
        $authorEl = $this->xpath('/CCDA/author')->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $component->appendChild($obs);
        $organizer->appendChild($component);
    }

    private function appendFunctionalStatusSelfCareObservation(DOMElement $organizer, DOMElement $item): void
    {
        $component = $this->createElement('component');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.128');

        $ext = $this->xpathValue('extension', $item);
        // The constant root is an assigning-authority namespace and the record's
        // own extension is the local identifier, which is the correct II shape.
        // With no extension a root-only II means "this exact identifier", so the
        // shared constant would make every such observation carry the same id,
        // within a document and across installations. Fall back to a generated
        // root instead.
        $id = $this->createElement('id');
        if ($ext !== '') {
            $id->setAttribute('root', '9a6d1bac-17d3-4195-89a4-1121bc8090ab');
            $id->setAttribute('extension', $ext);
        } else {
            $id->setAttribute('root', $this->generateUuid());
        }
        $obs->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('nullFlavor', 'NA');
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $date = $this->xpathValue('date', $item);
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $date);
        $obs->appendChild($effectiveTime);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        // The organizer template requires this observation, and the observation
        // template requires a value, but OpenEMR records no level of self care.
        $value->setAttribute('nullFlavor', 'NI');
        $obs->appendChild($value);

        $authorEl = $this->xpath('/CCDA/author')->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $component->appendChild($obs);
        $organizer->appendChild($component);
    }

    private function renderClinicalNoteSections(DOMElement $structuredBody): void
    {
        // Map of clinical_notes_type to section metadata
        $noteTypes = [
            'history_physical' => [
                'displayName' => 'History and Physical Note',
                'title' => 'History and Physical Notes',
            ],
            'progress_note' => [
                'displayName' => 'Progress Note',
                'title' => 'Progress Notes',
            ],
            'procedure_note' => [
                'displayName' => 'Procedure Note',
                'title' => 'Procedure Notes',
            ],
            'nurse_note' => [
                'displayName' => 'Nurse Notes',
                'title' => 'Nurse Notes',
            ],
            'general_note' => [
                'displayName' => 'General Note',
                'title' => 'General Notes',
            ],
            'consultation_note' => [
                'displayName' => 'Consultation Note',
                'title' => 'Consultation Notes',
            ],
            'discharge_summary' => [
                'displayName' => 'Discharge Summary',
                'title' => 'Discharge Summary',
            ],
            'laboratory_report_narrative' => [
                'displayName' => 'Laboratory Report Narrative',
                'title' => 'Laboratory Report Narrative',
            ],
            'imaging_narrative' => [
                'displayName' => 'Imaging Narrative',
                'title' => 'Imaging Narrative',
            ],
            'pathology_report_narrative' => [
                'displayName' => 'Pathology Report Narrative',
                'title' => 'Pathology Report Narrative',
            ],
        ];

        // Group notes by type
        $notesByType = $this->groupClinicalNotesByType();

        // Render each section that has notes
        foreach ($noteTypes as $type => $metadata) {
            if (array_key_exists($type, $notesByType) && count($notesByType[$type]) > 0) {
                $this->renderClinicalNoteSection(
                    $structuredBody,
                    $notesByType[$type],
                    $metadata['displayName'],
                    $metadata['title']
                );
            }
        }
    }

    /**
     * @return array<string, list<DOMElement>>
     */
    private function groupClinicalNotesByType(): array
    {
        $notesByType = [];
        $clinicalNotes = $this->xpath('/CCDA/clinical_notes/*');

        foreach ($clinicalNotes as $note) {
            $type = $this->xpathValue('clinical_notes_type', $note);
            // Skip evaluation_note as it's handled by Assessment section
            if ($type === '' || $type === 'evaluation_note') {
                continue;
            }
            if (!array_key_exists($type, $notesByType)) {
                $notesByType[$type] = [];
            }
            $notesByType[$type][] = $note;
        }

        return $notesByType;
    }

    /**
     * @param list<DOMElement> $notes
     */
    private function renderClinicalNoteSection(
        DOMElement $structuredBody,
        array $notes,
        string $displayName,
        string $title
    ): void {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.65', '2016-11-01');

        // II/@root must be an OID or a UUID. The literal inherited from node
        // (sectionLevel2.js, "16C8G888-10D9-23E6-H141-0080055B0002") contains G
        // and H, which are not hex digits, so it is neither. It was also a
        // constant with no extension, and this renderer runs once per clinical
        // note type, so a document with two note sections carried the same id on
        // both. The note's display name is the local identifier - deterministic,
        // so the same input always produces the same document.
        $id = $this->createElement('id');
        $id->setAttribute('root', '16c8f888-10d9-43e6-a141-0080055b0002');
        $id->setAttribute('extension', $displayName);
        $section->appendChild($id);

        $code = $this->createElement('code');
        $code->setAttribute('code', '34117-2');
        $code->setAttribute('displayName', $displayName);
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', 'LOINC');
        $section->appendChild($code);

        $section->appendChild($this->createElement('title', $title));

        // Narrative table (document-unique reference ids across all note sections)
        $startIndex = $this->clinicalNoteRefCounter + 1;
        $this->appendClinicalNoteNarrative($section, $notes, $startIndex);

        // Entries
        $refIndex = $startIndex;
        foreach ($notes as $note) {
            $this->appendClinicalNoteEntry($section, $note, $refIndex);
            $refIndex++;
        }
        $this->clinicalNoteRefCounter += count($notes);

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    /**
     * @param list<DOMElement> $notes
     */
    private function appendClinicalNoteNarrative(DOMElement $section, array $notes, int $startIndex = 1): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Summary', 'Author', 'Date']);

        $refIndex = $startIndex;
        foreach ($notes as $note) {
            $description = $this->xpathValue('description', $note);
            $authorFname = $this->xpathValue('author/fname', $note);
            $authorLname = $this->xpathValue('author/lname', $note);
            $authorName = trim($authorFname . ' ' . $authorLname);
            $date = $this->xpathValue('date', $note);

            $this->appendTableRow($table, [
                $description,
                $authorName,
                $this->formatDateForDisplay($date),
            ], 'note' . $refIndex);
            $refIndex++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendClinicalNoteEntry(DOMElement $section, DOMElement $note, int $refIndex): void
    {
        $entry = $this->createElement('entry');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.202', '2016-11-01');

        // Code with translation
        $code = $this->createElement('code');
        $code->setAttribute('code', '34109-9');
        $code->setAttribute('displayName', 'Note');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $code->setAttribute('codeSystemName', 'LOINC');

        $noteCode = $this->xpathValue('code', $note);
        $codeText = $this->xpathValue('code_text', $note);
        if ($noteCode !== '' || $codeText !== '') {
            $translation = $this->createElement('translation');
            if ($noteCode !== '') {
                $translation->setAttribute('code', $this->cleanCode($noteCode));
            }
            if ($codeText !== '') {
                $translation->setAttribute('displayName', $codeText);
            }
            $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
            $translation->setAttribute('codeSystemName', 'LOINC');
            $code->appendChild($translation);
        }
        $act->appendChild($code);

        // Text reference
        $text = $this->createElement('text');
        $reference = $this->createElement('reference');
        $reference->setAttribute('value', '#note' . $refIndex);
        $text->appendChild($reference);
        $act->appendChild($text);

        // Status
        $this->appendStatusCode($act, ActStatus::Completed);

        // Effective time
        $date = $this->xpathValue('date', $note);
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $act->appendChild($effectiveTime);
        }

        // Author
        $authorEl = $this->xpath('author', $note)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($act, $authorEl);
        }

        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function renderMentalStatusSection(DOMElement $structuredBody): void
    {
        $mentalStatus = $this->xpath('/CCDA/mental_status/item');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($mentalStatus->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.56', '2015-08-01');

        $section->appendChild($this->createLoincCode('10190-7', 'Mental Status'));
        $section->appendChild($this->createElement('title', 'Mental Status'));

        if ($mentalStatus->length === 0) {
            $section->appendChild($this->createElement('text', 'Mental Status Not Available'));
        } else {
            // Text from first item's description/note
            $firstItem = $mentalStatus->item(0);
            $note = '';
            if ($firstItem instanceof DOMElement) {
                $note = trim($this->xpathValue('description', $firstItem));
            }
            $section->appendChild($this->createElement('text', $note !== '' ? $note : 'Mental Status'));

            foreach ($mentalStatus as $item) {
                $this->appendMentalStatusEntry($section, $item);
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    private function appendMentalStatusEntry(DOMElement $section, DOMElement $item): void
    {
        $entry = $this->createElement('entry');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.74', '2015-08-01');

        // Always root-only until now, so every Mental Status Observation in every
        // document carried the same id. Use the record's extension under the
        // namespace root when present, otherwise a generated root.
        $mentalStatusExt = $this->xpathValue('extension', $item);
        $id = $this->createElement('id');
        if ($mentalStatusExt !== '') {
            $id->setAttribute('root', '9a6d1bac-17d3-4195-89a4-1121bc809ccc');
            $id->setAttribute('extension', $mentalStatusExt);
        } else {
            $id->setAttribute('root', $this->generateUuid());
        }
        $obs->appendChild($id);

        // Code - Cognitive function with LOINC translation
        $code = $this->createElement('code');
        $code->setAttribute('code', '373930000');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $code->setAttribute('displayName', 'Cognitive function');
        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '75275-8');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $translation->setAttribute('displayName', 'Cognitive function');
        $code->appendChild($translation);
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $date = $this->xpathValue('date', $item);
        $effectiveTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $date);
        $effectiveTime->appendChild($low);
        $obs->appendChild($effectiveTime);

        // Value
        $itemCode = $this->xpathValue('code', $item);
        $codeText = $this->xpathValue('code_text', $item);
        $codeType = $this->xpathValue('code_type', $item);

        if ($itemCode !== '' || ($codeText !== '' && $codeText !== 'NULL')) {
            $value = $this->output->createElement('value');
            $this->setXsiType($value, 'CD');
            if ($itemCode !== '') {
                $value->setAttribute('code', $this->cleanCode($itemCode));
            }
            if ($codeText !== '' && $codeText !== 'NULL') {
                $value->setAttribute('displayName', $codeText);
            }
            if ($codeType !== '') {
                $value->setAttribute('codeSystemName', $codeType);
            }
            $obs->appendChild($value);
        }

        // Author
        $authorEl = $this->xpath('/CCDA/author')->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function renderPlanOfCareSection(DOMElement $structuredBody): void
    {
        $planOfCare = $this->xpath('/CCDA/planofcare/item');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($planOfCare->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.10', '2014-06-09');

        $section->appendChild($this->createLoincCode('18776-5', 'Treatment Plan'));
        $section->appendChild($this->createElement('title', 'Treatment Plan'));

        if ($planOfCare->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendPlanOfCareNarrative($section, $planOfCare);
            foreach ($planOfCare as $item) {
                $this->appendPlanOfCareEntry($section, $item);
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $items
     */
    private function appendPlanOfCareNarrative(DOMElement $section, \DOMNodeList $items): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Plan', 'Date']);

        foreach ($items as $item) {
            $description = $this->xpathValue('description', $item);
            $date = $this->xpathValue('date', $item);
            $proposedDate = $this->xpathValue('proposed_date', $item);
            $displayDate = $proposedDate !== '' ? $proposedDate : $date;

            $this->appendTableRow($table, [$description, $this->formatDateForDisplay($displayDate)]);
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendPlanOfCareEntry(DOMElement $section, DOMElement $item): void
    {
        $carePlanType = $this->xpathValue('care_plan_type', $item);
        $codeType = $this->xpathValue('code_type', $item);

        // Normalize RXCUI to RXNORM
        if ($codeType === 'RXCUI') {
            $codeType = 'RXNORM';
        }

        // Determine entry type based on care_plan_type and code_type
        $entryType = match ($carePlanType) {
            'plan_of_care' => 'observation',
            'test_or_order' => 'observation',
            'procedure' => 'procedure',
            'planned_procedure' => 'planned_procedure',
            'appointments' => 'encounter',
            'instructions' => 'instructions',
            'referral' => '', // Excluded
            default => 'observation',
        };

        // RXNORM codes use substanceAdministration
        if ($codeType === 'RXNORM') {
            $entryType = 'substanceAdministration';
        }

        if ($entryType === '') {
            return;
        }

        // Determine moodCode for observations
        $moodCode = match ($carePlanType) {
            'test_or_order' => 'RQO',
            default => 'INT',
        };

        $entry = $this->createElement('entry');
        if ($entryType === 'observation') {
            $entry->setAttribute('typeCode', 'DRIV');
        }

        match ($entryType) {
            'observation' => $this->appendPlanOfCareObservation($entry, $item, $moodCode),
            'procedure' => $this->appendPlanOfCareProcedure($entry, $item, false),
            'planned_procedure' => $this->appendPlanOfCareProcedure($entry, $item, true),
            'encounter' => $this->appendPlanOfCareEncounter($entry, $item),
            'substanceAdministration' => $this->appendPlanOfCareSubstanceAdministration($entry, $item),
            'instructions' => $this->appendPlanOfCareInstructions($entry, $item),
        };

        $section->appendChild($entry);
    }

    private function appendPlanOfCareObservation(DOMElement $entry, DOMElement $item, string $moodCode): void
    {
        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', $moodCode);

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.44');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($obs, $shaExt, $ext);

        // Code (plan)
        $code = $this->createElement('code');
        $planCode = $this->xpathValue('code', $item);
        $planText = $this->xpathValue('code_text', $item);
        $planCodeType = $this->xpathValue('code_type', $item);
        if ($planCode !== '') {
            $code->setAttribute('code', $this->cleanCode($planCode));
        }
        if ($planText !== '') {
            $code->setAttribute('displayName', $planText);
        }
        $this->setCodeSystemAttributes($code, $planCodeType !== '' ? $planCodeType : 'SNOMED CT');
        $obs->appendChild($code);

        // Status
        $this->appendStatusCode($obs, ActStatus::Active);

        // Effective time
        $date = $this->xpathValue('proposed_date', $item);
        if ($date === '') {
            $date = $this->xpathValue('date', $item);
        }
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $obs->appendChild($effectiveTime);
        }

        // Value (plan name as ST)
        $description = $this->xpathValue('description', $item);
        if ($description !== '') {
            $value = $this->output->createElement('value');
            $this->setXsiType($value, 'ST');
            $value->appendChild($this->output->createTextNode($description));
            $obs->appendChild($value);
        }

        // Author
        $authorEl = $this->xpath('author', $item)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $entry->appendChild($obs);
    }

    private function appendPlanOfCareProcedure(DOMElement $entry, DOMElement $item, bool $isPlanned): void
    {
        $proc = $this->createElement('procedure');
        $proc->setAttribute('classCode', 'PROC');
        $proc->setAttribute('moodCode', 'RQO');

        $this->appendTemplateId($proc, '2.16.840.1.113883.10.20.22.4.41');
        if ($isPlanned) {
            $this->appendTemplateId($proc, '2.16.840.1.113883.10.20.22.4.41', '2014-06-09');
            $this->appendTemplateId($proc, '2.16.840.1.113883.10.20.22.4.41', '2022-06-01');
        }

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($proc, $shaExt, $ext);

        // Code
        $code = $this->createElement('code');
        $planCode = $this->xpathValue('code', $item);
        $planText = $this->xpathValue('code_text', $item);
        $planCodeType = $this->xpathValue('code_type', $item);
        if ($planCode !== '') {
            $code->setAttribute('code', $this->cleanCode($planCode));
        }
        if ($planText !== '') {
            $code->setAttribute('displayName', $planText);
        }
        $this->setCodeSystemAttributes($code, $planCodeType !== '' ? $planCodeType : 'SNOMED CT');
        $proc->appendChild($code);

        // Status
        $this->appendStatusCode($proc, ActStatus::Active);

        // Effective time
        $date = $this->xpathValue('proposed_date', $item);
        if ($date === '') {
            $date = $this->xpathValue('date', $item);
        }
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $proc->appendChild($effectiveTime);
        }

        // Author
        $authorEl = $this->xpath('author', $item)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($proc, $authorEl);
        }

        $entry->appendChild($proc);
    }

    private function appendPlanOfCareEncounter(DOMElement $entry, DOMElement $item): void
    {
        $enc = $this->createElement('encounter');
        $enc->setAttribute('classCode', 'ENC');
        $enc->setAttribute('moodCode', 'INT');

        $this->appendTemplateId($enc, '2.16.840.1.113883.10.20.22.4.40');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($enc, $shaExt, $ext);

        // Code
        $code = $this->createElement('code');
        $planCode = $this->xpathValue('code', $item);
        $planText = $this->xpathValue('code_text', $item);
        $planCodeType = $this->xpathValue('code_type', $item);
        if ($planCode !== '') {
            $code->setAttribute('code', $this->cleanCode($planCode));
        }
        if ($planText !== '') {
            $code->setAttribute('displayName', $planText);
        }
        $this->setCodeSystemAttributes($code, $planCodeType !== '' ? $planCodeType : 'SNOMED CT');
        $enc->appendChild($code);

        // Status
        $this->appendStatusCode($enc, ActStatus::Active);

        // Effective time
        $date = $this->xpathValue('proposed_date', $item);
        if ($date === '') {
            $date = $this->xpathValue('date', $item);
        }
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $enc->appendChild($effectiveTime);
        }

        $entry->appendChild($enc);
    }

    private function appendPlanOfCareSubstanceAdministration(DOMElement $entry, DOMElement $item): void
    {
        $subAdmin = $this->createElement('substanceAdministration');
        $subAdmin->setAttribute('classCode', 'SBADM');
        $subAdmin->setAttribute('moodCode', 'RQO');

        $this->appendVersionedTemplateId($subAdmin, '2.16.840.1.113883.10.20.22.4.42', '2014-06-09');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($subAdmin, $shaExt, $ext);

        // Text (description/name)
        $description = $this->xpathValue('description', $item);
        if ($description !== '') {
            $text = $this->createElement('text', $description);
            $subAdmin->appendChild($text);
        }

        // Status
        $this->appendStatusCode($subAdmin, ActStatus::Active);

        // Effective time
        $date = $this->xpathValue('proposed_date', $item);
        if ($date === '') {
            $date = $this->xpathValue('date', $item);
        }
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $this->setDateAttribute($effectiveTime, $date);
            $subAdmin->appendChild($effectiveTime);
        }

        // Consumable with medication information
        $consumable = $this->createElement('consumable');
        $manuProd = $this->createElement('manufacturedProduct');
        $manuProd->setAttribute('classCode', 'MANU');

        $this->appendVersionedTemplateId($manuProd, '2.16.840.1.113883.10.20.22.4.23', '2014-06-09');

        $manuMaterial = $this->createElement('manufacturedMaterial');
        $code = $this->createElement('code');
        $planCode = $this->xpathValue('code', $item);
        $planText = $this->xpathValue('code_text', $item);
        if ($planCode !== '') {
            $code->setAttribute('code', $this->cleanCode($planCode));
        }
        if ($planText !== '') {
            $code->setAttribute('displayName', $planText);
        }
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.88');
        $code->setAttribute('codeSystemName', 'RXNORM');
        $manuMaterial->appendChild($code);
        $manuProd->appendChild($manuMaterial);
        $consumable->appendChild($manuProd);
        $subAdmin->appendChild($consumable);

        $entry->appendChild($subAdmin);
    }

    private function appendPlanOfCareInstructions(DOMElement $entry, DOMElement $item): void
    {
        $inst = $this->createElement('instructions');
        $inst->setAttribute('classCode', 'ACT');
        $inst->setAttribute('moodCode', 'INT');

        $this->appendTemplateId($inst, '2.16.840.1.113883.10.20.22.4.20');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $item);
        $ext = $this->xpathValue('extension', $item);
        $this->appendIds($inst, $shaExt, $ext);

        // Code
        $code = $this->createElement('code');
        $planCode = $this->xpathValue('code', $item);
        $planText = $this->xpathValue('code_text', $item);
        $planCodeType = $this->xpathValue('code_type', $item);
        if ($planCode !== '') {
            $code->setAttribute('code', $this->cleanCode($planCode));
        }
        if ($planText !== '') {
            $code->setAttribute('displayName', $planText);
        }
        $this->setCodeSystemAttributes($code, $planCodeType !== '' ? $planCodeType : 'SNOMED CT');
        $inst->appendChild($code);

        // Status
        $this->appendStatusCode($inst, ActStatus::Active);

        $entry->appendChild($inst);
    }

    private function appendIds(DOMElement $parent, string $shaExt, string $ext): void
    {
        // UniqueId
        if ($shaExt !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $shaExt);
            $parent->appendChild($uniqueId);
        }

        // Extension ID
        if ($ext !== '') {
            $id = $this->createElement('id');
            $id->setAttribute('root', '9a6d1bac-17d3-4195-89a4-1121bc8090ab');
            $id->setAttribute('extension', $ext);
            $parent->appendChild($id);
        }
    }

    private function renderGoalsSection(DOMElement $structuredBody): void
    {
        $goals = $this->xpath('/CCDA/goals/item');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($goals->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        // Node emits only the unversioned Goal Section templateId; the IG's
        // versioned (2015-08-01) templateId is absent from certified output.
        // Match node here and treat the missing version as a spec-variation
        // follow-up rather than diverging.
        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.60');

        $section->appendChild($this->createLoincCode('61146-7', 'Goals'));
        $section->appendChild($this->createElement('title', 'Goals'));

        if ($goals->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendGoalsNarrative($section, $goals);
            foreach ($goals as $goal) {
                $this->appendGoalEntry($section, $goal);
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $goals
     */
    private function appendGoalsNarrative(DOMElement $section, \DOMNodeList $goals): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Goal', 'Date']);

        $index = 1;
        foreach ($goals as $goal) {
            $description = $this->xpathValue('description', $goal);
            $codeText = $this->xpathValue('code_text', $goal);
            $date = $this->xpathValue('date', $goal);

            $displayText = $description !== '' ? $description : ($codeText !== '' && $codeText !== 'NULL' ? $codeText : '');
            $this->appendTableRow($table, [$displayText, $date], 'goal' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendGoalEntry(DOMElement $section, DOMElement $goal): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'GOL');

        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.121');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.121', '2022-06-01');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        // Regular id
        $shaExt = $this->xpathValue('sha_extension', $goal);
        $ext = $this->xpathValue('extension', $goal);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt !== '' ? $shaExt : 'NI');
        $id->setAttribute('extension', $ext);
        $obs->appendChild($id);

        // Code
        $goalCode = $this->xpathValue('code', $goal);
        $codeText = $this->xpathValue('code_text', $goal);
        $codeType = $this->xpathValue('code_type', $goal);
        $code = $this->createElement('code');
        if ($goalCode !== '') {
            $code->setAttribute('code', $this->cleanCode($goalCode));
            if ($codeText !== '' && $codeText !== 'NULL') {
                $code->setAttribute('displayName', $codeText);
            }
            if ($codeType !== '') {
                // The internal XML carries the code system by name (code_type,
                // e.g. "LOINC") with no OID. Node resolves the OID from that name
                // via translate.js code_system = css.findFromName(...); without it
                // the CD is emitted with a codeSystemName and no codeSystem, which
                // fails the scenario code-system comparison.
                $system = $this->mapCodeTypeToSystem($codeType);
                $code->setAttribute('codeSystem', $system['oid']);
                $code->setAttribute('codeSystemName', $system['name']);
            }
        } else {
            $code->setAttribute('nullFlavor', 'UNK');
        }
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Active);

        $date = $this->xpathValue('date', $goal);
        $effectiveTime = $this->createElement('effectiveTime');
        $this->setDateAttribute($effectiveTime, $date);
        $obs->appendChild($effectiveTime);

        // Value - ST or CD based on sdoh_code presence
        $sdohCode = $this->xpathValue('sdoh_code', $goal);
        $value = $this->output->createElement('value');
        if ($sdohCode !== '') {
            $this->setXsiType($value, 'CD');
            $value->setAttribute('code', $sdohCode);
            $sdohCodeSystem = $this->xpathValue('sdoh_code_system', $goal);
            if ($sdohCodeSystem !== '') {
                $value->setAttribute('codeSystem', $sdohCodeSystem);
            }
            $sdohCodeType = $this->xpathValue('sdoh_code_type', $goal);
            if ($sdohCodeType !== '') {
                $value->setAttribute('codeSystemName', $sdohCodeType);
            }
            $sdohCodeText = $this->xpathValue('sdoh_code_text', $goal);
            if ($sdohCodeText !== '') {
                $value->setAttribute('displayName', $sdohCodeText);
            }
        } else {
            $this->setXsiType($value, 'ST');
            $description = $this->xpathValue('description', $goal);
            if ($description !== '') {
                $value->nodeValue = $description;
            }
        }
        $obs->appendChild($value);

        $authorEl = $this->xpath('author', $goal)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function renderHealthConcernsSection(DOMElement $structuredBody): void
    {
        $concerns = $this->xpath('/CCDA/health_concerns/concern');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($concerns->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.58', '2015-08-01');

        $section->appendChild($this->createLoincCode('75310-3', 'Health Concerns Document'));
        $section->appendChild($this->createElement('title', 'Health Concerns Document'));

        if ($concerns->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendHealthConcernsNarrative($section, $concerns);
            foreach ($concerns as $concern) {
                $this->appendHealthConcernEntry($section, $concern);
            }
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $concerns
     */
    private function appendHealthConcernsNarrative(DOMElement $section, \DOMNodeList $concerns): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Concern', 'Date']);

        $index = 1;
        foreach ($concerns as $concern) {
            $concernText = $this->xpathValue('text', $concern);
            $codeText = $this->xpathValue('code_text', $concern);
            $date = $this->xpathValue('date', $concern);

            $displayText = $concernText !== '' ? $concernText : $codeText;
            $this->appendTableRow($table, [$displayText, $date], 'concern' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendHealthConcernEntry(DOMElement $section, DOMElement $concern): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $act = $this->createElement('act');
        $act->setAttribute('classCode', 'ACT');
        $act->setAttribute('moodCode', 'EVN');

        // Health Concern Act template IDs
        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.132');
        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.132', '2015-08-01');
        $this->appendTemplateId($act, '2.16.840.1.113883.10.20.22.4.132', '2022-06-01');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $act->appendChild($uniqueId);
        }

        // Regular id
        $shaExt = $this->xpathValue('sha_extension', $concern);
        $ext = $this->xpathValue('extension', $concern);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt !== '' ? $shaExt : 'NI');
        $id->setAttribute('extension', $ext);
        $act->appendChild($id);

        $act->appendChild($this->createLoincCode('75310-3', 'Health Concern'));

        $this->appendStatusCode($act, ActStatus::Active);

        $date = $this->xpathValue('date', $concern);
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $low = $this->createElement('low');
            $this->setDateAttribute($low, $date);
            $effectiveTime->appendChild($low);
            $act->appendChild($effectiveTime);
        }

        $authorEl = $this->xpath('author', $concern)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($act, $authorEl);
        }

        // Nested Problem Observation
        $this->appendHealthConcernObservation($act, $concern);

        $entry->appendChild($act);
        $section->appendChild($entry);
    }

    private function appendHealthConcernObservation(DOMElement $act, DOMElement $concern): void
    {
        $entryRel = $this->createElement('entryRelationship');
        $entryRel->setAttribute('typeCode', 'REFR');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        // Problem Observation V3 template IDs
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.4');
        $this->appendTemplateId($obs, '2.16.840.1.113883.10.20.22.4.4', '2015-08-01');

        // uniqueId
        $facilityOid = $this->xpathValue('/CCDA/encounter_provider/facility_oid');
        if ($facilityOid !== '') {
            $uniqueId = $this->createElement('id');
            $uniqueId->setAttribute('root', $facilityOid);
            $uniqueId->setAttribute('extension', $this->generateUuid());
            $obs->appendChild($uniqueId);
        }

        // id
        $shaExt = $this->xpathValue('sha_extension', $concern);
        $ext = $this->xpathValue('extension', $concern);
        $id = $this->createElement('id');
        $id->setAttribute('root', $shaExt !== '' ? $shaExt : 'NI');
        $id->setAttribute('extension', $ext . '-obs');
        $obs->appendChild($id);

        // code - Clinical finding with LOINC translation
        $code = $this->createElement('code');
        $code->setAttribute('code', '404684003');
        $code->setAttribute('displayName', 'Clinical finding (finding)');
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.96');
        $code->setAttribute('codeSystemName', 'SNOMED CT');
        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '75321-0');
        $translation->setAttribute('displayName', 'Clinical Finding');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $code->appendChild($translation);
        $obs->appendChild($code);

        $this->appendStatusCode($obs, ActStatus::Completed);

        $date = $this->xpathValue('date', $concern);
        if ($date !== '') {
            $effectiveTime = $this->createElement('effectiveTime');
            $low = $this->createElement('low');
            $this->setDateAttribute($low, $date);
            $effectiveTime->appendChild($low);
            $obs->appendChild($effectiveTime);
        }

        // value - CD type with concern code
        $concernCode = $this->xpathValue('code', $concern);
        $codeText = $this->xpathValue('code_text', $concern);
        $codeType = $this->xpathValue('code_type', $concern);

        // Value - CD type with concern code, or nullFlavor if no code
        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        if ($concernCode !== '') {
            $value->setAttribute('code', $this->cleanCode($concernCode));
            if ($codeText !== '') {
                $value->setAttribute('displayName', $codeText);
            }
            // Determine code system
            $codeSystem = match (strtoupper(str_replace(' ', '', $codeType))) {
                'SNOMEDCT', 'SNOMED-CT', 'SNOMED' => '2.16.840.1.113883.6.96',
                'LOINC' => '2.16.840.1.113883.6.1',
                'ICD10' => '2.16.840.1.113883.6.90',
                default => '',
            };
            if ($codeSystem !== '') {
                $value->setAttribute('codeSystem', $codeSystem);
            }
            $codeSystemName = match (strtoupper(str_replace(' ', '', $codeType))) {
                'SNOMEDCT', 'SNOMED-CT', 'SNOMED' => 'SNOMED CT',
                'ICD10' => 'ICD-10-CM',
                default => $codeType,
            };
            if ($codeSystemName !== '') {
                $value->setAttribute('codeSystemName', $codeSystemName);
            }
        } else {
            $value->setAttribute('nullFlavor', 'UNK');
        }
        $obs->appendChild($value);

        $authorEl = $this->xpath('author', $concern)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        $entryRel->appendChild($obs);
        $act->appendChild($entryRel);
    }

    private function renderAdvanceDirectivesSection(DOMElement $structuredBody): void
    {
        $directives = $this->xpath('/CCDA/advance_directives/directive');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($directives->length === 0) {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '2.16.840.1.113883.10.20.22.2.21.1', '2015-08-01');

        $section->appendChild($this->createLoincCode('42348-3', 'Advance Directives'));
        $section->appendChild($this->createElement('title', 'Advance Directives'));

        if ($directives->length === 0) {
            $section->appendChild($this->createElement('text', 'Not Available'));
        } else {
            $this->appendAdvanceDirectivesNarrative($section, $directives);
            foreach ($directives as $directive) {
                $this->appendAdvanceDirectiveEntry($section, $directive);
            }
        }

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    /**
     * @param \DOMNodeList<\DOMElement> $directives
     */
    private function appendAdvanceDirectivesNarrative(DOMElement $section, \DOMNodeList $directives): void
    {
        $text = $this->createElement('text');
        $table = $this->createNarrativeTable(['Directive', 'Status', 'Effective Date']);

        $index = 1;
        foreach ($directives as $directive) {
            $type = $this->xpathValue('type', $directive);
            $status = $this->xpathValue('status', $directive);
            $effectiveDate = $this->xpathValue('effective_date', $directive);

            $this->appendTableRow($table, [$type, $status, $this->formatDateForDisplay($effectiveDate)], 'directive' . $index);
            $index++;
        }

        $text->appendChild($table);
        $section->appendChild($text);
    }

    private function appendAdvanceDirectiveEntry(DOMElement $section, DOMElement $directive): void
    {
        $entry = $this->createElement('entry');
        $entry->setAttribute('typeCode', 'DRIV');

        $obs = $this->createElement('observation');
        $obs->setAttribute('classCode', 'OBS');
        $obs->setAttribute('moodCode', 'EVN');

        $this->appendVersionedTemplateId($obs, '2.16.840.1.113883.10.20.22.4.48', '2015-08-01');

        // ID
        $shaExt = $this->xpathValue('sha_extension', $directive);
        $ext = $this->xpathValue('extension', $directive);
        $this->appendIds($obs, $shaExt, $ext);

        // Code with translation
        $obsCode = $this->xpathValue('observation/code', $directive);
        $obsCodeSystem = $this->xpathValue('observation/code_system', $directive);
        $obsDisplay = $this->xpathValue('observation/display', $directive);

        $code = $this->createElement('code');
        if ($obsCode !== '') {
            $code->setAttribute('code', $obsCode);
            $code->setAttribute('codeSystem', $obsCodeSystem !== '' ? $obsCodeSystem : '2.16.840.1.113883.6.1');
            $codeSystemName = $obsCodeSystem === '2.16.840.1.113883.6.96' ? 'SNOMED CT' : 'LOINC';
            $code->setAttribute('codeSystemName', $codeSystemName);
            $code->setAttribute('displayName', $obsDisplay);
        } else {
            $code->setAttribute('nullFlavor', 'UNK');
        }

        // Translation
        $translation = $this->createElement('translation');
        $translation->setAttribute('code', '75320-2');
        $translation->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $translation->setAttribute('codeSystemName', 'LOINC');
        $translation->setAttribute('displayName', 'Advance directive');
        $code->appendChild($translation);
        $obs->appendChild($code);

        // Status
        $this->appendStatusCode($obs, ActStatus::Completed);

        // Effective time
        $effectiveDate = $this->xpathValue('observation/effective_date', $directive);
        if ($effectiveDate === '') {
            $effectiveDate = $this->xpathValue('effective_date', $directive);
        }
        $effTime = $this->createElement('effectiveTime');
        $low = $this->createElement('low');
        $this->setDateAttribute($low, $effectiveDate);
        $effTime->appendChild($low);
        $high = $this->createElement('high');
        $high->setAttribute('nullFlavor', 'NA');
        $effTime->appendChild($high);
        $obs->appendChild($effTime);

        // Value
        $valueCode = $this->xpathValue('observation/value_code', $directive);
        $valueCodeSystem = $this->xpathValue('observation/value_code_system', $directive);
        $valueDisplay = $this->xpathValue('observation/value_display', $directive);

        $value = $this->output->createElement('value');
        $this->setXsiType($value, 'CD');
        $value->setAttribute('code', $valueCode !== '' ? $valueCode : '373066001');
        $value->setAttribute('codeSystem', $valueCodeSystem !== '' ? $valueCodeSystem : '2.16.840.1.113883.6.96');
        $valueCodeSystemName = $valueCodeSystem === '2.16.840.1.113883.6.1' ? 'LOINC' : 'SNOMED CT';
        $value->setAttribute('codeSystemName', $valueCodeSystemName);
        $value->setAttribute('displayName', $valueDisplay !== '' ? $valueDisplay : 'Yes (qualifier value)');
        $obs->appendChild($value);

        // Author
        $authorEl = $this->xpath('author', $directive)->item(0);
        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($obs, $authorEl);
        }

        // Participant (custodian)
        $participant = $this->createElement('participant');
        $participant->setAttribute('typeCode', 'CST');
        $participantRole = $this->createElement('participantRole');
        $participantRole->setAttribute('classCode', 'AGNT');

        $addr = $this->createElement('addr');
        $addr->setAttribute('nullFlavor', 'UNK');
        $participantRole->appendChild($addr);

        $telecom = $this->createElement('telecom');
        $telecom->setAttribute('nullFlavor', 'UNK');
        $participantRole->appendChild($telecom);

        $playingEntity = $this->createElement('playingEntity');
        $playingEntity->setAttribute('classCode', 'PSN');
        $name = $this->createElement('name');
        $name->setAttribute('nullFlavor', 'UNK');
        $playingEntity->appendChild($name);
        $participantRole->appendChild($playingEntity);

        $participant->appendChild($participantRole);
        $obs->appendChild($participant);

        // Reference to external document
        $documentRef = $this->xpathValue('document_reference', $directive);
        if ($documentRef !== '') {
            $reference = $this->createElement('reference');
            $reference->setAttribute('typeCode', 'REFR');

            $externalDoc = $this->createElement('externalDocument');
            $externalDoc->setAttribute('classCode', 'DOC');
            $externalDoc->setAttribute('moodCode', 'EVN');

            $docId = $this->createElement('id');
            $docId->setAttribute('root', $documentRef);
            $externalDoc->appendChild($docId);

            $docCode = $this->createElement('code');
            $docCode->setAttribute('nullFlavor', 'UNK');
            $externalDoc->appendChild($docCode);

            $location = $this->xpathValue('location', $directive);
            if ($location !== '') {
                $docText = $this->createElement('text');
                $docText->setAttribute('mediaType', 'text/plain');
                $docRef = $this->createElement('reference');
                $docRef->setAttribute('value', $location);
                $docText->appendChild($docRef);
                $externalDoc->appendChild($docText);
            }

            $reference->appendChild($externalDoc);
            $obs->appendChild($reference);
        }

        $entry->appendChild($obs);
        $section->appendChild($entry);
    }

    private function renderReasonForReferralSection(DOMElement $structuredBody): void
    {
        $reasonText = trim($this->xpathValue('/CCDA/referral_reason/text'));
        $authorEl = $this->xpath('/CCDA/referral_reason/author')->item(0);

        $component = $this->createElement('component');
        $section = $this->createElement('section');

        if ($reasonText === '') {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendVersionedTemplateId($section, '1.3.6.1.4.1.19376.1.5.3.1.3.1', '2014-06-09');

        $section->appendChild($this->createLoincCode('42349-1', 'Reason for Referral'));
        $section->appendChild($this->createElement('title', 'Reason for Referral'));

        if ($reasonText !== '') {
            $section->appendChild($this->createElement('text', $reasonText));
            if ($authorEl instanceof DOMElement) {
                $this->appendEntryAuthor($section, $authorEl);
            }
        } else {
            $section->appendChild($this->createElement('text', 'Not Available'));
        }

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    private function renderAssessmentSection(DOMElement $structuredBody): void
    {
        $assessments = $this->xpath('/CCDA/clinical_notes/evaluation_note');
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        // Use first assessment's description for the section text
        $description = '';
        $authorEl = null;
        if ($assessments->length > 0) {
            $firstAssessment = $assessments->item(0);
            if ($firstAssessment instanceof DOMElement) {
                $description = trim($this->xpathValue('description', $firstAssessment));
                $authorEl = $this->xpath('author', $firstAssessment)->item(0);
            }
        }

        if ($description === '') {
            $section->setAttribute('nullFlavor', 'NI');
        }

        $this->appendTemplateId($section, '2.16.840.1.113883.10.20.22.2.8');

        $section->appendChild($this->createLoincCode('51848-0', 'Assessments'));
        $section->appendChild($this->createElement('title', 'Assessments'));

        if ($description !== '') {
            $section->appendChild($this->createElement('text', $description));
        } else {
            $section->appendChild($this->createElement('text', 'Not Available'));
        }

        if ($authorEl instanceof DOMElement) {
            $this->appendEntryAuthor($section, $authorEl);
        }

        $this->appendSection($structuredBody, $component, $section);
    }

    /**
     * @return DOMNodeList<DOMElement>
     */
    private function xpath(string $query, ?DOMElement $context = null): DOMNodeList
    {
        $result = $this->inputXpath->query($query, $context ?? $this->input->documentElement);
        if ($result === false) {
            throw new \RuntimeException("Invalid XPath query: $query");
        }
        /** @var DOMNodeList<DOMElement> */
        return $result;
    }

    private function xpathValue(string $query, ?DOMElement $context = null): string
    {
        $nodes = $this->xpath($query, $context);
        return $nodes->length > 0 ? trim((string) $nodes->item(0)?->textContent) : '';
    }

    /**
     * The date the document's content was authored.
     *
     * An encounter-scoped document is authored at the encounter it summarises,
     * so /CCDA/patient/encounter names it and the matching entry in
     * /CCDA/encounter_list supplies the date. getPatientdata() populates that
     * element with the requested encounter id, and each list entry carries its
     * own encounter_id.
     *
     * A patient-level document has no single encounter - /CCDA/patient/encounter
     * is empty - and summarises the record as a whole, so the most recent
     * encounter is used. getEncounterHistory() sorts ORDER BY fe.date ascending,
     * so that is the LAST entry; taking the first would stamp every such
     * document with the patient's earliest encounter on record.
     *
     * With no encounters at all the generation time remains the fallback, so a
     * document always carries a provenance time.
     */
    private function resolveDocumentAuthorTime(): string
    {
        $encounters = $this->xpath('/CCDA/encounter_list/encounter');

        $documentEncounterId = $this->xpathValue('/CCDA/patient/encounter');
        if ($documentEncounterId !== '') {
            foreach ($encounters as $encounter) {
                if ($this->xpathValue('encounter_id', $encounter) === $documentEncounterId) {
                    $date = $this->xpathValue('date', $encounter);
                    if ($date !== '') {
                        return $date;
                    }
                    break;
                }
            }
        }

        for ($i = $encounters->length - 1; $i >= 0; $i--) {
            $encounter = $encounters->item($i);
            if (!$encounter instanceof DOMElement) {
                continue;
            }
            $date = $this->xpathValue('date', $encounter);
            if ($date !== '') {
                return $date;
            }
        }

        return $this->xpathValue('/CCDA/created_time_timezone');
    }

    /**
     * An id that is always present: rooted at the facility OID with a generated
     * extension when the facility OID is known, otherwise a bare generated root.
     * Used where the IG makes id SHALL 1..*.
     */
    private function createUniqueId(string $facilityOid): DOMElement
    {
        $id = $this->createElement('id');
        if ($facilityOid !== '') {
            $id->setAttribute('root', $facilityOid);
            $id->setAttribute('extension', $this->generateUuid());
        } else {
            $id->setAttribute('root', $this->generateUuid());
        }
        return $id;
    }

    private function createPersonName(
        string $family,
        string $given,
        string $middle = '',
        ?string $use = null,
        string $prefix = '',
        string $suffix = '',
    ): DOMElement {
        $name = $this->createElement('name');
        if ($use !== null) {
            $name->setAttribute('use', $use);
        }
        if ($family !== '') {
            $name->appendChild($this->createElement('family', $family));
        }
        if ($given !== '') {
            $name->appendChild($this->createElement('given', $given));
        }
        if ($middle !== '') {
            $name->appendChild($this->createElement('given', $middle));
        }
        if ($prefix !== '') {
            $name->appendChild($this->createElement('prefix', $prefix));
        }
        if ($suffix !== '') {
            $name->appendChild($this->createElement('suffix', $suffix));
        }
        return $name;
    }

    /**
     * Populate a coded element (raceCode, ethnicGroupCode, procedure code, ...)
     * with its code/displayName/codeSystem/codeSystemName attributes, or
     * collapse it to nullFlavor="UNK" when no code is available.
     *
     * This mirrors the retired Node service's shared code renderer
     * (oe-blue-button-generate/lib/translate.js `exports.code`,
     * lines 27-65), which is the authoritative behavior the PHP converter
     * replaces: an empty code becomes nullFlavor="UNK", and each remaining
     * attribute is emitted only when its value is non-empty. The cs/CD/st
     * datatypes forbid empty attribute values, so emitting e.g.
     * codeSystemName="" produces C-CDA IG validation failures.
     */
    private function applyCodedOrNullFlavor(
        DOMElement $el,
        string $code,
        string $displayName,
        string $codeSystem,
        string $codeSystemName
    ): void {
        // cleanCode() yields the 'null_flavor' sentinel for blank input; Node
        // treats both that sentinel and an empty string as an unknown code.
        if ($code === '' || $code === 'null_flavor') {
            $el->setAttribute('nullFlavor', 'UNK');
            return;
        }
        $el->setAttribute('code', $code);
        if ($displayName !== '') {
            $el->setAttribute('displayName', $displayName);
        }
        if ($codeSystem !== '') {
            $el->setAttribute('codeSystem', $codeSystem);
        }
        if ($codeSystemName !== '') {
            $el->setAttribute('codeSystemName', $codeSystemName);
        }
    }

    /**
     * Set an xsi:type attribute reusing the xsi prefix declared once on the
     * document root. Using a literal-prefixed attribute (rather than
     * setAttributeNS with the XSI namespace URI) prevents libxml from
     * emitting a redundant xmlns:xsi declaration on every element that
     * carries an xsi:type, which breaks C-CDA IG/Schematron validation.
     */
    private function setXsiType(DOMElement $el, string $type): void
    {
        $el->setAttribute('xsi:type', $type);
    }

    /**
     * C-CDA requires UCUM in a PQ's @unit. A unit UCUM doesn't accept goes in a
     * translation's originalText under nullFlavor="OTH", as in HL7's approved
     * "Results Unit Non-UCUM" example.
     */
    private function setQuantity(DOMElement $el, string $value, string $unit): void
    {
        if (Ucum::instance()->isValid($unit)) {
            $el->setAttribute('value', $value);
            $el->setAttribute('unit', $unit);
            return;
        }
        $el->setAttribute('nullFlavor', 'OTH');
        $translation = $this->createElement('translation');
        $translation->setAttribute('value', $value);
        $translation->setAttribute('nullFlavor', 'OTH');
        $translation->appendChild($this->createElement('originalText', $unit));
        $el->appendChild($translation);
    }

    private function createElement(string $name, ?string $text = null): DOMElement
    {
        $el = $this->output->createElement($name);
        if ($text !== null) {
            $el->textContent = $text;
        }
        return $el;
    }

    private function appendTemplateId(DOMElement $parent, string $root, ?string $extension = null): void
    {
        $el = $this->createElement('templateId');
        $el->setAttribute('root', $root);
        if ($extension !== null) {
            $el->setAttribute('extension', $extension);
        }
        $parent->appendChild($el);
    }

    private function appendVersionedTemplateId(DOMElement $parent, string $root, string $extension): void
    {
        $this->appendTemplateId($parent, $root, $extension);
        $this->appendTemplateId($parent, $root);
    }

    private function appendId(DOMElement $parent, string $root, string $extension = ''): void
    {
        $el = $this->createElement('id');
        $el->setAttribute('root', $root);
        if ($extension !== '') {
            $el->setAttribute('extension', $extension);
        }
        $parent->appendChild($el);
    }

    private function cleanCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return 'null_flavor';
        }
        return (string) preg_replace('/[.#]/', '', $code);
    }

    /**
     * @return array{oid: string, name: string}
     */
    private function mapCodeTypeToSystem(string $codeType): array
    {
        $normalized = strtoupper(trim($codeType));
        $normalized = str_replace([' ', '-'], '', $normalized);

        return match ($normalized) {
            'ICD10CM', 'ICD10' => [
                'oid' => '2.16.840.1.113883.6.90',
                'name' => 'ICD-10-CM',
            ],
            'ICD9CM', 'ICD9' => [
                'oid' => '2.16.840.1.113883.6.103',
                'name' => 'ICD-9-CM',
            ],
            'SNOMEDCT', 'SNOMED' => [
                'oid' => '2.16.840.1.113883.6.96',
                'name' => 'SNOMED CT',
            ],
            'CPT', 'CPT4' => [
                'oid' => '2.16.840.1.113883.6.12',
                'name' => 'CPT-4',
            ],
            'LOINC' => [
                'oid' => '2.16.840.1.113883.6.1',
                'name' => 'LOINC',
            ],
            'RXNORM' => [
                'oid' => '2.16.840.1.113883.6.88',
                'name' => 'RxNorm',
            ],
            'NDC' => [
                'oid' => '2.16.840.1.113883.6.69',
                'name' => 'NDC',
            ],
            'CVX' => [
                'oid' => '2.16.840.1.113883.12.292',
                'name' => 'CVX',
            ],
            default => [
                'oid' => '2.16.840.1.113883.6.96',
                'name' => 'SNOMED CT',
            ],
        };
    }

    private function normalizeCodeForSystem(string $code, string $codeType): string
    {
        $normalized = strtoupper(str_replace([' ', '-'], '', trim($codeType)));

        // ICD codes should have dots removed
        if (in_array($normalized, ['ICD10CM', 'ICD10', 'ICD9CM', 'ICD9'], true)) {
            return str_replace('.', '', $code);
        }

        return $code;
    }

    private function mapRouteCode(string $routeCode): string
    {
        $cleaned = $this->cleanCode($routeCode);
        if ($cleaned === 'null_flavor') {
            return '';
        }

        // Already a valid NCI code (C followed by digits)
        if (preg_match('/^C\d+$/', $cleaned) === 1) {
            return $cleaned;
        }

        // Common route abbreviation to NCI Thesaurus code mapping
        $routeMap = [
            'PO' => 'C38288',
            'ORAL' => 'C38288',
            'IV' => 'C38276',
            'IM' => 'C28161',
            'SC' => 'C38299',
            'SUBCUT' => 'C38299',
            'SQ' => 'C38299',
            'TOP' => 'C38304',
            'TOPICAL' => 'C38304',
            'INH' => 'C38216',
            'NASAL' => 'C38284',
            'OPTH' => 'C38287',
            'OTIC' => 'C38192',
            'RECTAL' => 'C38295',
            'VAGINAL' => 'C38313',
            'SL' => 'C38300',
            'BUCCAL' => 'C38193',
            'TD' => 'C38305',
        ];

        return $routeMap[strtoupper($cleaned)] ?? $cleaned;
    }

    private function getRouteDisplayName(string $routeCode): string
    {
        $displayNames = [
            'C38288' => 'Per Oris',
            'C38276' => 'Intravenous',
            'C28161' => 'Intramuscular',
            'C38299' => 'Subcutaneous',
            'C38304' => 'Topical',
            'C38216' => 'Respiratory (Inhalation)',
            'C38284' => 'Nasal',
            'C38287' => 'Ophthalmic',
            'C38192' => 'Otic',
            'C38295' => 'Rectal',
            'C38313' => 'Vaginal',
            'C38300' => 'Sublingual',
            'C38193' => 'Buccal',
            'C38305' => 'Transdermal',
        ];

        return $displayNames[$routeCode] ?? $routeCode;
    }

    /**
     * Creates a section with standard structure: component > section > templateIds > code > title
     *
     * @param string $templateId The primary template ID (will add both with and without extension)
     * @param string $templateExtension The extension for the primary template ID
     * @param string $loincCode The LOINC code for the section
     * @param string $title The section title and code displayName
     * @return array{DOMElement, DOMElement} [$component, $section]
     */
    private function createSection(
        string $templateId,
        string $templateExtension,
        string $loincCode,
        string $title,
    ): array {
        $component = $this->createElement('component');
        $section = $this->createElement('section');

        $this->appendTemplateId($section, $templateId, $templateExtension);
        $this->appendTemplateId($section, $templateId);

        $section->appendChild($this->createLoincCode($loincCode, $title));
        $section->appendChild($this->createElement('title', $title));

        return [$component, $section];
    }

    /**
     * Finishes a section by appending section to component and component to structuredBody
     */
    private function appendSection(DOMElement $structuredBody, DOMElement $component, DOMElement $section): void
    {
        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    /**
     * Creates a standard entry author block from input author element
     */
    private function appendEntryAuthor(DOMElement $parent, DOMElement $sourceAuthor): void
    {
        $author = $this->createElement('author');
        $author->setAttribute('typeCode', 'AUT');

        $this->appendTemplateId($author, '2.16.840.1.113883.10.20.22.4.119');

        $time = $this->xpathValue('time', $sourceAuthor);
        $timeEl = $this->createElement('time');
        $this->setTimestampAttribute($timeEl, $time);
        $author->appendChild($timeEl);

        $assignedAuthor = $this->createElement('assignedAuthor');

        $authorId = $this->xpathValue('id', $sourceAuthor);
        $authorNpi = $this->xpathValue('npi', $sourceAuthor);
        $id = $this->createElement('id');
        $id->setAttribute('root', $authorNpi !== '' ? '2.16.840.1.113883.4.6' : $authorId);
        if ($authorNpi !== '') {
            $id->setAttribute('extension', $authorNpi);
        }
        $assignedAuthor->appendChild($id);

        // Node guards the author code element with existsWhen propertyNotEmpty
        // ('code') (fieldLevel.js:480-483), omitting it entirely when the type
        // code is unknown rather than emitting empty coded attributes.
        $authorTypeCode = $this->xpathValue('physician_type_code', $sourceAuthor);
        if ($authorTypeCode !== '') {
            $code = $this->createElement('code');
            $this->applyCodedOrNullFlavor(
                $code,
                $authorTypeCode,
                $this->xpathValue('physician_type', $sourceAuthor),
                $this->xpathValue('physician_type_system', $sourceAuthor),
                $this->xpathValue('physician_type_system_name', $sourceAuthor),
            );
            $assignedAuthor->appendChild($code);
        }

        $assignedPerson = $this->createElement('assignedPerson');
        $name = $this->createElement('name');
        $lname = $this->xpathValue('lname', $sourceAuthor);
        $fname = $this->xpathValue('fname', $sourceAuthor);
        if ($lname !== '') {
            $name->appendChild($this->createElement('family', $lname));
        }
        if ($fname !== '') {
            $name->appendChild($this->createElement('given', $fname));
        }
        // Node nullFlavors a nameless author rather than emitting an empty <name/>.
        if ($lname === '' && $fname === '') {
            $name->setAttribute('nullFlavor', 'UNK');
        }
        $assignedPerson->appendChild($name);
        $assignedAuthor->appendChild($assignedPerson);

        $repOrg = $this->createElement('representedOrganization');
        $orgId = $this->createElement('id');
        $facilityOid = $this->xpathValue('facility_oid', $sourceAuthor);
        $facilityNpi = $this->xpathValue('facility_npi', $sourceAuthor);
        $orgId->setAttribute('root', $facilityOid !== '' ? $facilityOid : '2.16.840.1.113883.4.6');
        if ($facilityNpi !== '') {
            $orgId->setAttribute('extension', $facilityNpi);
        }
        $repOrg->appendChild($orgId);
        $facilityName = $this->xpathValue('facility_name', $sourceAuthor);
        if ($facilityName !== '') {
            $repOrg->appendChild($this->createElement('name', $facilityName));
        }
        $assignedAuthor->appendChild($repOrg);

        $author->appendChild($assignedAuthor);
        $parent->appendChild($author);
    }

    /**
     * Creates a standard narrative table for sections
     *
     * @param array<string> $headers Column headers
     * @return DOMElement The table element (caller adds tbody rows)
     */
    private function createNarrativeTable(array $headers): DOMElement
    {
        $table = $this->createElement('table');
        $table->setAttribute('width', '100%');
        $table->setAttribute('border', '1');

        $thead = $this->createElement('thead');
        $headerRow = $this->createElement('tr');
        foreach ($headers as $header) {
            $headerRow->appendChild($this->createElement('th', $header));
        }
        $thead->appendChild($headerRow);
        $table->appendChild($thead);

        return $table;
    }

    /**
     * Adds a tbody row to a narrative table
     *
     * @param array<string> $cells Cell values
     * @param string|null $firstCellId Optional ID attribute for first cell
     */
    private function appendTableRow(DOMElement $table, array $cells, ?string $firstCellId = null): void
    {
        $tbody = $this->createElement('tbody');
        $row = $this->createElement('tr');

        $isFirst = true;
        foreach ($cells as $cellValue) {
            $cell = $this->createElement('td', $cellValue);
            if ($isFirst && $firstCellId !== null) {
                $cell->setAttribute('ID', $firstCellId);
            }
            $row->appendChild($cell);
            $isFirst = false;
        }

        $tbody->appendChild($row);
        $table->appendChild($tbody);
    }

    private function generateUuid(): string
    {
        return Uuid::uuid4()->toString();
    }

    /**
     * Creates a code element with LOINC code system
     */
    private function createLoincCode(string $code, string $displayName): DOMElement
    {
        $codeEl = $this->createElement('code');
        $codeEl->setAttribute('code', $code);
        $codeEl->setAttribute('displayName', $displayName);
        $codeEl->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
        $codeEl->setAttribute('codeSystemName', 'LOINC');
        return $codeEl;
    }

    /**
     * Sets codeSystem and codeSystemName attributes based on code system name
     */
    private function setCodeSystemAttributes(DOMElement $element, string $codeSystemName): void
    {
        $normalizedName = strtolower(str_replace(['-', ' '], '', $codeSystemName));
        $oid = match (true) {
            str_contains($normalizedName, 'snomed') => '2.16.840.1.113883.6.96',
            str_contains($normalizedName, 'loinc') => '2.16.840.1.113883.6.1',
            str_contains($normalizedName, 'rxnorm') || str_contains($normalizedName, 'rxcui') => '2.16.840.1.113883.6.88',
            str_contains($normalizedName, 'icd10') => '2.16.840.1.113883.6.90',
            str_contains($normalizedName, 'icd9') => '2.16.840.1.113883.6.103',
            str_contains($normalizedName, 'cpt') || str_contains($normalizedName, 'cpt4') => '2.16.840.1.113883.6.12',
            str_contains($normalizedName, 'cvx') => '2.16.840.1.113883.12.292',
            default => '2.16.840.1.113883.6.96', // Default to SNOMED CT
        };

        $displayName = match (true) {
            str_contains($normalizedName, 'snomed') => 'SNOMED CT',
            str_contains($normalizedName, 'loinc') => 'LOINC',
            str_contains($normalizedName, 'rxnorm') || str_contains($normalizedName, 'rxcui') => 'RXNORM',
            str_contains($normalizedName, 'icd10') => 'ICD-10-CM',
            str_contains($normalizedName, 'icd9') => 'ICD-9-CM',
            str_contains($normalizedName, 'cpt') || str_contains($normalizedName, 'cpt4') => 'CPT4',
            str_contains($normalizedName, 'cvx') => 'CVX',
            default => 'SNOMED CT',
        };

        $element->setAttribute('codeSystem', $oid);
        $element->setAttribute('codeSystemName', $displayName);
    }

    /**
     * Format date for display in narrative tables (Y-m-d format)
     */
    private function formatDateForDisplay(string $input): string
    {
        if ($input === '') {
            return '';
        }

        $datetime = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $input);
        if ($datetime === false) {
            $datetime = \DateTimeImmutable::createFromFormat('Y-m-d', $input);
        }
        if ($datetime === false) {
            return $input;
        }
        return $datetime->format('Y-m-d');
    }

    /**
     * Appends a statusCode element to the parent
     */
    private function appendStatusCode(DOMElement $parent, ActStatus $status = ActStatus::Completed): void
    {
        $statusCode = $this->createElement('statusCode');
        $statusCode->setAttribute('code', $status->value);
        $parent->appendChild($statusCode);
    }
}
