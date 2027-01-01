<?php

/**
 * Saving a change to a repeating appointment as Current or Future in the appointment editor
 * changes the series and saves the replacement together, or neither.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RepeatSeriesSplitSaveTest extends TestCase
{
    private const SERIES = 'RepeatSeriesSplit series';
    private const REPLACEMENT = 'RepeatSeriesSplit replacement';
    private const PATIENT = 990413;
    private const PROVIDERS = [990421, 990422];
    /** A key no real appointments share. */
    private const MULTIPLE = 990413;
    /** The series repeats every Monday from this one. */
    private const FIRST = '2031-03-03';
    private const LAST = '2031-06-30';
    private const CHANGED = '2031-03-17';

    /** The script a saved editor closes itself with. */
    private const CLOSED = " dlgclose();\n</script>";

    private string $baseUrl = '';
    private Client $http;
    private string $csrfToken = '';
    private ?string $multiSetting = null;

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client(['verify' => false, 'http_errors' => false, 'cookies' => new CookieJar(), 'timeout' => 30]);
        $setting = QueryUtils::fetchSingleValue("SELECT gl_value FROM globals WHERE gl_name = 'select_multi_providers'", 'gl_value');
        $this->multiSetting = is_string($setting) ? $setting : '0';
        $this->removeRows();
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $login = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => 'admin', 'clearPass' => 'pass', 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        self::assertSame(1, Preg::match('/csrf_token_js\s*=\s*"([0-9a-f]{40})"/', (string) $login->getBody(), $match), 'signed in');
        $this->csrfToken = $match[1] ?? '';
    }

    protected function tearDown(): void
    {
        if ($this->multiSetting === null) {
            return;
        }
        $this->removeRows();
        $this->allowMultipleProviders($this->multiSetting);
    }

    #[Test]
    #[DataProvider('providerModes')]
    public function currentReplacesOneDate(bool $multiple): void
    {
        $eventId = $this->series($multiple);

        $this->assertStringContainsString(self::CLOSED, $this->save($eventId, 'current', $multiple));

        $kept = $this->rows(self::SERIES);
        $this->assertCount($multiple ? 2 : 1, $kept, 'every provider keeps the original series');
        $this->assertSame(array_fill(0, count($kept), '20310310,20310317'), array_column($kept, 'exdate'));
        $this->assertSame(array_fill(0, count($kept), self::LAST), array_column($kept, 'end'));
        $saved = $this->rows(self::REPLACEMENT);
        $this->assertReplacements($saved, $multiple);
        $this->assertSame(array_fill(0, count($saved), 0), array_column($saved, 'recurrtype'));
        $this->assertSame(array_fill(0, count($saved), null), array_column($saved, 'end'));
        // A single appointment gets its Flow Board row, once the split is saved.
        $this->assertSame(array_column($saved, 'eid'), $this->trackedEvents());
    }

    #[Test]
    #[DataProvider('providerModes')]
    public function futureReplacesTheLaterDates(bool $multiple): void
    {
        $eventId = $this->series($multiple);

        $this->assertStringContainsString(self::CLOSED, $this->save($eventId, 'future', $multiple));

        $kept = $this->rows(self::SERIES);
        $this->assertSame(array_fill(0, $multiple ? 2 : 1, '2031-03-16'), array_column($kept, 'end'));
        $saved = $this->rows(self::REPLACEMENT);
        $this->assertReplacements($saved, $multiple);
        $this->assertSame(array_fill(0, count($saved), 1), array_column($saved, 'recurrtype'));
        $this->assertSame(array_fill(0, count($saved), self::LAST), array_column($saved, 'end'));
    }

    #[Test]
    public function futureFromTheFirstDateReplacesAWholeMultipleProviderSeries(): void
    {
        $eventId = $this->series(true);

        $this->assertStringContainsString(self::CLOSED, $this->save($eventId, 'future', true, self::FIRST));

        $this->assertSame([], $this->rows(self::SERIES));
        $this->assertCount(2, $this->rows(self::REPLACEMENT));
    }

    #[Test]
    #[DataProvider('failures')]
    public function aFailedReplacementLeavesTheSeriesUnchanged(string $scope, bool $multiple, string $date): void
    {
        $eventId = $this->series($multiple);
        $before = $this->rows(self::SERIES);
        // For several providers the first replacement is saved and the last one fails.
        QueryUtils::sqlStatementThrowException(
            'CREATE TRIGGER test_series_split_failure BEFORE INSERT ON openemr_postcalendar_events FOR EACH ROW '
            . "BEGIN IF NEW.pc_title = '" . self::REPLACEMENT . "' AND NEW.pc_aid = '" . self::PROVIDERS[$multiple ? 1 : 0] . "' THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected replacement failure'; END IF; END"
        );

        $page = $this->save($eventId, $scope, $multiple, $date);

        $this->assertSame($before, $this->rows(self::SERIES), 'the series keeps its dates');
        $this->assertSame([], $this->rows(self::REPLACEMENT), 'no provider has a replacement');
        $this->assertSame([], $this->trackedEvents(), 'nothing is on the Flow Board');
        $this->assertStringNotContainsString(self::CLOSED, $page, 'the editor does not close as if saved');
    }

    #[Test]
    public function aSaveWithNoProviderLeavesTheSeriesUnchanged(): void
    {
        $eventId = $this->series(true);
        $before = $this->rows(self::SERIES);

        $page = $this->save($eventId, 'current', true, self::CHANGED, []);

        $this->assertSame($before, $this->rows(self::SERIES));
        $this->assertStringNotContainsString(self::CLOSED, $page);
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function providerModes(): array
    {
        return ['one provider' => [false], 'several providers' => [true]];
    }

    /**
     * @return array<string, array{string, bool, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failures(): array
    {
        return [
            'current, one provider' => ['current', false, self::CHANGED],
            'future, one provider' => ['future', false, self::CHANGED],
            'current, several providers' => ['current', true, self::CHANGED],
            'future, several providers' => ['future', true, self::CHANGED],
            'future from the first date, several providers' => ['future', true, self::FIRST],
        ];
    }

    /**
     * @param list<array{eid: int, provider: string, multiple: int, date: string, end: ?string, recurrtype: int, exdate: string}> $saved
     */
    private function assertReplacements(array $saved, bool $multiple): void
    {
        $providers = array_map(strval(...), $multiple ? self::PROVIDERS : [self::PROVIDERS[0]]);
        $this->assertSame($providers, array_column($saved, 'provider'));
        $this->assertSame(array_fill(0, count($providers), self::CHANGED), array_column($saved, 'date'));
        $keys = array_values(array_unique(array_column($saved, 'multiple')));
        $this->assertCount(1, $keys, 'the providers share one key');
        if ($multiple) {
            $this->assertGreaterThan(self::MULTIPLE, $keys[0], 'a new key, not the series one');
        } else {
            $this->assertSame(0, $keys[0]);
        }
    }

    /**
     * Saves the weekly series, one date already excluded, and returns its first row.
     */
    private function series(bool $multiple): int
    {
        $this->allowMultipleProviders($multiple ? '1' : '0');
        $eventIds = [];
        foreach ($multiple ? self::PROVIDERS : [self::PROVIDERS[0]] as $providerId) {
            $eventIds[] = QueryUtils::sqlInsert(
                'INSERT INTO openemr_postcalendar_events (pc_catid, pc_multiple, pc_aid, pc_pid, pc_title, pc_time, pc_eventDate, pc_endDate,'
                . ' pc_duration, pc_recurrtype, pc_recurrspec, pc_startTime, pc_endTime, pc_apptstatus, pc_eventstatus, pc_sharing, pc_facility)'
                . " VALUES (5, ?, ?, ?, ?, NOW(), ?, ?, 900, 1, ?, '09:00:00', '09:15:00', '-', 1, 1, 3)",
                [$multiple ? self::MULTIPLE : 0, (string) $providerId, (string) self::PATIENT, self::SERIES, self::FIRST, self::LAST, serialize([
                    'event_repeat_freq' => '1',
                    'event_repeat_freq_type' => '1',
                    'event_repeat_on_num' => '1',
                    'event_repeat_on_day' => '0',
                    'event_repeat_on_freq' => '0',
                    'exdate' => '20310310',
                ])]
            );
        }
        return $eventIds[0];
    }

    /**
     * Saves the editor as staff would after opening the series on $date, and returns the page.
     *
     * @param list<int>|null $providers the ones selected, or null for the series' own
     */
    private function save(int $eventId, string $scope, bool $multiple, string $date = self::CHANGED, ?array $providers = null): string
    {
        $response = $this->http->post($this->baseUrl . '/interface/main/calendar/add_edit_event.php?' . QueryString::build(['eid' => $eventId]), [
            'form_params' => [
                'csrf_token_form' => $this->csrfToken,
                'form_action' => 'save',
                'recurr_affect' => $scope,
                'selected_date' => $date,
                'event_start_date' => self::FIRST,
                'form_category' => '5',
                'form_title' => self::REPLACEMENT,
                'form_comments' => '',
                'form_pid' => (string) self::PATIENT,
                'form_provider' => $multiple ? $providers ?? self::PROVIDERS : (string) self::PROVIDERS[0],
                'form_date' => $date,
                'form_allday' => '0',
                'form_hour' => '10',
                'form_minute' => '30',
                'form_ampm' => '1',
                'form_duration' => '15',
                'form_repeat' => '1',
                'form_repeat_freq' => '1',
                'form_repeat_type' => '1',
                'form_repeat_exdate' => '',
                'form_enddate' => self::LAST,
                'old_repeats' => '1',
                'form_apptstatus' => '-',
                'form_room' => '',
                'form_prefcat' => '0',
                'facility' => '3',
                'billing_facility' => '3',
            ],
        ]);
        return (string) $response->getBody();
    }

    /**
     * @return list<array{eid: int, provider: string, multiple: int, date: string, end: ?string, recurrtype: int, exdate: string}>
     */
    private function rows(string $title): array
    {
        $rows = [];
        foreach (QueryUtils::fetchRecords('SELECT * FROM openemr_postcalendar_events WHERE pc_title = ? ORDER BY pc_aid', [$title]) as $row) {
            self::assertIsNumeric($row['pc_eid']);
            self::assertIsString($row['pc_aid']);
            self::assertIsNumeric($row['pc_multiple']);
            self::assertIsString($row['pc_eventDate']);
            self::assertIsNumeric($row['pc_recurrtype']);
            self::assertIsString($row['pc_recurrspec']);
            $end = $row['pc_endDate'];
            self::assertTrue($end === null || is_string($end));
            $spec = unserialize($row['pc_recurrspec'], ['allowed_classes' => false]);
            self::assertIsArray($spec);
            self::assertIsString($spec['exdate']);
            $rows[] = [
                'eid' => (int) $row['pc_eid'],
                'provider' => $row['pc_aid'],
                'multiple' => (int) $row['pc_multiple'],
                'date' => $row['pc_eventDate'],
                'end' => $end,
                'recurrtype' => (int) $row['pc_recurrtype'],
                'exdate' => $spec['exdate'],
            ];
        }
        return $rows;
    }

    /**
     * @return list<int> the appointments on the Flow Board for the test's patient
     */
    private function trackedEvents(): array
    {
        $eventIds = QueryUtils::fetchTableColumn('SELECT eid FROM patient_tracker WHERE pid = ? ORDER BY eid', 'eid', [self::PATIENT]);
        return array_map(intval(...), array_values(array_filter($eventIds, is_numeric(...))));
    }

    private function allowMultipleProviders(string $value): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE globals SET gl_value = ? WHERE gl_name = 'select_multi_providers'", [$value]);
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TRIGGER IF EXISTS test_series_split_failure');
        QueryUtils::sqlStatementThrowException(
            'DELETE e FROM patient_tracker_element e INNER JOIN patient_tracker t ON t.id = e.pt_tracker_id WHERE t.pid = ?',
            [self::PATIENT]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_tracker WHERE pid = ?', [self::PATIENT]);
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title IN (?, ?)', [self::SERIES, self::REPLACEMENT]);
    }
}
