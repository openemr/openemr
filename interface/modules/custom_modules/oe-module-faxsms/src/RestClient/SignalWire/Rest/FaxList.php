<?php

/**
 * The Faxes collection: create / read (list) / getContext.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * The Faxes collection: create / read (list) / getContext.
 */
final readonly class FaxList
{
    public function __construct(private Transport $transport)
    {
    }

    /**
     * POST .../Faxes
     *
     * @param array<string, mixed> $options  Accepts: to, from, mediaUrl (+ optional
     *                                       quality, statusCallback, storeMedia).
     * @throws RestException
     */
    public function create(array $options): FaxInstance
    {
        $form = [];
        if (isset($options['to']) && is_scalar($options['to'])) {
            $form['To'] = (string)$options['to'];
        }
        if (isset($options['from']) && is_scalar($options['from'])) {
            $form['From'] = (string)$options['from'];
        }
        if (isset($options['mediaUrl']) && is_scalar($options['mediaUrl'])) {
            $form['MediaUrl'] = (string)$options['mediaUrl'];
        }
        $optional = [
            'quality' => 'Quality',
            'statusCallback' => 'StatusCallback',
            'storeMedia' => 'StoreMedia',
        ];
        foreach ($optional as $camel => $pascal) {
            if (isset($options[$camel])) {
                $form[$pascal] = $options[$camel];
            }
        }

        $data = $this->transport->request('POST', '', ['form_params' => $form]);
        return FaxInstance::fromArray($data);
    }

    /**
     * GET .../Faxes (auto-paginates up to $limit).
     *
     * @param array<string, mixed> $filters  Accepts: from, to, dateCreatedAfter,
     *                                       dateCreatedOnOrBefore, dateCreatedBefore.
     * @return list<FaxInstance>
     * @throws RestException
     */
    public function read(array $filters = [], ?int $limit = null): array
    {
        $map = [
            'from' => 'From',
            'to' => 'To',
            'dateCreatedAfter' => 'DateCreatedAfter',
            'dateCreatedOnOrBefore' => 'DateCreatedOnOrBefore',
            'dateCreatedBefore' => 'DateCreatedBefore',
        ];

        $query = [];
        foreach ($map as $camel => $pascal) {
            if (isset($filters[$camel])) {
                $query[$pascal] = $filters[$camel];
            }
        }

        $pageSize = $limit !== null ? max(1, min($limit, 1000)) : 50;
        $query['PageSize'] = $pageSize;

        $results = [];
        $nextUri = null;

        do {
            $data = $nextUri === null
                ? $this->transport->request('GET', '', ['query' => $query])
                : $this->transport->requestAbsolute('GET', $nextUri);

            $rows = $data['faxes'] ?? [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $results[] = FaxInstance::fromArray($row);
                        if ($limit !== null && count($results) >= $limit) {
                            return $results;
                        }
                    }
                }
            }

            $next = $data['next_page_uri'] ?? null;
            $nextUri = (is_string($next) && $next !== '') ? $next : null;
        } while ($nextUri !== null);

        return $results;
    }

    /**
     * Select a single fax by SID.
     */
    public function getContext(string $sid): FaxContext
    {
        return new FaxContext($this->transport, $sid);
    }
}
