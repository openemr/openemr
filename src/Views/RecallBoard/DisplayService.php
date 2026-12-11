<?php

/**
 * Recall Board Display Service
 *
 * Thin rendering adapter: parses request/options, builds view model via
 * RecallBoardPresenter, and renders the recall board template.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2024-2026 OpenEMR <dev@open-emr.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Views\RecallBoard;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\OEGlobalsBag;

class DisplayService
{
    private readonly string $rcb_selectors;
    private readonly string $rcb_facility;
    private readonly string $rcb_provider;

    public function __construct(
        mixed $rcb_selectors = 'block',
        mixed $rcb_facility = '',
        mixed $rcb_provider = '',
        private readonly ?RecallBoardPresenter $presenter = null
    ) {
        $this->rcb_selectors = is_scalar($rcb_selectors) ? (string) $rcb_selectors : 'block';
        $this->rcb_facility = is_scalar($rcb_facility) ? (string) $rcb_facility : '';
        $this->rcb_provider = is_scalar($rcb_provider) ? (string) $rcb_provider : '';
    }

    /**
     * Render the recall board.
     *
     * @param array<string,mixed>|null $request Optional request data (defaults to the current request)
     */
    public function display_recalls(?array $request = null): string
    {
        $request ??= CurrentRequest::get()->request->all();
        $presenter = $this->presenter ?? new RecallBoardPresenter();
        $viewModel = $presenter->buildBoardViewModel($request, [
            'rcb_selectors' => $this->rcb_selectors,
            'rcb_facility' => $this->rcb_facility,
            'rcb_provider' => $this->rcb_provider,
        ]);
        $viewModel['datetimepicker_init_js'] = $this->datetimepickerInitJs();

        return ServiceContainer::getTwig()->render('recall_board/board.html.twig', $viewModel);
    }

    private function datetimepickerInitJs(): string
    {
        ob_start();
        $datetimepicker_timepicker = false;
        $datetimepicker_showseconds = false;
        $datetimepicker_formatInput = true;
        require(OEGlobalsBag::getInstance()->getString('srcdir') . '/js/xl/jquery-datetimepicker-2-5-4.js.php');
        $output = ob_get_clean();
        return is_string($output) ? $output : '';
    }
}
