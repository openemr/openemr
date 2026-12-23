<?php

/**
 * Search criteria for the legacy Patient Selector (interface/main/finder/patient_select.php).
 *
 * Callers send criteria in the query string (popup search, CDR report links,
 * pagination links); the page's own form posts them. Criteria come from the bag
 * the real request method carries and never from cookies, which some PHP
 * installs merge into $_REQUEST.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientSelect;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class PatientSelectInput
{
    /**
     * @param InputBag<string> $input
     */
    private function __construct(
        private InputBag $input,
        public int $fstart,
        public bool $popup,
        public string $message,
        public string $fromPage,
        public string $searchServiceCode,
        public int $reportId,
        public int $itemizedTestId,
        public string $numeratorLabel,
        public string $passId,
        public int $printPatients,
        public string $patient,
        public string $findBy,
        public string $searchFields,
    ) {
    }

    /**
     * @throws BadRequestHttpException when an integer field is not an integer or any value is a list
     */
    public static function fromRequest(Request $request): self
    {
        try {
            return self::parse($request);
        } catch (BadRequestException $e) {
            // Answer malformed input with a 400; the global handler turns anything else into a 500.
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
    }

    private static function parse(Request $request): self
    {
        $input = $request->getRealMethod() === 'POST' ? $request->request : $request->query;
        // Reject list values here, before the page writes output, so the 400 still reaches the client.
        foreach ($input->all() as $name => $value) {
            if (is_array($value)) {
                throw new BadRequestException(sprintf('Parameter "%s" must be a string.', $name));
            }
        }
        return new self(
            input: $input,
            fstart: $input->getInt('fstart'),
            popup: $input->getBoolean('popup'),
            message: $request->query->getString('message'),
            fromPage: $input->getString('from_page'),
            searchServiceCode: trim($input->getString('search_service_code')),
            reportId: $input->getInt('report_id'),
            itemizedTestId: $input->getInt('itemized_test_id'),
            numeratorLabel: $input->getString('numerator_label'),
            passId: $input->getString('pass_id', 'all'),
            printPatients: $input->getInt('print_patients'),
            patient: $input->getString('patient'),
            findBy: $input->getString('findBy'),
            searchFields: $input->getString('searchFields'),
        );
    }

    /** The trimmed value of a demographics layout field used as popup search criteria. */
    public function field(string $fieldId): string
    {
        return trim($this->input->getString($fieldId));
    }

    /**
     * Parameters for the pagination links to carry forward.
     *
     * @return array<string, mixed>
     */
    public function paginationParams(): array
    {
        return $this->input->all();
    }
}
