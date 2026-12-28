<?php

/**
 * Isolated tests for the viewer URL of PatientDocumentTreeViewFilterEvent
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use HTML_TreeNode;
use OpenEMR\Events\PatientDocuments\PatientDocumentTreeViewFilterEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class PatientDocumentTreeViewFilterEventTest extends TestCase
{
    public function testThereIsNoViewerUrlUnlessAListenerNamesOne(): void
    {
        $this->assertNull((new PatientDocumentTreeViewFilterEvent())->getViewerUrl());
    }

    public function testTheViewerUrlIsSeparateFromTheLinkAndTheEventsOfTheTreeNode(): void
    {
        $event = new PatientDocumentTreeViewFilterEvent();
        $event->setHtmlTreeNode(new HTML_TreeNode(['text' => 'Summary', 'link' => '/stock-view']));

        $this->assertSame($event, $event->setViewerUrl('/viewer?docId=7'));

        $this->assertSame('/viewer?docId=7', $event->getViewerUrl());
        $this->assertSame('/stock-view', $event->getHtmlTreeNode()->link);
        $this->assertSame([], $event->getHtmlTreeNode()->events);
    }

    public function testAListenerCanTakeTheViewerUrlBack(): void
    {
        $event = new PatientDocumentTreeViewFilterEvent();
        $event->setViewerUrl('/viewer?docId=7');
        $event->setViewerUrl(null);

        $this->assertNull($event->getViewerUrl());
    }
}
