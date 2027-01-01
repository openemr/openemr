<?php

/**
 * Folded-panel geometry for a windowed statement. Coordinates are inches.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class StatementEnvelopeGeometry
{
    public function __construct(
        public float $pageW,
        public float $pageH,
        public float $panel,
        public float $left,
        public StatementWindowBox $returnWindow,
        public StatementWindowBox $to,
    ) {
    }
}
