<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @copyright Copyright (c) 2012 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;

class CouchDB
{
    private readonly string $host;
    private readonly ?string $user;
    private readonly ?string $pass;
    private readonly string $port;
    private readonly string $dbase;
    private string $body = '';

    public function __construct()
    {
        $this->host = OEGlobalsBag::getInstance()->getString('couchdb_host');
        $this->user = (OEGlobalsBag::getInstance()->getString('couchdb_user') != '') ? OEGlobalsBag::getInstance()->getString('couchdb_user') : null;
        $cryptoGen = ServiceContainer::getCrypto();
        $decryptedPass = $cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->getString('couchdb_pass'));
        $this->pass = $decryptedPass !== '' ? $decryptedPass : null;
        $this->port = OEGlobalsBag::getInstance()->getString('couchdb_port');
        $this->dbase = OEGlobalsBag::getInstance()->getString('couchdb_dbase');
    }

    public function check_connection(): bool
    {
        $resp = $this->send("GET", "/"); // response: string(46) "{"couchdb": "Welcome", "version": "0.7.0a553"}"
        $response = json_decode((string) $resp);
        if ($response->couchdb && $response->version) {
            return true;
        } else {
            return false;
        }
    }

    public function createDB(): bool
    {
        $resp = $this->send("PUT", "/" . $this->dbase);
        return true;
    }

    // note this will include _id (and not allow _rev) in the $data
    public function save_doc($data)
    {
        $couch_json = [];
        foreach ($data as $key => $value) {
            if ($key == '_rev') {
                continue;
            }
            $couch_json[$key] = $value;
        }
        $resp = $this->send("PUT", "/" . $this->dbase . "/" . $data['_id'], json_encode($couch_json));
        return json_decode((string) $resp);
    }

    // note this will include _id and _rev in the $data
    public function update_doc($data)
    {
        $couch_json = [];
        foreach ($data as $key => $value) {
            $couch_json[$key] = $value;
        }
        $resp = $this->send("PUT", "/" . $this->dbase . "/" . $data['_id'], json_encode($couch_json));
        return json_decode((string) $resp);
    }

    public function DeleteDoc($docid, $revid): bool
    {
        $resp = $this->send("DELETE", "/" . $this->dbase . "/" . $docid . "?rev=" . $revid);
        return true;
    }

    public function retrieve_doc($docid)
    {
        $resp = $this->send("GET", "/" . $this->dbase . "/" . $docid);
        return json_decode((string) $resp); // string(47) "{"_id":"123","_rev":"2039697587","data":"Foo"}"
    }

    // category is either documents or ccda
    public function createDocId($category): string
    {
        return UuidRegistry::uuidToString((new UuidRegistry(['couchdb' => $category]))->createUuid());
    }

    public function send($method, $url, $post_data = null)
    {
        if (OEGlobalsBag::getInstance()->getBoolean('couchdb_connection_ssl')) {
            // encrypt couchdb over the wire
            if (
                file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-ca") &&
                file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-cert") &&
                file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-key")
            ) {
                // support cacert_file and client certificates
                $stream_context = stream_context_create(
                    [
                        'ssl' =>
                            [
                                'cafile' => OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-ca",
                                'local_cert' => OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-cert",
                                'local_pk' => OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-key"
                            ]
                    ]
                );
                $s = stream_socket_client('ssl://' . $this->host . ":" . $this->port, $errno, $errstr, ini_get("default_socket_timeout"), STREAM_CLIENT_CONNECT, $stream_context);
            } elseif (file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-ca")) {
                // support cacert_file
                $stream_context = stream_context_create(
                    [
                        'ssl' =>
                            [
                                'cafile' => OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/certificates/couchdb-ca"
                            ]
                    ]
                );
                $s = stream_socket_client('ssl://' . $this->host . ":" . $this->port, $errno, $errstr, ini_get("default_socket_timeout"), STREAM_CLIENT_CONNECT, $stream_context);
            } else {
                if (OEGlobalsBag::getInstance()->getBoolean('couchdb_ssl_allow_selfsigned')) {
                    // support self-signed
                    $stream_context = stream_context_create(
                        [
                            'ssl' =>
                                [
                                    'verify_peer' => false,
                                    'allow_self_signed' => true
                                ]
                        ]
                    );
                    $s = stream_socket_client('ssl://' . $this->host . ":" . $this->port, $errno, $errstr, ini_get("default_socket_timeout"), STREAM_CLIENT_CONNECT, $stream_context);
                } else {
                    // self-signed, not supported so do not proceed and return false
                    return false;
                }
            }
        } else {
            // do not encrypt couchdb over the wire
            $s = stream_socket_client('tcp://' . $this->host . ":" . $this->port, $errno, $errstr);
        }

        if (!$s) {
            return false;
        }

        $request = "$method $url HTTP/1.0\r\nHost: $this->host\r\n";

        if ($this->user) {
            $request .= 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass) . "\r\n";
        }

        if ($post_data) {
            $request .= "Content-Length: " . strlen((string) $post_data) . "\r\n\r\n";
            $request .= "$post_data\r\n";
        } else {
            $request .= "\r\n";
        }

        fwrite($s, $request);
        $response = "";

        while (!feof($s)) {
            $response .= fgets($s);
        }

        $parts = explode("\r\n\r\n", $response, 2);
        $this->body = $parts[1] ?? '';
        return $this->body;
    }
}
