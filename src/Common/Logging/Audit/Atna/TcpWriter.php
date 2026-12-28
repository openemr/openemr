<?php

/**
 * TLS TCP writer for ATNA audit messages
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit\Atna;

readonly class TcpWriter implements WriterInterface
{
    /**
     * Host and port are required and must be nonempty.
     *
     * $localCert and $caCert behave in accordance with SSL context options.
     *
     * @see https://www.php.net/manual/en/context.ssl.php
     *
     * @param (\Closure(string, resource): (resource|false))|null $connector
     */
    public function __construct(
        private string $host,
        private int $port,
        private string $localCert,
        private string $caCert,
        private ?\Closure $connector = null,
    ) {
    }

    public function writeMessage(string $message): bool
    {
        if ($message === '') {
            return false;
        }
        $sslopts = [];
        if ($this->caCert !== '') {
            $sslopts['cafile'] = $this->caCert;
            $sslopts['verify_peer'] = true;
            $sslopts['verify_depth'] = 10;
        }

        if ($this->localCert !== '') {
            $sslopts['local_cert'] = $this->localCert;
        }

        $opts = ['tls' => $sslopts, 'ssl' => $sslopts];
        $ctx = stream_context_create($opts);
        $address = 'tls://' . $this->host . ':' . $this->port;

        if ($this->connector !== null) {
            $socket = ($this->connector)($address, $ctx);
        } else {
            $timeout = 60;
            $flags = STREAM_CLIENT_CONNECT;

            $socket = @stream_socket_client(
                $address,
                $errno,
                $errstr,
                $timeout,
                $flags,
                $ctx
            );
        }

        if ($socket === false) {
            return false;
        }

        try {
            $framed = self::frame($message);
            $offset = 0;
            $length = strlen($framed);
            while ($offset < $length) {
                $written = @fwrite($socket, substr($framed, $offset));
                if (!is_int($written) || $written === 0) {
                    return false;
                }
                $offset += $written;
            }

            return true;
        } finally {
            @fclose($socket);
        }
    }

    /**
     * RFC 5425 octet-counting: the byte length, a space, then the syslog line.
     */
    public static function frame(string $message): string
    {
        if ($message === '') {
            throw new \InvalidArgumentException('ATNA syslog message must not be empty');
        }

        return strlen($message) . ' ' . $message;
    }
}
