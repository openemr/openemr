<?php

/**
 * PatientLookupEndpoint
 *
 * The answer to a live patient search (public/js/patient-lookup/patient-lookup.js): a POST of
 * `patient_lookup`, `term` (what was typed), an optional `by=ssn` to search the end of the SSN
 * instead, and the CSRF token. Answered with {"patients": [...], "more": bool,
 * "incomplete": bool}; a blank term gets no patients, and a term that cannot be searched yet
 * (shorter than the site's minimum, or an SSN search of fewer than four digits) is answered
 * incomplete. Each patient is PatientMatch::toArray(). The caller checks the user's access
 * first.
 *
 * A POST, not a GET, so the name or number typed stays out of the server's access log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

use Closure;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class PatientLookupEndpoint
{
    /** The POST field that marks a request as a live patient search. */
    public const FIELD = 'patient_lookup';

    /**
     * @param Closure(string): bool   $verifyCsrf whether a posted CSRF token is the session's
     * @param Closure(string): string $formatDate a Y-m-d date in the site's date format
     * @param int                     $minLength  the characters typed before a search starts
     *                                            (PatientLookupTerm::minLength())
     */
    public function __construct(
        private PatientLookup $lookup,
        private Closure $verifyCsrf,
        private Closure $formatDate,
        private int $minLength = PatientLookupTerm::MIN_LENGTH,
    ) {
    }

    public function respond(Request $request): JsonResponse
    {
        if (!$request->isMethod('POST')) {
            return self::failure('method', JsonResponse::HTTP_METHOD_NOT_ALLOWED);
        }
        // Read the fields raw: InputBag's getters throw on an array value (term[]=x).
        $body = $request->request->all();
        $token = $body['csrf_token_form'] ?? null;
        if (!is_string($token) || !($this->verifyCsrf)($token)) {
            return self::failure('csrf', JsonResponse::HTTP_FORBIDDEN);
        }
        $text = $body['term'] ?? '';
        if (!is_string($text)) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        $term = PatientLookupTerm::parse($text, ($body['by'] ?? '') === 'ssn');
        $result = match (true) {
            $term === null => new PatientLookupResult(),
            $term->tooShort($this->minLength) => new PatientLookupResult(incomplete: true),
            default => $this->lookup->find($term),
        };
        return new JsonResponse([
            'patients' => array_map(
                fn(PatientMatch $patient): array => $patient->toArray($this->formatDate),
                $result->patients
            ),
            'more' => $result->more,
            'incomplete' => $result->incomplete,
        ]);
    }

    private static function failure(string $reason, int $status): JsonResponse
    {
        return new JsonResponse(['patients' => [], 'more' => false, 'reason' => $reason], $status);
    }
}
