<?php

/**
 * The patient's Notes page: Messages (patient notes), Patient Reminders, Disclosures and
 * Amendments, which used to sit on the Dashboard. Messages, Patient Reminders and Disclosures
 * load their contents after the page, from the same fragment scripts the Dashboard used.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class NotesPageController
{
    /**
     * @param \Closure(string, string, string=, string|list<string>=): bool $aclCheck
     *        AclMain::aclCheckCore: section, value, user ('' for the current one), return value(s)
     * @param list<string> $hiddenCards the cards the site hides (HiddenCards::forSite())
     * @param \Closure(string): bool $initiallyCollapsed whether the user left a card collapsed, by element id
     */
    public function __construct(
        private Environment $twig,
        private PatientPageChrome $chrome,
        private int $pid,
        private EventDispatcherInterface $dispatcher,
        private OEGlobalsBag $globals,
        private \Closure $aclCheck,
        private string $csrfToken,
        private array $hiddenCards,
        private \Closure $initiallyCollapsed,
    ) {
    }

    public function render(): Response
    {
        $hiddenCards = $this->hiddenCards;
        $mainCards = [];
        $sideCards = [];
        $fragments = [];

        if ($this->can('notes')) {
            $id = 'pnotes_ps_expand';
            $mainCards[] = new CardView('patient/card/loader.html.twig', array_merge([
                'title' => xl('Messages'),
                'id' => $id,
                'btnLabel' => 'Edit',
                'btnLink' => 'pnotes_full.php?form_active=1',
                'initiallyCollapsed' => ($this->initiallyCollapsed)($id),
                'linkMethod' => 'html',
                'bodyClass' => 'notab',
                'auth' => $this->can('notes', 'write'),
            ], CardView::injections($this->dispatcher, 'note')));
            $fragments[] = ['url' => 'pnotes_fragment.php', 'target' => $id, 'embedded' => false, 'restoreSession' => false];
        }

        if (
            $this->can('reminder')
            && $this->globals->getBoolean('enable_cdr')
            && $this->globals->getBoolean('enable_cdr_prw')
            && !in_array('card_patientreminders', $hiddenCards, true)
        ) {
            $id = 'patient_reminders_ps_expand';
            $sideCards[] = new CardView('patient/card/loader.html.twig', array_merge([
                'title' => xl('Patient Reminders'),
                'id' => $id,
                'initiallyCollapsed' => ($this->initiallyCollapsed)($id),
                'btnLabel' => 'Edit',
                'btnLink' => '../reminder/patient_reminders.php?mode=simple&patient_id=' . urlencode((string) $this->pid),
                'linkMethod' => 'html',
                'bodyClass' => 'notab collapse show',
                'auth' => $this->can('reminder', 'write'),
            ], CardView::injections($this->dispatcher, 'reminder')));
            $fragments[] = ['url' => 'patient_reminders_fragment.php', 'target' => $id, 'embedded' => false, 'restoreSession' => true];
        }

        if ($this->can('disclosure') && !in_array('card_disclosure', $hiddenCards, true)) {
            $id = 'disclosures_ps_expand';
            $sideCards[] = new CardView('patient/card/loader.html.twig', array_merge([
                'title' => xl('Disclosures'),
                'id' => $id,
                'initiallyCollapsed' => ($this->initiallyCollapsed)($id),
                'btnLabel' => 'Edit',
                'btnLink' => 'disclosure_full.php',
                'linkMethod' => 'html',
                'bodyClass' => 'notab collapse show',
                'auth' => $this->can('disclosure', 'write') || $this->can('disclosure', 'addonly'),
            ], CardView::injections($this->dispatcher, 'disclosure')));
            $fragments[] = ['url' => 'disc_fragment.php', 'target' => $id, 'embedded' => false, 'restoreSession' => false];
        }

        if (
            $this->globals->getBoolean('amendments')
            && $this->can('amendment')
            && !in_array('card_amendments', $hiddenCards, true)
        ) {
            $id = 'amendments_ps_expand';
            $sideCards[] = new CardView('patient/card/amendments.html.twig', array_merge([
                'title' => xl('Amendments'),
                'id' => $id,
                'initiallyCollapsed' => ($this->initiallyCollapsed)($id),
                'btnLabel' => 'Edit',
                'btnLink' => $this->globals->getWebRoot() . '/interface/patient_file/summary/list_amendments.php?id=' . urlencode((string) $this->pid),
                'linkMethod' => 'html',
                'bodyClass' => 'notab collapse show',
                'auth' => ($this->aclCheck)('patients', 'amendment', '', ['write', 'addonly']),
                'amendments' => QueryUtils::fetchRecords(
                    'SELECT * FROM amendments WHERE pid = ? ORDER BY amendment_date DESC',
                    [$this->pid]
                ),
            ], CardView::injections($this->dispatcher, 'amendment')));
        }

        // Cards modules add to the Notes section follow Messages.
        $mainCards = [
            ...$mainCards,
            ...(new SectionCards($this->dispatcher, $this->aclCheck))->views(SectionEvent::NOTES),
        ];

        return new Response($this->twig->render('patient/summary/notes_page.html.twig', [
            'pageTitle' => xl('Notes'),
            'chrome' => $this->chrome,
            'pageConfig' => PatientCardPageConfig::build($this->csrfToken, $fragments),
            'mainCards' => $mainCards,
            'sideCards' => $sideCards,
        ]));
    }

    /**
     * The patients/$value ACL, at an optional return value such as 'write'.
     */
    private function can(string $value, string $returnValue = ''): bool
    {
        return ($this->aclCheck)('patients', $value, '', $returnValue);
    }
}
