<?php

/**
 * AdminController form_id mutation tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF {

    use OpenEMR\Services\LBF\Controller\AdminController;
    use PHPUnit\Framework\TestCase;

    final class AdminControllerTest extends TestCase
    {
        /**
         * POST mutations keep a posted active LBF and reject empty or retired ids.
         */
        public function testMutationFormIdKeepsOnlyActivePostedLayouts(): void
        {
            $active = ['LBFecho', 'LBFecg'];
            $this->assertSame('LBFecho', AdminController::mutationFormId('LBFecho', $active));
            $this->assertSame('', AdminController::mutationFormId('LBFold', $active));
            $this->assertSame('', AdminController::mutationFormId('', $active));
        }

        /**
         * A saved rule opens the editor again. The address is not the POST.
         */
        public function testEditorLocationLeavesThePost(): void
        {
            $url = AdminController::editorLocation(
                '/app/lbf-statements/rules',
                'LBFecho',
                'rule'
            );
            $this->assertSame(
                '/app/lbf-statements/rules?form_id=LBFecho&notice=rule',
                $url
            );
            $this->assertSame('', AdminController::noticeText('other'));
        }

        public function testEmptyDobSkipsAgeAtDeath(): void
        {
            $page = (string) file_get_contents(dirname(__DIR__, 5) . '/interface/patient_file/encounter/encounter_top.php');
            $this->assertStringContainsString("\$dobYmd === '' ? '' : \$text(oeFormatAge(\$dobYmd, \$diedOn))", $page);
        }

        public function testEditingARuleKeepsAStoredFallbackMissingFromTheEditor(): void
        {
            $js = (string) file_get_contents(dirname(__DIR__, 5) . '/public/js/lbf-statements/admin.js');
            $this->assertStringContainsString("keepStoredFallback(rule.source_field_id_2 || '', rule.source_field_id || '')", $js);
            $this->assertStringContainsString('data-stored-fallback', $js);
        }
    }
}
