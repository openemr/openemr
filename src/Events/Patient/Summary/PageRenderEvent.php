<?php

/**
 * Sent while a patient page other than the Dashboard renders (Demographics, Notes), so a
 * module can add content above or below that page's cards.
 *
 * Listeners echo their HTML, as with the Dashboard's PatientDemographics\RenderEvent, and
 * check getPageId() to choose a page. The Dashboard keeps sending that event; this one
 * covers the pages that cards moved to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Patient\Summary;

use Symfony\Contracts\EventDispatcher\Event;

final class PageRenderEvent extends Event
{
    /**
     * Above the cards in the page's main column.
     */
    public const EVENT_BEFORE_CARDS = 'patient.summary.page.render.before_cards';

    /**
     * Below the cards in the page's main column.
     */
    public const EVENT_AFTER_CARDS = 'patient.summary.page.render.after_cards';

    /**
     * The Demographics page's id.
     */
    public const PAGE_DEMOGRAPHICS = 'core.patient_demographics';

    /**
     * The Notes page's id.
     */
    public const PAGE_NOTES = 'core.patient_notes';

    public function __construct(
        private readonly string $pageId,
        private readonly int $pid,
    ) {
    }

    /**
     * The page's OemrUI page id, PAGE_DEMOGRAPHICS or PAGE_NOTES.
     */
    public function getPageId(): string
    {
        return $this->pageId;
    }

    public function getPid(): int
    {
        return $this->pid;
    }
}
