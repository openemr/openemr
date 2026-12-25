<?php

/**
 * Lets a test that runs as root start an OpenEMR CLI script in a child process.
 *
 * RootCliGuard refuses root, and PHPUnit runs as root in CI containers and the docker dev stack.
 * Dropping to the web server's user keeps the guard on, as cron does in production.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Support;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;

final class WebUserCommand
{
    /** The apache image's web user, then the nginx image's. */
    private const WEB_USERS = ['apache', 'www-data'];

    /**
     * @param list<string> $command
     * @return list<string> the same command unless the test is root, then one that runs it as the web user
     */
    public static function wrap(array $command): array
    {
        if (self::output(['id', '-u']) !== '0') {
            // @codeCoverageIgnoreStart
            // Defensive — CI runs PHPUnit as root.
            return $command;
            // @codeCoverageIgnoreEnd
        }
        // The owner of the source tree doesn't tell: CI mounts it from the host.
        foreach (self::WEB_USERS as $user) {
            if (self::output(['id', '-u', $user]) !== null) {
                // -p keeps the environment, which holds HOME, PATH and the MYSQL_* settings.
                return ['su', '-p', '-s', '/bin/sh', $user, '-c', implode(' ', array_map(escapeshellarg(...), $command))];
            }
        }
        // @codeCoverageIgnoreStart
        // Defensive — every CI image has one of these users.
        return $command;
        // @codeCoverageIgnoreEnd
    }

    /**
     * The docker images lack the posix extension, so ask id.
     *
     * @param list<string> $command
     */
    private static function output(array $command): ?string
    {
        $process = new Process($command);
        try {
            $process->run();
            // @codeCoverageIgnoreStart
            // Defensive — every CI image has the id command.
        } catch (ProcessExceptionInterface) {
            return null;
            // @codeCoverageIgnoreEnd
        }
        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }
}
