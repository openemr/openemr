<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010 Maviq <info@maviq.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Reminder\Maviq;

use Exception;
use OpenEMR\Core\OEGlobalsBag;

require_once __DIR__ . '/RestResponse.php';

if (!extension_loaded("curl")) {
    die("Curl extension is required");
}

class MaviqClient
{
    public function __construct(protected $SiteId, protected $Token, protected $Endpoint)
    {
    }

    public function sendRequest($path, $method = "POST", $vars = []): RestResponse
    {

        echo "Path: {$path}\n";

        $encoded = "";
        foreach ($vars as $key => $value) {
            $encoded .= "$key=" . urlencode((string) $value) . "&";
        }

        $encoded = substr($encoded, 0, -1);
        $tmpfile = "";
        $fp = null;

        // construct full url
        $url = "{$this->Endpoint}/$path";

        echo "Url: {$url}\n";

        // if GET and vars, append them
        if ($method == "GET") {
            $url .= (!str_contains((string) $path, '?') ? "?" : "&") . $encoded;
        }

        // initialize a new curl object
        $httpVerifySsl = (bool) (OEGlobalsBag::getInstance()->get('http_verify_ssl') ?? true);
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, $httpVerifySsl);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        switch (strtoupper((string) $method)) {
            case "GET":
                curl_setopt($curl, CURLOPT_HTTPGET, true);
                break;
            case "POST":
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, $encoded);
                break;
            case "PUT":
                curl_setopt($curl, CURLOPT_POSTFIELDS, $encoded);
                curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PUT");
                file_put_contents(
                    $tmpfile = tempnam("/tmp", "put_"),
                    $encoded
                );
                curl_setopt($curl, CURLOPT_INFILE, $fp = fopen(
                    $tmpfile,
                    'r'
                ));
                curl_setopt(
                    $curl,
                    CURLOPT_INFILESIZE,
                    filesize($tmpfile)
                );
                break;
            case "DELETE":
                curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "DELETE");
                break;
            default:
                throw(new Exception("Unknown method $method"));
                break;
        }

        // send credentials
        curl_setopt(
            $curl,
            CURLOPT_USERPWD,
            $pwd = "{$this->SiteId}:{$this->Token}"
        );

        // do the request. If FALSE, then an exception occurred
        if (false === ($result = curl_exec($curl))) {
            throw(new Exception(
                "Curl failed with error " . curl_error($curl)
            ));
        }

        // get result code
        $responseCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        // unlink tmpfiles
        if ($fp) {
            fclose($fp);
        }

        if (strlen($tmpfile)) {
            unlink($tmpfile);
        }

        return new RestResponse($url, $result, $responseCode);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(MaviqClient::class, 'MaviqClient');
