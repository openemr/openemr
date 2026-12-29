<?php

/**
 * A mapped service that records what reaches it and answers with its own name. It extends the
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR\ServiceRequest;

use OpenEMR\Common\Database\QueryPagination;
use OpenEMR\Services\FHIR\FhirSearchSyntaxError;
use OpenEMR\Services\FHIR\ServiceRequest\FhirServiceRequestReferralService;
use OpenEMR\Services\Search\SearchParameterSyntaxException;
use OpenEMR\Validators\ProcessingResult;
use Psr\Log\LoggerInterface;

/**
 * A mapped service that records what reaches it and answers with its own name. It extends the
 * referral service only for a complete, typed FhirServiceBase; getAll() and supportsCategory()
 * are its own. The router keys services by class, as the other mapped services do, so each store
 * below is its own class.
 */
abstract class RoutingTestStore extends FhirServiceRequestReferralService
{
    public int $calls = 0;
    public ?string $lastBind = null;
    public ?string $failWith = null;
    /** @var list<string> */
    public array $records = [];
    /** @var array<mixed> */
    public array $lastParameters = [];
    /** How many records the last search kept, after its _count. */
    public int $kept = 0;
    public ?string $syntaxErrorOn = null;
    /** @var list<string> */
    public array $categoriesRouted = [];

    /**
     * @param list<string> $categories
     */
    public function __construct(private readonly string $name, private readonly array $categories)
    {
        parent::__construct();
        $this->records = [$name];
    }

    public function logger(): ?LoggerInterface
    {
        return $this->logger;
    }

    public function supportsCategory(string $category): bool
    {
        $supported = in_array($category, $this->categories, true);
        if ($supported) {
            $this->categoriesRouted[] = $category;
        }
        return $supported;
    }

    /**
     * @param mixed $fhirSearchParameters
     * @param mixed $puuidBind
     */
    public function getAll($fhirSearchParameters, $puuidBind = null): ProcessingResult
    {
        $this->calls++;
        $this->lastBind = is_string($puuidBind) ? $puuidBind : null;
        $this->lastParameters = is_array($fhirSearchParameters) ? $fhirSearchParameters : [];
        $result = new ProcessingResult();
        if ($this->syntaxErrorOn !== null) {
            FhirSearchSyntaxError::record($result, new SearchParameterSyntaxException($this->syntaxErrorOn, 'unparsable', clientMessage: 'must be a FHIR date or dateTime.'));
            return $result;
        }
        if ($this->failWith !== null) {
            $result->setValidationMessages([$this->failWith => 'not valid']);
            return $result;
        }
        // As FhirServiceBase::getAll() does, a _count sets the result's limit and addData() keeps no more.
        $count = $this->lastParameters['_count'] ?? null;
        if (is_string($count) && ctype_digit($count)) {
            $result->setPagination(new QueryPagination((int) $count));
        }
        foreach ($this->records as $record) {
            $result->addData($record);
        }
        $kept = $result->getData();
        $this->kept = is_array($kept) ? count($kept) : 0;
        return $result;
    }
}
