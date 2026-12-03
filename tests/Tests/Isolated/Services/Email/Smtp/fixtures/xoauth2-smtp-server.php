<?php

/**
 * Child-process fixture: a one-connection SMTP server that only accepts AUTH XOAUTH2.
 *
 * Listens on a free local port and prints "port <n>". The first argument is
 * the XOAUTH2 string (before base64) that signs in; anything else gets 535.
 * Prints "auth ok" or "auth refused", "from <address>", "to <address>" and
 * "message accepted" as the client gets that far.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// @codeCoverageIgnoreStart
// This script runs in a child process, which coverage does not instrument.
$expected = $argv[1] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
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
        $say('250 AUTH XOAUTH2');
    } elseif ($verb === 'AUTH') {
        $given = base64_decode(substr($line, strlen('AUTH XOAUTH2 ')), true);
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
