<?php

/**
 * Regression tests for 999 rejection highlighting.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

final class Edih999RejectionHighlightTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/htmlspecialchars.inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_segments.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_parse.php';
    }

    /**
     * @return array<array-key, array{callable(array<mixed>, string, string=): string, string}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function viewProvider(): array
    {
        return [
            '837' => ['edih_837_text', 'CLM*1'],
            '271' => ['edih_271_text', 'NM1*PR*2'],
            '278' => ['edih_278_text', 'NM1*X3*2'],
        ];
    }

    /** @param callable(array<mixed>, string, string=): string $renderer */
    #[DataProvider('viewProvider')]
    public function testIk3SegmentIdHighlightsTheRejectedSegment(callable $renderer, string $rejected): void
    {
        $segments = ['ST*837*0001', 'BHT*0019*00*ABC', $rejected, 'SE*4*0001'];
        $err = '1234567890001*IK3*' . explode('*', $rejected)[0] . '*3*2010*8';

        $html = $renderer($segments, '*', $err);

        $this->assertMatchesRegularExpression("/class='bterr'[^>]*>" . preg_quote($rejected, '/') . '/', $html);
    }

    public function testNoErrorDoesNotHighlightSegments(): void
    {
        $html = edih_837_text(['ST*837*0001', 'CLM*1', 'SE*3*0001'], '*');

        $this->assertStringNotContainsString("class='bterr'", $html);
    }

    public function testMalformedIk3DoesNotCrashOrFalseHighlight(): void
    {
        $html = edih_278_text(['ST*278*0001', 'NM1*X3*2', 'SE*3*0001'], '*', '1234567890001*IK3');

        $this->assertStringNotContainsString("class='bterr'", $html);
    }
    /** @param callable(array<mixed>, string, string=): string $renderer */
    #[DataProvider('viewProvider')]
    public function testLongAndPaddedTransactionsAndEnvelopeBoundary(callable $renderer, string $rejected): void
    {
        $segments = ['ST*837*12345', 'BHT*first', 'SE*3*12345',
            'ST*837*000012345', 'BHT*second', 'SE*3*000012345', 'GE*1*1', 'IEA*1*123456789'];
        $html = $renderer($segments, '*', '12345678912345*IK3*BHT*2*SE*3*GE*4*IEA*5');
        self::assertStringContainsString("class='bterr'>BHT*first", $html);
        self::assertStringContainsString("class='bterr'>SE*3*12345", $html);
        self::assertStringNotContainsString("class='bterr'>BHT*second", $html);
        self::assertStringNotContainsString("class='bterr'>GE*", $html);
        self::assertStringNotContainsString("class='bterr'>IEA*", $html);
    }

    /** @param callable(array<mixed>, string, string=): string $renderer */
    #[DataProvider('viewProvider')]
    public function testLeadingZeroFallbackAndTransactionIsolation(callable $renderer, string $rejected): void
    {
        $segments = ['ST*837*00000001', 'BHT*first', 'SE*3*00000001',
            'ST*837*0002', 'BHT*second', 'SE*3*0002'];
        $html = $renderer($segments, '*', '1234567890001*IK3*BHT*2');
        self::assertStringContainsString("class='bterr'>BHT*first", $html);
        self::assertStringNotContainsString("class='bterr'>BHT*second", $html);
    }

    /** @param callable(array<mixed>, string, string=): string $renderer */
    #[DataProvider('viewProvider')]
    public function testEnvelopeRowsAfterMatchingTransactionAreNotHighlighted(callable $renderer, string $rejected): void
    {
        $segments = ['ST*837*0001', 'BHT*first', 'SE*3*0001', 'GE*1*1', 'IEA*1*123456789'];
        $html = $renderer($segments, '*', '1234567890001*IK3*SE*3*GE*4*IEA*5');
        self::assertStringContainsString("class='bterr'>SE*3*0001", $html);
        self::assertStringNotContainsString("class='bterr'>GE*", $html);
        self::assertStringNotContainsString("class='bterr'>IEA*", $html);
    }

    /** @param callable(array<mixed>, string, string=): string $renderer */
    #[DataProvider('viewProvider')]
    public function testOnlyMatchingInterchangeIsHighlighted(callable $renderer, string $rejected): void
    {
        $isa = 'ISA*00*x*00*x*ZZ*x*ZZ*x*240101*1200*^*00501*';
        $segments = [$isa . '123456789', 'ST*837*0001', 'BHT*first', 'SE*3*0001',
            $isa . '987654321', 'ST*837*0001', 'BHT*second', 'SE*3*0001'];
        $html = $renderer($segments, '*', '9876543210001*IK3*BHT*2');
        self::assertStringNotContainsString("class='bterr'>BHT*first", $html);
        self::assertStringContainsString("class='bterr'>BHT*second", $html);
    }

    // The existing CSV reader uses the deprecated default fgetcsv escape argument.
    #[IgnoreDeprecations]
    public function testProducerToParser(): void
    {
        $site = sys_get_temp_dir() . '/edih999_' . bin2hex(random_bytes(6));
        mkdir($site . '/documents/edi/history/log', 0777, true);
        mkdir($site . '/documents/edi/history/csv', 0777, true);
        file_put_contents($site . '/documents/edi/history/csv/claims_f837.csv', '');
        $bag = \OpenEMR\Core\OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $oldSite = $bag->get('OE_SITE_DIR');
        $bag->set('OE_SITE_DIR', $site);
        try {
            $source = new class {
                public string $trace = '987654321';

                /** @return array<string, string> */
                public function edih_delimiters(): array
                {
                    return ['e' => '*', 's' => ':'];
                }
                public function edih_filename(): string
                {
                    return 'fake.999';
                }
                /** @return list<string> */
                public function edih_segments(): array
                {
                    return ['AK2*837*00000001', 'IK3*BHT*2*2010*8', 'IK5*R'];
                }
                /** @return array<string, mixed> */
                public function edih_envelopes(): array
                {
                    return ['ISA' => ['123456789' => ['date' => '20240101']],
                    'GS' => [['icn' => '123456789', 'type' => '999', 'date' => '20240101']],
                    'ST' => [['icn' => '123456789', 'start' => 0, 'count' => 3, 'trace' => $this->trace]]];
                }
            };
            $data = edih_997_csv_data($source);
            self::assertIsArray($data['123456789']);
            self::assertIsArray($data['123456789']['claim']);
            self::assertIsArray($data['123456789']['claim'][0]);
            $err = $data['123456789']['claim'][0]['err_seg'];
            self::assertIsString($err);
            self::assertSame('98765432100000001*IK3*BHT*2', $err);
            self::assertSame('1234567890001', $data['123456789']['claim'][0]['Trace']);
            self::assertSame(['2'], edih_errseg_parse($err)['err'] ?? []);
            $isa = 'ISA*00*x*00*x*ZZ*x*ZZ*x*240101*1200*^*00501*987654321';
            $segments = [$isa, 'ST*837*00000001', 'BHT*test', 'SE*3*00000001',
            'ST*837*0001', 'BHT*other', 'SE*3*0001'];
            foreach (['edih_837_text', 'edih_271_text', 'edih_278_text'] as $renderer) {
                $html = $renderer($segments, '*', $err);
                self::assertStringContainsString("class='bterr'>BHT*test", $html);
                self::assertStringNotContainsString("class='bterr'>BHT*other", $html);
            }
            self::assertStringContainsString("class='bterr'>BHT*test", edih_277_text($segments, '*', '', $err));
            $source->trace = '';
            $untraced = edih_997_csv_data($source);
            self::assertIsArray($untraced['123456789']);
            self::assertIsArray($untraced['123456789']['claim']);
            self::assertIsArray($untraced['123456789']['claim'][0]);
            $unknownErr = $untraced['123456789']['claim'][0]['err_seg'];
            self::assertIsString($unknownErr);
            self::assertSame('         00000001*IK3*BHT*2', $unknownErr);
            self::assertStringNotContainsString("class='bterr'>BHT*test", edih_837_text($segments, '*', $unknownErr));
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $oldSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            unlink($site . '/documents/edi/history/csv/claims_f837.csv');
            foreach (glob($site . '/documents/edi/history/log/*') ?: [] as $log) {
                unlink($log);
            }
            foreach (['/documents/edi/history/log', '/documents/edi/history/csv', '/documents/edi/history', '/documents/edi', '/documents', ''] as $dir) {
                rmdir($site . $dir);
            }
        }
    }
}
