<?php

/**
 * The patient's Demographics page: the cards that used to sit in the Dashboard's primary
 * section (Demographics, Billing, Insurance and any a module adds there), with Patient Portal,
 * ID Card / Photos and Delete Patient beside them.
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
use OpenEMR\Patient\Cards\BillingViewCard;
use OpenEMR\Patient\Cards\DemographicsViewCard;
use OpenEMR\Patient\Cards\InsuranceViewCard;
use OpenEMR\Patient\Cards\PortalCard;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class DemographicsPageController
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
        private DemographicsRecords $records,
        private EventDispatcherInterface $dispatcher,
        private Request $request,
        private OEGlobalsBag $globals,
        private \Closure $aclCheck,
        private bool $canDeletePatient,
        private bool $rightJustifyLabels,
        private string $csrfToken,
        private string $optionsScript,
        private array $hiddenCards,
        private \Closure $initiallyCollapsed,
    ) {
    }

    public function render(): Response
    {
        return new Response($this->twig->render('patient/summary/demographics_page.html.twig', [
            'pageTitle' => xl('Demographics'),
            'chrome' => $this->chrome,
            'pageConfig' => PatientCardPageConfig::build($this->csrfToken, []),
            'optionsScript' => $this->optionsScript,
            'demFontSize' => self::demographicsFontSize(),
            'rightJustifyLabels' => $this->rightJustifyLabels,
            'mainCards' => $this->mainCards(),
            'sideCards' => $this->sideCards(),
        ]));
    }

    /**
     * Cards modules add to the Demographics section, then Demographics, Billing and Insurance.
     *
     * @return list<CardView>
     */
    private function mainCards(): array
    {
        $records = $this->records;
        $cards = [new DemographicsViewCard($records->patient, $records->employer, ['dispatcher' => $this->dispatcher])];
        if (!$this->globals->getBoolean('hide_billing_widget')) {
            $billingNote = $records->patient['billing_note'] ?? '';
            $cards[] = new BillingViewCard($this->pid, $records->insuranceCompany, $billingNote, $records->primaryInsurance, ['dispatcher' => $this->dispatcher]);
        }
        if (!in_array('card_insurance', $this->hiddenCards, true)) {
            $cards[] = new InsuranceViewCard($this->pid, $this->request, ['dispatcher' => $this->dispatcher]);
        }

        return (new SectionCards($this->dispatcher, $this->aclCheck))->views(SectionEvent::DEMOGRAPHICS, $cards);
    }

    /**
     * Patient Portal / API Access, ID Card / Photos and Delete Patient.
     *
     * @return list<CardView>
     */
    private function sideCards(): array
    {
        $cards = [];

        if ($this->externalAccessEnabled()) {
            $portal = new PortalCard($this->pid, $this->dispatcher, $this->globals);
            $cards[] = new CardView($portal->getTemplateFile(), CardView::merged([
                'card' => $portal,
                'title' => $portal->getTitle(),
                'id' => $portal->getIdentifier() . '_expand',
                'auth' => true,
                'linkMethod' => 'html',
                'initiallyCollapsed' => $portal->isInitiallyCollapsed(),
                'card_bg_color' => $portal->getBackgroundColorClass(),
                'card_text_color' => $portal->getTextColorClass(),
                'forceAlwaysOpen' => !$portal->canCollapse(),
                'btnLabel' => false,
                'btnLink' => '#',
            ], $portal->getTemplateVariables()));
        }

        $photoCategory = $this->globals->getString('patient_photo_category_name');
        $idCardCategory = $this->globals->getString('patient_id_category_name');
        $images = [
            ...$this->images($photoCategory, null),
            ...($idCardCategory !== '' ? $this->images($idCardCategory, 3) : []),
        ];
        if ($images !== []) {
            $id = 'photos_ps_expand';
            $cards[] = new CardView('patient/card/photo.html.twig', array_merge([
                'title' => xl('ID Card / Photos'),
                'id' => $id,
                'initiallyCollapsed' => ($this->initiallyCollapsed)($id),
                'auth' => false,
                'pid' => $this->pid,
                'images' => $images,
                'thumbnails' => $this->globals->getBoolean('generate_doc_thumb'),
            ], CardView::injections($this->dispatcher, 'patient_photo')));
        }

        $cards[] = new CardView('patient/partials/delete.html.twig', [
            'isAdmin' => $this->canDeletePatient,
            'allowPatientDelete' => $this->globals->getBoolean('allow_pat_delete'),
            'csrf' => $this->csrfToken,
            'pid' => $this->pid,
        ]);

        return $cards;
    }

    private function externalAccessEnabled(): bool
    {
        return $this->globals->getBoolean('portal_onsite_two_enable')
            || $this->globals->getBoolean('rest_fhir_api')
            || $this->globals->getBoolean('rest_api')
            || $this->globals->getBoolean('rest_portal_api');
    }

    /**
     * The patient's documents in a category (by name, newest first), to show as images.
     *
     * @return list<array{docId: int, category: string, name: string, viewable: bool}>
     */
    private function images(string $category, ?int $limit): array
    {
        if ($category === '') {
            return [];
        }

        $sql = "SELECT d.id, d.name FROM documents AS d
            JOIN categories_to_documents AS cd ON cd.document_id = d.id
            JOIN categories AS c ON c.id = cd.category_id
            WHERE c.name LIKE ? AND d.foreign_id = ? AND d.deleted = 0
            ORDER BY d.date DESC";
        $binds = [$category, $this->pid];
        if ($limit !== null) {
            $sql .= ' LIMIT ?';
            $binds[] = $limit;
        }

        $images = [];
        foreach (QueryUtils::fetchRecords($sql, $binds) as $row) {
            $docId = $row['id'] ?? null;
            if (!is_numeric($docId)) {
                continue;
            }
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $images[] = [
                'docId' => (int) $docId,
                'category' => $category,
                'name' => $name,
                'viewable' => in_array($extension, ['png', 'jpg', 'jpeg', 'bmp'], true),
            ];
        }

        return $images;
    }

    /**
     * The Demographics layout's font size override, in rem, or null for the theme's size.
     */
    private static function demographicsFontSize(): ?float
    {
        // The layout-wide properties are the row with an empty group id.
        $size = QueryUtils::fetchSingleValue(
            "SELECT grp_size FROM layout_group_properties WHERE grp_form_id = 'DEM' AND grp_group_id = ''",
            'grp_size'
        );
        if (!is_numeric($size) || (float) $size <= 0) {
            return null;
        }

        return round(round((float) $size * 1.333333) * 0.0625, 2);
    }
}
