<?php

/**
 * Verify that rendering the terminal view leaves the document preview intact.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\Carecoordination;

use Laminas\View\Resolver\TemplatePathStack;
use PHPUnit\Framework\TestCase;

final class PreviewDocumentViewTest extends TestCase
{
    public function testPreviewTemplateAddsNoOutputToTheControllerResponse(): void
    {
        /** @var array{view_manager: array{template_path_stack: array{carecoordination: string}}} $config */
        $config = require dirname(__DIR__, 5) . '/interface/modules/zend_modules/module/Carecoordination/config/module.config.php';
        $resolver = new TemplatePathStack();
        $resolver->addPath($config['view_manager']['template_path_stack']['carecoordination']);
        $path = $resolver->resolve('carecoordination/encountermanager/preview-document');

        // The controller writes the preview or error message before returning a terminal view.
        self::assertFileExists($path);
        self::assertSame('', file_get_contents($path));
    }
}
