<?php

/**
 * Isolated coverage for document email attachment helpers on C_Document.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers;

use C_Document;
use Document;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[Group('isolated')]
final class CDocumentEmailAttachmentIsolatedTest extends TestCase
{
    private C_Document&MockObject $controller;

    private ReflectionMethod $resolveMethod;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 4) . '/controllers/C_Document.class.php';

        $this->controller = $this->getMockBuilder(C_Document::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['assign'])
            ->getMock();
        $this->resolveMethod = new ReflectionMethod(C_Document::class, 'resolveEmailAttachment');
    }

    public function testResolveEmailAttachmentReturnsPlaintextPayload(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('get_data')->willReturn("phase2-plaintext\n");
        $document->method('get_url_file')->willReturn('/path/to/report.pdf');
        $document->method('get_mimetype')->willReturn('application/pdf');

        $resolved = $this->resolveMethod->invoke($this->controller, $document);

        self::assertSame(
            [
                'contents' => "phase2-plaintext\n",
                'filename' => 'report.pdf',
                'mimetype' => 'application/pdf',
            ],
            $resolved,
        );
    }

    public function testResolveEmailAttachmentReturnsNullForEmptyData(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('get_data')->willReturn(false);

        self::assertNull($this->resolveMethod->invoke($this->controller, $document));
    }

    public function testResolveEmailAttachmentReturnsNullForNonStringData(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('get_data')->willReturn(null);

        self::assertNull($this->resolveMethod->invoke($this->controller, $document));
    }

    public function testResolveEmailAttachmentFallsBackFilenameAndMime(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('get_data')->willReturn('bytes');
        $document->method('get_url_file')->willReturn('');
        $document->method('get_name')->willReturn('');
        $document->method('get_mimetype')->willReturn('');

        $resolved = $this->resolveMethod->invoke($this->controller, $document);

        self::assertSame(
            [
                'contents' => 'bytes',
                'filename' => 'document.bin',
                'mimetype' => 'application/octet-stream',
            ],
            $resolved,
        );
    }

    public function testResolveEmailAttachmentUsesDocumentNameWhenUrlFileEmpty(): void
    {
        $document = $this->createMock(Document::class);
        $document->method('get_data')->willReturn('bytes');
        $document->method('get_url_file')->willReturn('');
        $document->method('get_name')->willReturn('/stored/notes.txt');
        $document->method('get_mimetype')->willReturn('text/plain');

        $resolved = $this->resolveMethod->invoke($this->controller, $document);

        self::assertIsArray($resolved);
        self::assertSame('notes.txt', $resolved['filename']);
        self::assertSame('text/plain', $resolved['mimetype']);
    }

    public function testDocumentSendRejectsEmptyEmail(): void
    {
        $this->controller->expects($this->once())
            ->method('assign')
            ->with(
                'process_result',
                $this->stringContains('empty or invalid'),
            );

        $this->controller->document_send(
            '',
            'body',
            'contents',
            'file.txt',
            'text/plain',
            'Patient Name',
        );
    }

    public function testDocumentSendRejectsEmptyAttachment(): void
    {
        $this->controller->expects($this->once())
            ->method('assign')
            ->with(
                'process_result',
                $this->stringContains('attachment was empty'),
            );

        $this->controller->document_send(
            'patient@example.com',
            'body',
            '',
            'file.txt',
            'text/plain',
            'Patient Name',
        );
    }
}
