<?php

/**
 * Checks that patient values substituted into a document template stay
 * inside the attribute or text they were placed in, and that the form
 * controls the renderer builds come through intact.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\DocumentTemplates;

use Dom\Element;
use Dom\HTMLDocument;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\DocumentTemplates\DocumentTemplateRender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentTemplateRenderValueContextTest extends TestCase
{
    private const PUBPID = 'doc-template-value-context-test';

    private int $pid = 0;

    protected function setUp(): void
    {
        $this->deletePatient();
        $pid = QueryUtils::fetchSingleValue('SELECT MAX(pid) + 1 AS next_pid FROM patient_data', 'next_pid');
        $this->pid = is_numeric($pid) ? (int) $pid : 1;
    }

    protected function tearDown(): void
    {
        $this->deletePatient();
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function quotedNameProvider(): array
    {
        return [
            'double-quoted event handler' => ['x" onmouseover="alert(1)'],
            'double-quoted class' => ['x" class="added'],
            'single-quoted class' => ["x' class='added"],
        ];
    }

    #[DataProvider('quotedNameProvider')]
    public function testValueStaysInsideItsAttribute(string $fname): void
    {
        $this->seedPatient(fname: $fname, city: 'Springfield');

        $html = $this->render('<p><span title="{PatientName}">x</span><b title=\'{PatientName}\'>y</b> {City}</p>');
        $document = $this->parse($html);

        foreach (['span', 'b'] as $selector) {
            $element = $document->querySelector($selector);
            self::assertInstanceOf(Element::class, $element);
            self::assertSame(['title'], $this->attributeNames($element));
            self::assertSame($fname . ' Doe', $element->getAttribute('title'));
        }
        self::assertStringContainsString('Springfield', $document->body->textContent ?? '');
    }

    public function testLinkKeepsOnlyAllowedSchemes(): void
    {
        $this->seedPatient(fname: 'javascript:alert(1)', city: 'Springfield');

        $html = $this->render('<p><a href="{PatientName}">a</a><a href="https://example.com/?city={City}">b</a></p>');
        $links = $this->parse($html)->querySelectorAll('a');

        self::assertCount(2, $links);
        $first = $links->item(0);
        $second = $links->item(1);
        self::assertInstanceOf(Element::class, $first);
        self::assertInstanceOf(Element::class, $second);
        self::assertStringStartsNotWith('javascript:', strtolower($first->getAttribute('href') ?? ''));
        self::assertSame('https://example.com/?city=Springfield', $second->getAttribute('href'));
    }

    public function testRendererFormControlsSurvive(): void
    {
        $this->seedPatient(fname: 'Ann', city: 'Springfield');

        $document = $this->parse($this->render('<p>{PatientName} {TextInput} {CheckMark} {TextBox}</p>'));

        $input = $document->querySelector('input.templateInput[type="text"][name="text_input0"]');
        $checkbox = $document->querySelector('input.checkMark[type="checkbox"][name="check0"]');
        $textarea = $document->querySelector('textarea.templateInput[name="text_area0"]');
        self::assertInstanceOf(Element::class, $input);
        self::assertInstanceOf(Element::class, $checkbox);
        self::assertInstanceOf(Element::class, $textarea);
        self::assertStringContainsString('Ann', $document->body->textContent ?? '');
    }

    private function render(string $template): string
    {
        return (new DocumentTemplateRender($this->pid, 1))->doRender(null, $template);
    }

    private function parse(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
    }

    /**
     * @return list<string>
     */
    private function attributeNames(Element $element): array
    {
        $names = [];
        foreach ($element->attributes as $attribute) {
            $names[] = $attribute->name;
        }
        return $names;
    }

    private function seedPatient(string $fname, string $city): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO patient_data (pid, pubpid, fname, mname, lname, city) VALUES (?, ?, ?, ?, ?, ?)',
            [$this->pid, self::PUBPID, $fname, '', 'Doe', $city]
        );
    }

    private function deletePatient(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::PUBPID]);
    }
}
