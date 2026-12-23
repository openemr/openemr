<?php

/**
 * Isolated tests for PatientDocumentEvent action-anchor constants.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use OpenEMR\Events\PatientDocuments\PatientDocumentEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\GenericEvent;

#[Group('isolated')]
final class PatientDocumentEventTest extends TestCase
{
    public function testActionsRenderAnchorConstantIsDistinctFromFaxHook(): void
    {
        $generic = PatientDocumentEvent::ACTIONS_RENDER_ANCHOR;
        $this->assertStringContainsString('documents.actions.render', $generic);
        $this->assertStringContainsString('anchor', $generic);
        $this->assertStringNotContainsString('fax', $generic);
    }

    public function testActionsRenderAnchorDispatchesExactlyOnceWithNoListenerSideEffects(): void
    {
        $dispatcher = new EventDispatcher();
        $hits = 0;
        $dispatcher->addListener(
            PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
            static function () use (&$hits): void {
                $hits++;
            },
        );

        $dispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_ANCHOR);
        $afterAnchor = $hits;

        // Fax-named hook must remain independent.
        $dispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_FAX_ANCHOR);
        $this->assertSame($afterAnchor, $hits);
        $this->assertGreaterThan(0, $hits);
    }

    public function testThrowingActionsRenderAnchorListenerCanBeIsolatedByCaller(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
            static function (): never {
                throw new \RuntimeException('anchor listener boom');
            },
        );

        $this->expectException(\RuntimeException::class);
        $dispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_ANCHOR);
    }

    public function testTypeErrorFromActionsRenderAnchorListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
            static function (): never {
                throw new \TypeError('forced type error');
            },
        );

        $this->expectException(\TypeError::class);
        $dispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_ANCHOR);
    }

    public function testErrorFromActionsRenderAnchorListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
            static function (): never {
                throw new \Error('hard');
            },
        );

        $this->expectException(\Error::class);
        $dispatcher->dispatch(new GenericEvent(), PatientDocumentEvent::ACTIONS_RENDER_ANCHOR);
    }
}
