<?php

/**
 * One envelope window, measured in inches from the top of the folded panel.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class StatementWindowBox
{
    public function __construct(
        public float $top,
        public float $h,
        public float $w,
        public float $left,
    ) {
    }

    public function withLeft(float $left): self
    {
        return new self($this->top, $this->h, $this->w, $left);
    }
}
