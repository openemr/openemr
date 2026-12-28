<?php

namespace OpenEMR\Services\FHIR;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\FHIR\Traits\ResourceServiceSearchTrait;
use OpenEMR\Services\IGlobalsAware;
use OpenEMR\Services\Search\FHIRSearchFieldFactory;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\SearchFieldException;
use OpenEMR\Services\Search\SearchQueryConfig;
use OpenEMR\Services\SessionAwareInterface;
use OpenEMR\Validators\ProcessingResult;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Base class for FHIR Service implementations.
 *
 * Implementations are required to override the following methods:
 * - loadSearchParameters
 * - parseOpenEMRRecord
 * - parseFhirResource
 * - insertOpenEMRRecord
 * - updateOpenEMRRecord
 * - getOne
 * - searchForOpenEMRRecords
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dixon Whitmire <dixonwh@gmail.com>
 * @copyright Copyright (c) 2020 Dixon Whitmire <dixonwh@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
abstract class FhirServiceBase implements
    IResourceSearchableService,
    IResourceReadableService,
    IResourceCreatableService,
    IResourceUpdateableService,
    SessionAwareInterface,
    IGlobalsAware
{
    use ResourceServiceSearchTrait;
    use LoggerAwareTrait;

    /**
     * Maps FHIR Resource search parameters to OpenEMR parameters
     *
     * @var array<string, FhirSearchParameterDefinition> Hashmap of FHIR Resource search parameters to OpenEMR search parameters
     */
    protected array $resourceSearchParameters = [];

    /**
     * Url to the base fhir api location
     *
     * @var string
     */
    private ?string $fhirApiURL;

    private ?SessionInterface $session = null;

    /**
     * @var ?OEGlobalsBag The globals configuration settings in the database
     */
    private ?OEGlobalsBag $globalsBag = null;

    public function __construct(?string $fhirApiURL = null)
    {
        $params = $this->loadSearchParameters();
        $this->resourceSearchParameters = is_array($params) ? $params : [];
        $searchFieldFactory = new FHIRSearchFieldFactory($this->resourceSearchParameters);
        $this->setSearchFieldFactory($searchFieldFactory);
        $this->setFhirApiUrl($fhirApiURL);
    }

    public function getGlobalsBag(): ?OEGlobalsBag
    {
        return $this->globalsBag;
    }

    public function setGlobalsBag(OEGlobalsBag $globalsBag): void
    {
        $this->globalsBag = $globalsBag;
    }

    public function setSession(SessionInterface $session): void
    {
        $this->session = $session;
    }

    public function getSession(): ?SessionInterface
    {
        return $this->session;
    }

    /**
     * @return void
     */
    public function setFhirApiUrl(?string $fhirApiURL)
    {
        // anything using a 'reference' search field MUST have a URL resolver to handle the reference translation
        // so if we have the api url we are going to create our resolver.
        if (!empty($fhirApiURL)) {
            $searchFieldFactory = $this->getSearchFieldFactory();
            $urlResolver = new FhirUrlResolver($fhirApiURL);
            $searchFieldFactory->setFhirUrlResolver($urlResolver);
        }
        $this->fhirApiURL = $fhirApiURL;
    }

    /**
     * @return string
     */
    public function getFhirApiURL()
    {
        return $this->fhirApiURL;
    }

    /**
     * Returns an array mapping FHIR Resource search parameters to OpenEMR search parameters
     *
     * @return array<string, FhirSearchParameterDefinition> Hashmap of FHIR Resource search parameters to OpenEMR search parameters
     */
    abstract protected function loadSearchParameters();

    /**
     * Returns only the supported search parameters that the service supports from the passed in parameters array.  If
     * the search parameters include any search modifiers they are retained in the return array if the value is supported
     *
     * @param $paramsToFilter hashmap of search terms to search values
     * @return array Hashmap of supported search terms to the search values
     */
    public function getSupportedSearchParams($paramsToFilter)
    {
        $searchParams = $this->getSearchParams();
        if (empty($searchParams)) {
            return [];
        }
        if (empty($paramsToFilter)) {
            return [];
        }
        $filteredParams = [];
        foreach ($paramsToFilter as $param => $value) {
            if ($this->getSearchFieldFactory()->hasSearchField($param)) {
                $filteredParams[$param] = $paramsToFilter[$param];
            }
        }
        return $filteredParams;
    }


    /**
     * Parses an OpenEMR data record, returning the equivalent FHIR Resource
     *
     * @param array $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to True.
     * @return FHIRDomainResource the FHIR Resource. Returned format is defined using $encode parameter.
     */
    abstract public function parseOpenEMRRecord($dataRecord = [], $encode = false);

    /**
     * Parses a FHIR Resource, returning the equivalent OpenEMR record.
     *
     * @param FHIRDomainResource $fhirResource The source FHIR resource
     * @return array a mapped OpenEMR data record (array)
     */
    abstract public function parseFhirResource(FHIRDomainResource $fhirResource);

    /**
     * Inserts a FHIR resource into the system.
     *
     * @param FHIRDomainResource $fhirResource The FHIR resource
     * @return ProcessingResult The OpenEMR Service Result
     */
    public function insert(FHIRDomainResource $fhirResource): ProcessingResult
    {
        $openEmrRecord = $this->parseFhirResource($fhirResource);
        return $this->insertOpenEmrRecord($openEmrRecord);
    }

    /**
     * Inserts an OpenEMR record into the system.
     *
     * @return ProcessingResult The OpenEMR processing result.
     */
    abstract protected function insertOpenEMRRecord($openEmrRecord);

    /**
     * Inserts a FHIR resource into the system.
     *
     * @param string $fhirResourceId The FHIR Resource ID used to lookup the existing FHIR resource/OpenEMR record
     * @param FHIRDomainResource $fhirResource The FHIR resource.
     * @return ProcessingResult The OpenEMR Service Result
     */
    public function update($fhirResourceId, FHIRDomainResource $fhirResource): ProcessingResult
    {
        $openEmrRecord = $this->parseFhirResource($fhirResource);
        $openEmrRecord['uuid'] = $fhirResourceId;
        $processingResult =  $this->updateOpenEMRRecord($fhirResourceId, $openEmrRecord);

        if ($processingResult->hasErrors()) {
            return $processingResult;
        }

        if (isset($processingResult->getData()[0])) {
            $openEmrRecord = $processingResult->getData()[0];
            $fhirRecord = $this->parseOpenEMRRecord($openEmrRecord);

            $processingResult->setData([]);
            $processingResult->addData($fhirRecord);
        }
        return $processingResult;
    }

    /**
     * Updates an existing OpenEMR record.
     *
     * @param string $fhirResourceId  The OpenEMR record's FHIR Resource ID.
     * @param array $updatedOpenEMRRecord The "updated" OpenEMR record.
     * @return mixed The OpenEMR Service Result
     */
    abstract protected function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord);

    /**
     * Performs a FHIR Resource lookup by FHIR Resource ID
     *
     * @param $fhirResourceId string The OpenEMR record's FHIR Resource ID.
     * @param $puuidBind string|null Optional variable to only allow visibility of the patient with this puuid.
     */
    public function getOne($fhirResourceId, $puuidBind = null): ProcessingResult
    {
        // every FHIR resource must support the _id search parameter so we will just piggy bag on
        $searchParam = ['_id' => $fhirResourceId];
        if (isset($puuidBind)) {
            // Patient-compartment enforcement: a patient-scoped request that
            // reaches a service without an IPatientCompartmentResourceService
            // implementation is treated as an unrecognized shape rather than
            // a design opt-out: return an empty ProcessingResult so another
            // patient's data cannot be returned. Resources that legitimately
            // have no patient compartment must opt out explicitly via
            // INonPatientCompartmentResourceService.
            if (!$this->assertPatientCompartmentBind(is_string($puuidBind) ? $puuidBind : null)) {
                return $this->buildDeniedPatientCompartmentResult();
            }
            if ($this instanceof IPatientCompartmentResourceService) {
                $searchField = $this->getPatientContextSearchField();
                $searchParam[$searchField->getName()] = $puuidBind;
            }
        }
        return $this->getAll($searchParam, $puuidBind);
    }

    /**
     * Returns true when it is safe to apply the given patient-context bind to
     * this service, false when the request must be denied. A service must
     * either implement {@see IPatientCompartmentResourceService} (patient-data
     * services) or {@see INonPatientCompartmentResourceService} (resources
     * outside any patient compartment per FHIR spec — conformance resources
     * plus practitioners/organizations/locations/etc.). Anything else is a
     * bug — we log and deny.
     */
    protected function assertPatientCompartmentBind(?string $puuidBind): bool
    {
        if ($this instanceof IPatientCompartmentResourceService) {
            return true;
        }
        if ($this instanceof INonPatientCompartmentResourceService) {
            // Non-patient-compartment resources legitimately don't accept a
            // patient scope, but the caller shouldn't have supplied one either.
            // Rather than returning data unfiltered, we drop the bind and let
            // the request proceed as an unscoped read (which is what patient
            // tokens would already receive from a non-patient-compartment
            // endpoint per FHIR spec).
            return true;
        }
        ($this->logger ?? ServiceContainer::getLogger())->error(
            'FhirServiceBase: patient-scoped request rejected — service does not implement IPatientCompartmentResourceService',
            ['service' => static::class, 'puuidBindPresent' => $puuidBind !== null]
        );
        return false;
    }

    /**
     * Builds the {@see ProcessingResult} returned when a patient-scoped request
     * hits a service that hasn't declared a compartment implementation. Both
     * internalErrors and validationMessages are populated so downstream
     * consumers using either isValid() or hasErrors() will recognise the
     * denial.
     */
    protected function buildDeniedPatientCompartmentResult(): ProcessingResult
    {
        $denied = new ProcessingResult();
        $denied->setInternalErrors([
            'Patient-scoped access to this resource is not permitted.',
        ]);
        $denied->setValidationMessages([
            'patient' => 'Patient-scoped access to this resource is not permitted.',
        ]);
        return $denied;
    }

    /**
     * Executes a FHIR Resource search given a set of parameters.
     *
     * @param array $fhirSearchParameters The FHIR resource search parameters
     * @param string|null $puuidBind Optional variable to only allow visibility of the patient with this puuid.
     */
    public function getAll($fhirSearchParameters, $puuidBind = null): ProcessingResult
    {
        $provenanceRequest = false;
        // Checking for provenance request
        if (isset($fhirSearchParameters['_revinclude'])) {
            if ($fhirSearchParameters['_revinclude'] == 'Provenance:target') {
                $provenanceRequest = true;
            }
            // once we've got our flag we clear it as it doesn't map to anything in our search parameters.
            unset($fhirSearchParameters['_revinclude']);
        }
        $fhirSearchResult = new ProcessingResult();

        try {
            $oeSearchParameters = $this->createOpenEMRSearchParameters($fhirSearchParameters, $puuidBind);

            $this->getLogger()->debug("FhirServiceBase->getAll() Created search parameters ", ['searchParameters' => array_keys($oeSearchParameters)]);
            // gives a ton of information but this can be helpful in debugging this stuff.
//            array_walk($oeSearchParameters, function ($v) {
//                echo $v;
//            });
            // need to handle our search (pagination, sort order, etc) configuration here.
            if (isset($oeSearchParameters['_config'])) {
                $searchConfig = SearchQueryConfig::createFhirConfigFromSearchParams($oeSearchParameters['_config']);
                $fhirSearchResult->setPagination($searchConfig->getPagination());
                unset($oeSearchParameters['_config']); // clear out the config so we don't break the search
                $oeSearchResult = $this->searchForOpenEMRRecordsWithConfig($oeSearchParameters, $searchConfig);
            } else {
                $oeSearchResult = $this->searchForOpenEMRRecords($oeSearchParameters);
            }

            $fhirSearchResult->setInternalErrors($oeSearchResult->getInternalErrors());
            $fhirSearchResult->setValidationMessages($oeSearchResult->getValidationMessages());

            if ($oeSearchResult->isValid()) {
                foreach ($oeSearchResult->getData() as $oeRecord) {
                    $fhirResource = $this->parseOpenEMRRecord($oeRecord);
                    $fhirSearchResult->addData($fhirResource);
                    if ($provenanceRequest) {
                        $provenanceResource = $this->createProvenanceResource($fhirResource);
                        if ($provenanceResource) {
                            $fhirSearchResult->addData($provenanceResource);
                        } else {
                            $this->getLogger()->debug(static::class . ":getAll() did not return a provenance record when requested");
                        }
                    }
                }
            }
        } catch (SearchFieldException $exception) {
            $systemLogger = $this->getLogger();
            $systemLogger->error(static::class . "->getAll() exception thrown", ['message' => $exception->getMessage(),
                'field' => $exception->getField(), 'trace' => $exception->getTraceAsString()]);
            // put our exception information here
            FhirSearchSyntaxError::record($fhirSearchResult, $exception);
        }
        return $fhirSearchResult;
    }

    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     *
     * @param array $openEMRSearchParameters OpenEMR search fields
     * @return ProcessingResult OpenEMR records
     */
    abstract protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult;

    /**
     * Searches for OpenEMR records using OpenEMR search parameters and the search configuration.  We would make this
     * abstract but to preserve backwards compatibility with existing installations we leave it as is.  Services that
     * wish to leverage the search query config can implement this method.
     *
     * @param array $openEMRSearchParameters OpenEMR search fields
     * @param SearchQueryConfig $searchConfig The search configuration (sort order, pagination, etc)
     * @return ProcessingResult OpenEMR records
     */
    protected function searchForOpenEMRRecordsWithConfig(array $openEMRSearchParameters, SearchQueryConfig $searchConfig): ProcessingResult
    {
        return $this->searchForOpenEMRRecords($openEMRSearchParameters);
    }

    /**
     * Creates the Provenance resource  for the equivalent FHIR Resource
     *
     * @param mixed $dataRecord The source OpenEMR data record
     * @param bool $encode Indicates if the returned resource is encoded into a string. Defaults to True.
     * @return FHIRProvenance|string|false|null the FHIR Resource (or its encoding, per $encode). A falsy
     *         return (false/null) indicates no Provenance could be constructed for the resource;
     *         getAll() treats this as "no provenance available" and continues.
     */
    abstract public function createProvenanceResource($dataRecord, $encode = false);

    /*
    * public function to return search params
    * @return array<string, FhirSearchParameterDefinition> Hashmap of FHIR Resource search parameters to OpenEMR search parameters
    */
    public function getSearchParams()
    {
        return $this->loadSearchParameters();
    }

    protected function getLogger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
