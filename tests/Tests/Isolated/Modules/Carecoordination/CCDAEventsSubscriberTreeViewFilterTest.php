<?php

/**
 * Isolated CCDAEventsSubscriber::onPatientDocumentTreeViewFilter Test
 *
 * The real listener opens a CCDA, CCD or CCR in the Carecoordination viewer. It changes the onClick event of the
 * tree node and names the viewer URL; it leaves the link of the node alone. The Folders view of the Documents page
 * has no tree node and opens the viewer URL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\Carecoordination;

use Carecoordination\Listener\CCDAEventsSubscriber;
use Carecoordination\Model\CcdaGenerator;
use HTML_TreeNode;
use OpenEMR\Events\PatientDocuments\PatientDocumentTreeViewFilterEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class CCDAEventsSubscriberTreeViewFilterTest extends TestCase
{
    private const VIEWER_PATH = '/interface/modules/zend_modules/public/encountermanager/previewDocument?docId=42';

    public static function setUpBeforeClass(): void
    {
        // The Carecoordination classes are loaded by the module, not by the composer autoloader.
        $base = dirname(__DIR__, 5) . '/interface/modules/zend_modules/module/Carecoordination/src/Carecoordination';
        require_once $base . '/Model/CcdaGenerator.php';
        require_once $base . '/Listener/CCDAEventsSubscriber.php';
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ccdaFolderNamesProvider(): array
    {
        return [
            'CCDA' => ['CCDA'],
            'CCD' => ['CCD'],
            'CCR' => ['CCR'],
            'lower case with spaces' => ['  ccda '],
        ];
    }

    private function event(string $categoryName): PatientDocumentTreeViewFilterEvent
    {
        $event = new PatientDocumentTreeViewFilterEvent();
        $event->setDocumentId(42);
        $event->setCategoryInfo(['name' => $categoryName]);
        $event->setHtmlTreeNode(new HTML_TreeNode(['text' => 'Summary', 'link' => '/stock-view']));
        return $event;
    }

    private function subscriber(): CCDAEventsSubscriber
    {
        return new CCDAEventsSubscriber($this->createStub(CcdaGenerator::class));
    }

    #[DataProvider('ccdaFolderNamesProvider')]
    public function testACcdaIsOpenedInTheViewerAndTheLinkIsLeftAlone(string $categoryName): void
    {
        $event = $this->subscriber()->onPatientDocumentTreeViewFilter($this->event($categoryName));
        $this->assertInstanceOf(PatientDocumentTreeViewFilterEvent::class, $event);

        $url = $event->getViewerUrl();
        $this->assertNotNull($url);
        $this->assertStringEndsWith(self::VIEWER_PATH, $url);
        $node = $event->getHtmlTreeNode();
        $this->assertSame('/stock-view', $node->link);
        $this->assertArrayHasKey('onClick', $node->events);
        $this->assertIsString($node->events['onClick']);
        $this->assertStringContainsString($url, $node->events['onClick']);
    }

    public function testADocumentInAnotherFolderKeepsTheStockView(): void
    {
        $event = $this->subscriber()->onPatientDocumentTreeViewFilter($this->event('Lab Report'));
        $this->assertInstanceOf(PatientDocumentTreeViewFilterEvent::class, $event);

        $this->assertNull($event->getViewerUrl());
        $node = $event->getHtmlTreeNode();
        $this->assertSame('/stock-view', $node->link);
        $this->assertSame([], $node->events);
    }
}
