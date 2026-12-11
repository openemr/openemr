<?php

/**
 * Add/Edit Recall Form
 *
 * Thin rendering adapter: builds view model via RecallBoardPresenter and
 * renders the add/edit recall form template.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2017-2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Views\RecallBoard;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\OEGlobalsBag;

class AddRecallForm
{
    public function __construct(private readonly ?RecallBoardPresenter $presenter = null)
    {
    }

    /**
     * Render the add/edit recall form.
     *
     * @param string|int $pid
     * @param array<string,mixed> $result_pat
     * @param array<string,mixed>|null $request
     */
    public function display_add_recall($pid = 'new', array $result_pat = [], ?int $userid = null, ?array $request = null): string
    {
        $request ??= CurrentRequest::get()->request->all();
        if (!isset($request['recall_pid']) && $pid !== 'new') {
            $request['recall_pid'] = $pid;
        }
        $presenter = $this->presenter ?? new RecallBoardPresenter();
        $viewModel = $presenter->buildAddRecallViewModel($request, $result_pat, $userid);
        $viewModel['pid'] = $request['recall_pid'] ?? $pid;
        $viewModel['datetimepicker_init_js'] = $this->datetimepickerInitJs();

        return ServiceContainer::getTwig()->render('recall_board/add_form.html.twig', $viewModel);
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
