<?php

/**
 * The Messages collection: create (send) and read (list).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\Twilio\Rest;

/**
 * The Messages collection: create (send) and read (list).
 */
final readonly class MessageList
{
    public function __construct(private Transport $transport)
    {
    }

    /**
     * POST .../Messages.json
     *
     * @param array<string, mixed> $options Accepts: from, body, messagingServiceSid.
     * @throws RestException
     */
    public function create(string $to, array $options = []): MessageInstance
    {
        $form = ['To' => $to];
        if (isset($options['from']) && is_scalar($options['from'])) {
            $form['From'] = (string)$options['from'];
        }
        if (isset($options['body']) && is_scalar($options['body'])) {
            $form['Body'] = (string)$options['body'];
        }
        if (isset($options['messagingServiceSid']) && is_scalar($options['messagingServiceSid'])) {
            $form['MessagingServiceSid'] = (string)$options['messagingServiceSid'];
        }

        $data = $this->transport->request('POST', ['form_params' => $form]);
        return MessageInstance::fromArray($data);
    }

    /**
     * GET .../Messages.json (auto-paginates up to $limit).
     *
     * @param array<string, mixed> $filters  Accepts: to, from, dateSent,
     *                                       dateSentAfter, dateSentBefore.
     * @return list<MessageInstance>
     * @throws RestException
     */
    public function read(array $filters = [], ?int $limit = null): array
    {
        $query = [];
        if (isset($filters['to'])) {
            $query['To'] = $filters['to'];
        }
        if (isset($filters['from'])) {
            $query['From'] = $filters['from'];
        }
        if (isset($filters['dateSent'])) {
            $query['DateSent'] = $filters['dateSent'];
        }
        // Twilio range filters use inequality-suffixed parameter names.
        if (isset($filters['dateSentAfter'])) {
            $query['DateSent>'] = $filters['dateSentAfter'];
        }
        if (isset($filters['dateSentBefore'])) {
            $query['DateSent<'] = $filters['dateSentBefore'];
        }

        $query['PageSize'] = $limit !== null ? max(1, min($limit, 1000)) : 50;

        $results = [];
        $nextUri = null;

        do {
            $data = $nextUri === null
                ? $this->transport->request('GET', ['query' => $query])
                : $this->transport->requestAbsolute('GET', $nextUri);

            $rows = $data['messages'] ?? [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $results[] = MessageInstance::fromArray($row);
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
}
