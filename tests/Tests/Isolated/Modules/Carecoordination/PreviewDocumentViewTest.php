<?php

/**
 * Verify that rendering the terminal view leaves the document preview intact.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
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
        $config = require dirname(__DIR__, 5) . '/interface/modules/zend_modules/module/Carecoordination/config/module.config.php';
        self::assertIsArray($config);
        $viewManager = $config['view_manager'] ?? null;
        self::assertIsArray($viewManager);
        $paths = $viewManager['template_path_stack'] ?? null;
        self::assertIsArray($paths);
        $templatePath = $paths['carecoordination'] ?? null;
        self::assertIsString($templatePath);

        $resolver = new TemplatePathStack();
        $resolver->addPath($templatePath);
        $path = $resolver->resolve('carecoordination/encountermanager/preview-document');

        // The controller writes the preview or error message before returning a terminal view.
        self::assertFileExists($path);
        self::assertSame('', file_get_contents($path));
    }
}
