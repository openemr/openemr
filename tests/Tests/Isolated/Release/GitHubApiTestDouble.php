<?php

/**
 * Subclass with the retry loop's two test seams overridden:
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Release;

use OpenEMR\Release\GitHubApi;
use Symfony\Component\Process\Process;

/**
 * Subclass with the retry loop's two test seams overridden:
 * createProcess() fabricates a Process whose runtime behavior is
 * pre-configured (via Process::fromShellCommandline against a canned
 * printf/exit); backoff() records the call without sleeping.
 *
 * Kept in the same file to avoid a two-file split for a single test's
 * fixture — mirrors the ExtractChangelogSectionCliTest / SummaryCliTest
 * convention of self-contained isolated tests. Not exported.
 */
final class GitHubApiTestDouble extends GitHubApi
{
    public int $backoffCalls = 0;

    /** @var list<int> */
    public array $backoffAttempts = [];

    /** @var list<list<string>> */
    public array $capturedCommands = [];

    /**
     * @param list<array{exit: int, out: string, err: string}|array{timeout: true}> $responses
     */
    public function __construct(string $repo, int $maxAttempts, private array $responses)
    {
        parent::__construct($repo, $maxAttempts);
    }

    /**
     * @param list<string> $command
     */
    protected function createProcess(array $command): Process
    {
        $this->capturedCommands[] = $command;

        $response = array_shift($this->responses);
        if ($response === null) {
            throw new \LogicException(
                'GitHubApiTestDouble ran out of pre-configured responses; test setup mismatch',
            );
        }

        // Timeout scenario — return a real Process configured with an
        // absurdly small timeout against a sleep, so run() actually throws
        // ProcessTimedOutException. Not overridable via subclass because
        // Process::run() is @final. Uses `sleep 60` since a 0.05s timeout
        // will always trip before sleep completes.
        if (isset($response['timeout'])) {
            $timeoutProcess = Process::fromShellCommandline('sleep 60');
            $timeoutProcess->setTimeout(0.05);
            return $timeoutProcess;
        }

        // Fabricate a Process whose ->run() will exhibit the configured
        // exit code + stdout + stderr. Uses fromShellCommandline so we
        // can compose the three via a small `printf ...; printf ... 1>&2;
        // exit N` script — no dependency on gh, jq, or a network. The
        // resulting Process is a real subprocess; the retry loop can't
        // tell the difference between this and a real gh invocation.
        $shell = sprintf(
            'printf %%s %s; printf %%s %s 1>&2; exit %d',
            escapeshellarg($response['out']),
            escapeshellarg($response['err']),
            $response['exit'],
        );
        return Process::fromShellCommandline($shell);
    }

    protected function backoff(int $attempt): void
    {
        $this->backoffCalls++;
        $this->backoffAttempts[] = $attempt;
    }
}
