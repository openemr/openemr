<?php

/**
 * Values the encounter tab sends to the left-nav shell.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

final readonly class EncounterShellSync
{
    public function __construct(
        public string $name,
        public string $pid,
        public string $pubpid,
        public string $dobLine,
        public bool $hasPicture,
        public string $encounterId,
        public string $encounterWhen,
    ) {
    }

    /**
     * @return array{
     *   name: string,
     *   pid: string,
     *   pubpid: string,
     *   dobLine: string,
     *   hasPicture: bool,
     *   encounterId: string,
     *   encounterWhen: string
     * }
     */
    public function context(): array
    {
        return [
            'name' => $this->name,
            'pid' => $this->pid,
            'pubpid' => $this->pubpid,
            'dobLine' => $this->dobLine,
            'hasPicture' => $this->hasPicture,
            'encounterId' => $this->encounterId,
            'encounterWhen' => $this->encounterWhen,
        ];
    }
}
