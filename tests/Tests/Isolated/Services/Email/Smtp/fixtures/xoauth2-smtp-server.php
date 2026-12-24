<?php

/**
 * Child-process fixture: a one-connection SMTP server that only accepts AUTH XOAUTH2.
 *
 * Listens on a free local port and prints "port <n>". The first argument is
 * the XOAUTH2 string (before base64) that signs in; anything else gets 535.
 * The second argument is "starttls" (the default: STARTTLS is offered, with a
 * certificate made on the spot) or "plain" (STARTTLS is neither offered nor
 * accepted). Prints "tls on", "auth ok" or "auth refused", "from <address>",
 * "to <address>" and "message accepted" as the client gets that far.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use ParagonIE\ConstantTime\Base64;

// @codeCoverageIgnoreStart
// This script runs in a child process, which coverage does not instrument.
require __DIR__ . '/../../../../../../../vendor/autoload.php';

$expected = $argv[1] ?? '';
$offerTls = ($argv[2] ?? 'starttls') === 'starttls';

$fail = static function (string $why): never {
    fwrite(STDERR, $why . PHP_EOL);
    exit(1);
};

$context = stream_context_create();
if ($offerTls) {
    // A throwaway self-signed certificate; the test's mailer does not verify it.
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$key instanceof OpenSSLAsymmetricKey) {
        $fail('could not make a key: ' . openssl_error_string());
    }
    $signingKey = $key; // openssl_csr_new() takes its key by reference
    $request = openssl_csr_new(['commonName' => '127.0.0.1'], $signingKey, ['digest_alg' => 'sha256']);
    if (!$request instanceof OpenSSLCertificateSigningRequest) {
        $fail('could not make a certificate request: ' . openssl_error_string());
    }
    $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']);
    $certificatePem = '';
    $keyPem = '';
    if (
        $certificate === false
        || !openssl_x509_export($certificate, $certificatePem)
        || !openssl_pkey_export($key, $keyPem)
        || !is_string($certificatePem)
        || !is_string($keyPem)
    ) {
        $fail('could not make a certificate: ' . openssl_error_string());
    }
    $certificateFile = tempnam(sys_get_temp_dir(), 'xoauth2-smtp-');
    if ($certificateFile === false || file_put_contents($certificateFile, $certificatePem . $keyPem) === false) {
        $fail('could not write the certificate');
    }
    stream_context_set_option($context, 'ssl', 'local_cert', $certificateFile);
    register_shutdown_function(static function () use ($certificateFile): void {
        unlink($certificateFile);
    });
}

$server = stream_socket_server(
    'tcp://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context,
);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}" . PHP_EOL);
    exit(1);
}
$address = stream_socket_get_name($server, false);
if ($address === false) {
    fwrite(STDERR, 'could not read the listening address' . PHP_EOL);
    exit(1);
}
// Write past any output buffer, so the test sees the port before the accept wait starts
fwrite(STDOUT, 'port ' . substr($address, strrpos($address, ':') + 1) . PHP_EOL);
fflush(STDOUT);

// Allow for slow CI runners, where coverage tooling loads in this process too
$conn = stream_socket_accept($server, 30);
if ($conn === false) {
    fwrite(STDERR, 'no client connected' . PHP_EOL);
    exit(1);
}
stream_set_timeout($conn, 5);

$say = static function (string $line) use ($conn): void {
    fwrite($conn, $line . "\r\n");
    fflush($conn);
};
$report = static function (string $line): void {
    fwrite(STDOUT, $line . PHP_EOL);
    fflush(STDOUT);
};

$say('220 fixture ESMTP');
$inData = false;
$tlsOn = false;
while (($line = fgets($conn)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($inData) {
        if ($line === '.') {
            $inData = false;
            $report('message accepted');
            $say('250 2.0.0 OK');
        }
        continue;
    }
    $verb = strtoupper(strtok($line, ' ') ?: '');
    if ($verb === 'EHLO') {
        $say('250-fixture');
        if ($offerTls && !$tlsOn) {
            $say('250-STARTTLS');
        }
        $say('250 AUTH XOAUTH2');
    } elseif ($verb === 'STARTTLS') {
        if (!$offerTls) {
            $say('502 5.5.1 Command not implemented');
            continue;
        }
        $say('220 2.0.0 Ready to start TLS');
        if (stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
            fwrite(STDERR, 'TLS handshake failed' . PHP_EOL);
            exit(1);
        }
        $tlsOn = true;
        $report('tls on');
    } elseif ($verb === 'AUTH') {
        try {
            $given = Base64::decode(substr($line, strlen('AUTH XOAUTH2 ')), true);
        } catch (\RangeException) {
            $given = null;
        }
        if (str_starts_with(strtoupper($line), 'AUTH XOAUTH2 ') && $given === $expected) {
            $report('auth ok');
            $say('235 2.7.0 Authentication successful');
        } else {
            $report('auth refused');
            $say('535 5.7.3 Authentication unsuccessful');
        }
    } elseif ($verb === 'MAIL') {
        $report('from ' . trim(substr($line, strlen('MAIL FROM:')), '<>'));
        $say('250 2.1.0 OK');
    } elseif ($verb === 'RCPT') {
        $report('to ' . trim(substr($line, strlen('RCPT TO:')), '<>'));
        $say('250 2.1.5 OK');
    } elseif ($verb === 'DATA') {
        $inData = true;
        $say('354 Start mail input');
    } elseif ($verb === 'QUIT') {
        $say('221 2.0.0 Bye');
        break;
    } else {
        $say('250 OK');
    }
}
// @codeCoverageIgnoreEnd
