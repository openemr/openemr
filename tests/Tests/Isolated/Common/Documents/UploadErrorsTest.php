<?php

/**
 * Isolated tests for UploadErrors.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Documents;

use OpenEMR\Common\Documents\UploadErrors;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class UploadErrorsTest extends TestCase
{
    private function errors(): UploadErrors
    {
        return new UploadErrors(static fn(string $s): string => $s);
    }

    public function testNoErrorsGiveAnEmptyString(): void
    {
        $this->assertSame('', $this->errors()->text());
    }

    public function testEachFileKeepsItsOwnLine(): void
    {
        $e = $this->errors();
        $e->uploadFailed(1, 'first.pdf', false);
        $e->contentTypeNotPermitted('application/x-dosexec', 'second.exe');
        $e->mimeTypeNotFound('third.bin');
        $this->assertSame(
            "Error number: 1 occurred while uploading file named: first.pdf\n"
            . "The system does not permit uploading files with MIME content type - application/x-dosexec (second.exe).\n"
            . "Unable to discover mimetype, so did not upload third.bin.\n",
            $e->text()
        );
    }

    public function testAContentTypeThatCannotBeReadIsReportedAsNotFound(): void
    {
        $e = $this->errors();
        $e->contentTypeNotPermitted(false, 'odd.bin');
        $this->assertSame("Unable to discover mimetype, so did not upload odd.bin.\n", $e->text());
    }

    public function testAFailedDicomZipIsReported(): void
    {
        $e = $this->errors();
        $e->dicomZipFailed();
        $this->assertSame("The folder of DICOM images could not be zipped, so it was not uploaded.\n", $e->text());
    }

    public function testAnEmptyFileAddsTheSizeLine(): void
    {
        $e = $this->errors();
        $e->uploadFailed(0, 'empty.txt', true);
        $this->assertSame(
            "Error number: 0 occurred while uploading file named: empty.txt\n"
            . "The system does not permit uploading files of with size 0.\n",
            $e->text()
        );
    }

    public function testAMessageWithoutANewlineIsEndedWithOne(): void
    {
        $e = $this->errors();
        $e->add('first');
        $e->add('second');
        $this->assertSame("first\nsecond\n", $e->text());
    }

    public function testAMessageThatAlreadyEndsWithANewlineIsNotDoubled(): void
    {
        $e = $this->errors();
        $e->add("first\n");
        $e->add('second');
        $this->assertSame("first\nsecond\n", $e->text());
    }

    public function testPluginMessageEndsWithANewlineBeforeTheNextFilesErrorIsAppended(): void
    {
        $e = $this->errors();
        $e->addIfText('plugin failed on a.pdf');
        $e->uploadFailed(4, 'b.pdf', false);
        $this->assertSame(
            "plugin failed on a.pdf\nError number: 4 occurred while uploading file named: b.pdf\n",
            $e->text()
        );
    }

    public function testPluginResultsThatAreNotTextAreIgnored(): void
    {
        $e = $this->errors();
        $e->addIfText(null);
        $e->addIfText(false);
        $e->addIfText(true);
        $e->addIfText('');
        $this->assertSame('', $e->text());
    }

    public function testDecryptionFailedNamesTheFile(): void
    {
        $e = $this->errors();
        $e->decryptionFailed('secret.pdf');
        $this->assertSame('Unable to decrypt the file with the given passphrase, so did not upload secret.pdf.' . chr(10), $e->text());
    }

    public function testTheTranslationFunctionIsUsed(): void
    {
        $e = new UploadErrors(static fn(string $s): string => strtoupper($s));
        $e->mimeTypeNotFound('a.bin');
        $this->assertSame("UNABLE TO DISCOVER MIMETYPE, SO DID NOT UPLOAD a.bin.\n", $e->text());
    }
}
