<?php

/**
 * Context for a single fax (selected by SID); supports fetch() and delete().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * Context for a single fax (selected by SID); supports fetch() and delete().
 */
final readonly class FaxContext
{
    public function __construct(private Transport $transport, private string $sid)
    {
    }

    /**
     * GET .../Faxes/{sid}
     *
     * @throws RestException
     */
    public function fetch(): FaxInstance
    {
        $data = $this->transport->request('GET', '/' . rawurlencode($this->sid));
        return FaxInstance::fromArray($data);
    }

    /**
     * DELETE .../Faxes/{sid} - removes the fax (and its media) from SignalWire.
     *
     * @return bool True on a 2xx response.
     * @throws RestException
     */
    public function delete(): bool
    {
        return $this->transport->requestNoContent('DELETE', '/' . rawurlencode($this->sid));
    }
}
