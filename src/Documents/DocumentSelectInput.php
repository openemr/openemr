<?php

/**
 * Search criteria for the legacy Document Finder (interface/main/finder/document_select.php).
 *
 * Callers open the finder with `pid` in the query string; its own search form
 * posts `pid` and `searchparm` back. Criteria come from the bag the real request
 * method carries and never from cookies, which some PHP installs merge into
 * $_REQUEST.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class DocumentSelectInput
{
    /**
     * @param ?int $requestedPid the patient the request asks for, or null when it names none
     * @param bool $searched whether the request carried a search term, even an empty one
     */
    private function __construct(
        public ?int $requestedPid,
        public string $searchParm,
        public bool $searched,
    ) {
    }

    /**
     * @throws BadRequestHttpException when `pid` is not an integer or a field is not a string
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
        return new self(
            requestedPid: $input->getString('pid') === '' ? null : $input->getInt('pid'),
            searchParm: trim($input->getString('searchparm')),
            searched: $input->has('searchparm'),
        );
    }
}
