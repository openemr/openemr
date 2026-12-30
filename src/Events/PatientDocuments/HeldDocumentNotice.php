<?php

/**
 * Sends a document's created notice now, or holds it until its caller's transaction commits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\PatientDocuments;

final class HeldDocumentNotice
{
    private bool $holding = false;

    private ?\Closure $held = null;

    /**
     * Holds the next notice until release(), for a caller that stores the document inside its own
     * transaction: listeners are told once it commits, and never about a document that rolled back.
     */
    public function hold(): void
    {
        $this->holding = true;
    }

    /**
     * Sends the notice now, or keeps it while held.
     *
     * @param \Closure(): void $notice
     */
    public function send(\Closure $notice): void
    {
        if ($this->holding) {
            $this->held = $notice;
            return;
        }
        $notice();
    }

    /** Sends the held notice, once, and stops holding; does nothing when none was held. */
    public function release(): void
    {
        $notice = $this->held;
        $this->held = null;
        $this->holding = false;
        if ($notice !== null) {
            $notice();
        }
    }
}
