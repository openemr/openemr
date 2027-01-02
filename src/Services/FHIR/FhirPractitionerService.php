<?php

namespace OpenEMR\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitioner;
use OpenEMR\FHIR\R4\FHIRElement\FHIRHumanName;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIdentifier;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\FHIR\Traits\VersionedProfileTrait;
use OpenEMR\Services\PractitionerService;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class FhirPractitionerService extends FhirServiceBase implements IFhirExportableResourceService, IResourceUSCIGProfileService, INonPatientCompartmentResourceService
{
    use FhirServiceBaseEmptyTrait;
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;
    use VersionedProfileTrait;

    const USCGI_PROFILE_URI = 'http://hl7.org/fhir/us/core/StructureDefinition/us-core-practitioner';
    private readonly PractitionerService $practitionerService;

    /**
     * When true, getAll() drops any FHIR search parameter not on
     * {@see UsersRowPatientAllowlist::allowedSearchParams()} and
     * searchForOpenEMRRecords() reduces each returned row to the
     * allowlisted columns. Callers set this via
     * {@see self::setPatientCallerView()} on the route branch that
     * handles patient-scoped requests.
     */
    private bool $patientCallerView = false;

    public function __construct()
    {
        parent::__construct();
        $this->practitionerService = new PractitionerService();
    }

    /**
     * Toggle the patient-caller allowlist. Routes call this with `true`
     * when {@see HttpRestRequest::isPatientRequest()} is set so both
     * the incoming search params and the outgoing row shape are reduced
     * to the columns US Core Practitioner expects.
     */
    public function setPatientCallerView(bool $on): void
    {
        $this->patientCallerView = $on;
    }

    public function isPatientCallerView(): bool
    {
        return $this->patientCallerView;
    }

    /**
     * Returns an array mapping FHIR Practitioner Resource search parameters to OpenEMR Practitioner search parameters
     *
     * @return array The search parameters
     */
    protected function loadSearchParameters(): array
    {
        return  [
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
            'active' => new FhirSearchParameterDefinition('active', SearchFieldType::TOKEN, ['active']),
            'email' => new FhirSearchParameterDefinition('email', SearchFieldType::TOKEN, ['email']),
            'phone' => new FhirSearchParameterDefinition('phone', SearchFieldType::TOKEN, ["phonew1", "phone", "phonecell"]),
            'telecom' => new FhirSearchParameterDefinition('telecom', SearchFieldType::TOKEN, ["email", "phone", "phonew1", "phonecell"]),
            'address' => new FhirSearchParameterDefinition('address', SearchFieldType::STRING, ["street", "streetb", "zip", "city", "state"]),
            'address-city' => new FhirSearchParameterDefinition('address-city', SearchFieldType::STRING, ['city']),
            'address-postalcode' => new FhirSearchParameterDefinition('address-postalcode', SearchFieldType::STRING, ['zip']),
            'address-state' => new FhirSearchParameterDefinition('address-state', SearchFieldType::STRING, ['state']),
            'family' => new FhirSearchParameterDefinition('family', SearchFieldType::STRING, ["lname"]),
            'given' => new FhirSearchParameterDefinition('given', SearchFieldType::STRING, ["fname", "mname"]),
            'name' => new FhirSearchParameterDefinition('name', SearchFieldType::STRING, ['users.title', 'users.fname', 'users.mname', 'users.lname']),
            '_lastUpdated' => $this->getLastModifiedSearchField()
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        // TODO: @adunsulag I don't like specifying full table name here in the search field, but I don't see a way around it
        // right now... if we ever need to implement better escaping this is an issue.
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['users.last_updated']);
    }


    /**
     * Parses an OpenEMR practitioner record, returning the equivalent FHIR Practitioner Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to false.
     * @return FHIRPractitioner
     */
    public function parseOpenEMRRecord($dataRecord = [], $encode = false)
    {
        $practitionerResource = new FHIRPractitioner();

        $meta = new FHIRMeta();
        $meta->setVersionId('1');
        if (!empty($dataRecord['last_updated'])) {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getLocalDateAsUTC($dataRecord['last_updated'])));
        } else {
            $meta->setLastUpdated(new FHIRInstant(UtilsService::getDateFormattedAsUTC()));
        }
        $practitionerResource->setMeta($meta);

        $practitionerResource->setActive($dataRecord['active'] == "1");

        $id = new FHIRId();
        $id->setValue($dataRecord['uuid']);
        $practitionerResource->setId($id);

        $narrativeText = '';
        if (isset($dataRecord['fname'])) {
            $narrativeText = $dataRecord['fname'];
        }
        if (isset($dataRecord['lname'])) {
            $narrativeText .= ' ' . $dataRecord['lname'];
        }
        // why in some cases are users with an empty name... that seems so weird but we have them so we are supporting them.
        if (empty(trim((string) $narrativeText))) {
            $practitionerResource->addName(UtilsService::createDataMissingExtension());
        } else {
            $text = [
                'status' => 'generated',
                'div' => '<div xmlns="http://www.w3.org/1999/xhtml"> <p>' . $narrativeText . '</p></div>'
            ];
            $practitionerResource->setText($text);

            $practitionerResource->addName(UtilsService::createHumanNameFromRecord($dataRecord));
        }
        $address = UtilsService::createAddressFromRecord([
            'street' => $dataRecord['street'] ?? null,
            'postal_code' => $dataRecord['zip'] ?? null,
            'city' => $dataRecord['city'] ?? null,
            'state' => $dataRecord['state'] ?? null,
            'country_code' => $dataRecord['country_code'] ?? null,
            // we don't have a period start for our address so we're going for when the record was last updated
            'period_start' => $dataRecord['last_updated'] ?? null,
        ]);
        if (isset($address)) {
            $practitionerResource->addAddress($address);
        }

        if (!empty($dataRecord['phone'])) {
            $practitionerResource->addTelecom([
                'system' => 'phone',
                'value' => $dataRecord['phone'],
                'use' => 'home'
            ]);
        }

        if (!empty($dataRecord['phonew1'])) {
            $practitionerResource->addTelecom([
                'system' => 'phone',
                'value' => $dataRecord['phonew1'],
                'use' => 'work'
            ]);
        }

        if (!empty($dataRecord['phonecell'])) {
            $practitionerResource->addTelecom([
                'system' => 'phone',
                'value' => $dataRecord['phonecell'],
                'use' => 'mobile'
            ]);
        }

        if (!empty($dataRecord['email'])) {
            $practitionerResource->addTelecom([
                'system' => 'email',
                'value' => $dataRecord['email'],
                'use' => 'home'
            ]);
        }

        if (!empty($dataRecord['npi'])) {
            $identifier = new FHIRIdentifier();
            $identifier->setSystem(FhirCodeSystemConstants::PROVIDER_NPI);
            $identifier->setValue($dataRecord['npi']);
            $practitionerResource->addIdentifier($identifier);
        } else {
            $practitionerResource->addIdentifier(UtilsService::createDataMissingExtension());
        }

        if ($encode) {
            return json_encode($practitionerResource);
        }

        return $practitionerResource;
    }

    /**
     * Parses a FHIR Practitioner Resource, returning the equivalent OpenEMR practitioner record.
     *
     * @param array $fhirResource The source FHIR resource
     * @return array a mapped OpenEMR data record (array)
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource): array
    {
        if (!$fhirResource instanceof FHIRPractitioner) {
            throw new \BadMethodCallException("fhir resource must be of type " . FHIRPractitioner::class);
        }

        $data = [];
        $data['uuid'] = (string)$fhirResource->getId();

        if (!empty($fhirResource->getName())) {
            $name = new FHIRHumanName();
            foreach ($fhirResource->getName() as $sub_name) {
                if ((string)$sub_name->getUse() === 'official') {
                    $name = $sub_name;
                    break;
                }
            }
            $data['lname'] = (string)$name->getFamily();

            $given = $name->getGiven() ?? [];
            // we cast due to the way FHIRString works
            $data['fname'] = (string)($given[0] ?? null);
            $data['mname'] = (string)($given[1] ?? null);

            $prefix = $name->getPrefix() ?? [];
            // we don't support updating the title right now, it requires updating another table which is breaking
            // the service class.  As far as I can tell, this was never tested and never worked.
//            $data['title'] = $prefix[0] ?? null;
        }
        // we don't support updating the user's sex right now, as far as I can tell there is no column for this on the
        // user level.  As far as I can tell, this was never tested and never worked.
//        $data['sex'] = (string)$fhirResource->getGender() ?? null;

        $addresses = $fhirResource->getAddress();
        if (!empty($addresses)) {
            $activeAddress = $addresses[0];
            $mostRecentPeriods = UtilsService::getPeriodTimestamps($activeAddress->getPeriod());
            foreach ($fhirResource->getAddress() as $address) {
                $addressPeriod = UtilsService::getPeriodTimestamps($address->getPeriod());
                if (empty($addressPeriod['end'])) {
                    // a current address is kept, so remember its open period to stop later expired ones replacing it
                    $mostRecentPeriods = $addressPeriod;
                    $activeAddress = $address;
                } elseif (!empty($mostRecentPeriods['end']) && $addressPeriod['end'] > $mostRecentPeriods['end']) {
                    // if our current period is more recent than our most recent address we want to grab that one
                    $mostRecentPeriods = $addressPeriod;
                    $activeAddress = $address;
                }
            }

            $lineValues = array_map(fn($val): string => (string)$val, $activeAddress->getLine() ?? []);
            $data['street'] = implode("\n", $lineValues) ?? null;
            $data['zip'] = (string)$activeAddress->getPostalCode();
            $data['city'] = (string)$activeAddress->getCity();
            $data['state'] = (string)$activeAddress->getState();
        }

        $telecom = $fhirResource->getTelecom();
        if (!empty($telecom)) {
            foreach ($telecom as $contactPoint) {
                $systemValue = (string)$contactPoint->getSystem();
                $contactValue = (string)$contactPoint->getValue();
                if ($systemValue === 'email') {
                    $data[$systemValue] = $contactValue;
                } elseif ($systemValue === "phone") {
                    $use = (string)$contactPoint->getUse();
                    $useMapping = ['mobile' => 'phonecell', 'home' => 'phone', 'work' => 'phonew1'];
                    if (isset($useMapping[$use])) {
                        $data[$useMapping[$use]] = $contactValue;
                    }
                }
            }
        }

        foreach ($fhirResource->getIdentifier() as $identifier) {
            if ((string)$identifier->getSystem() == FhirCodeSystemConstants::PROVIDER_NPI) {
                $data['npi'] = (string)$identifier->getValue();
            }
        }

        return $data;
    }

    /**
     * Inserts an OpenEMR record into the system.
     *
     * @param array $openEmrRecord OpenEMR practitioner record
     * @return ProcessingResult
     */
    protected function insertOpenEMRRecord($openEmrRecord)
    {
        // practitioners HAVE to have a username
        if (!isset($openEmrRecord['username'])) {
            $username = $openEmrRecord['lname'] ?? '';
            $username .= $openEmrRecord['fname'] ?? '';
            $openEmrRecord['username'] = uniqid($username);
        }
        return $this->practitionerService->insert($openEmrRecord);
    }


    /**
     * Updates an existing OpenEMR record.
     *
     * @param $fhirResourceId //The OpenEMR record's FHIR Resource ID.
     * @param $updatedOpenEMRRecord //The "updated" OpenEMR record.
     * @return ProcessingResult
     */
    protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord)
    {
        return $this->practitionerService->update($fhirResourceId, $updatedOpenEMRRecord);
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * When {@see self::$patientCallerView} is set each returned row is
     * reduced to the columns on
     * {@see UsersRowPatientAllowlist::allowedColumns()} before it reaches
     * {@see self::parseOpenEMRRecord()}. The empty-guards in the builder
     * then omit the corresponding FHIR fields — no changes to the builder
     * logic needed.
     *
     * @param array<string, ISearchField> $openEMRSearchParameters OpenEMR search fields
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        $result = $this->practitionerService->getAll($openEMRSearchParameters, true);
        if (!$this->patientCallerView || !$result->isValid()) {
            return $result;
        }
        $filtered = new ProcessingResult();
        $filtered->setInternalErrors($result->getInternalErrors());
        $filtered->setValidationMessages($result->getValidationMessages());
        foreach ($result->getData() as $row) {
            if (!is_array($row)) {
                $filtered->addData($row);
                continue;
            }
            /** @var array<string, mixed> $row */
            $filtered->addData(UsersRowPatientAllowlist::filterRow($row));
        }
        return $filtered;
    }

    /**
     * Overrides the {@see ResourceServiceSearchTrait} hook to drop
     * caller-supplied FHIR search parameters outside the patient
     * allowlist. Without this the search endpoint could be used as an
     * oracle over the columns the row filter hides (a caller could probe
     * `email=<value>` and read presence/absence from a redacted result).
     *
     * @return ISearchField[]
     */
    protected function createOpenEMRSearchParameters(array $fhirSearchParameters, ?string $puuidBind = null): array
    {
        if ($this->patientCallerView) {
            $fhirSearchParameters = UsersRowPatientAllowlist::filterSearchParams($fhirSearchParameters);
        }
        return parent::createOpenEMRSearchParameters($fhirSearchParameters, $puuidBind);
    }

    /**
     * Returns the Canonical URIs for the FHIR resource for each of the US Core Implementation Guide Profiles that the
     * resource implements.  Most resources have only one profile, but several like DiagnosticReport and Observation
     * has multiple profiles that must be conformed to.
     *
     * @see https://www.hl7.org/fhir/us/core/CapabilityStatement-us-core-server.html for the list of profiles
     * @return string[]
     */
    public function getProfileURIs(): array
    {
        return $this->getProfileForVersions(self::USCGI_PROFILE_URI, $this->getSupportedVersions());
    }
}
