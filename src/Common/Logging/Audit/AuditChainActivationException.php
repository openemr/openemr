<?php

/**
 * Thrown when a new audit chain epoch was committed but audit-chain.key could not be activated.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

final class AuditChainActivationException extends \RuntimeException
{
    public function __construct(
        public readonly AuditChainEpoch $epoch,
        public readonly string $archivedFile,
        \Throwable $previous,
    ) {
        parent::__construct(
            sprintf(
                'Audit chain epoch %s was committed, but activating audit-chain.key from %s failed.',
                $epoch->number,
                $archivedFile,
            ),
            0,
            $previous,
        );
    }
}
