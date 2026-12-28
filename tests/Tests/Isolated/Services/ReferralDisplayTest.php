<?php

/**
 * Where referrals stand, as the referral pages show it: ReferralDisplay (#14710).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Twig\TwigExtension;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ReferralDisplay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ReferralDisplayTest extends TestCase
{
    private const TODAY = '2026-10-19';

    /** @var array<string, array{present: bool, value: mixed}> */
    private array $globals = [];

    protected function setUp(): void
    {
        $bag = OEGlobalsBag::getInstance();
        foreach (['disable_translation'] as $key) {
            $this->globals[$key] = ['present' => $bag->has($key), 'value' => $bag->get($key)];
        }
        // xl() reaches for the translation tables unless this is set
        $bag->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        $bag = OEGlobalsBag::getInstance();
        foreach ($this->globals as $key => $original) {
            if ($original['present']) {
                $bag->set($key, $original['value']);
                continue;
            }
            $bag->remove($key);
            unset($GLOBALS[$key]);
        }
    }

    /**
     * @param array<int, array<string, ?string>> $referrals what ReferralService::getReferral() would find, by transaction id
     * @param list<int|list<int>> $asked the ids looked up, one by one or as a list
     * @param array<int, ?string> $taskStatuses what ReferralService::getTaskStatuses() would find, by transaction id
     */
    private function display(array $referrals = [], array &$asked = [], array $taskStatuses = []): ReferralDisplay
    {
        $find = static function (int $transactionId) use ($referrals, &$asked): ?array {
            $asked[] = $transactionId;
            return $referrals[$transactionId] ?? null;
        };
        $findTaskStatuses = static function (array $transactionIds) use ($taskStatuses, &$asked): array {
            $asked[] = $transactionIds;
            return array_filter($taskStatuses, static fn(int $id): bool => in_array($id, $transactionIds, true), ARRAY_FILTER_USE_KEY);
        };
        // Mid-afternoon: a referral is overdue by days, counted from midnight.
        $clock = new FrozenClock(new \DateTimeImmutable(self::TODAY . ' 15:30:00'));
        return new ReferralDisplay(self::twig(), $find, $findTaskStatuses, $clock, 14);
    }

    /** Built like TwigContainer::getTwig(), without the kernel. */
    private static function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 4) . '/templates']), ['autoescape' => false]);
        $twig->addExtension(new TwigExtension(OEGlobalsBag::getInstance()));
        return $twig;
    }

    /** Markup with its whitespace between tags dropped, to compare. */
    private static function squeeze(string $html): string
    {
        return trim((string)preg_replace('/>\s+</', '><', (string)preg_replace('/\s+/', ' ', $html)));
    }

    public function testTheTransactionPageShowsASavedReferralsStatus(): void
    {
        $asked = [];
        $display = $this->display([42 => ['task_status' => 'accepted', 'reply_date' => null, 'refer_date' => '2026-01-01']], $asked);

        $this->assertSame(
            '<div class="col-sm-12 mt-3" id="referral_status"><strong>Status:</strong> Accepted <span class="text-danger">Overdue</span></div>',
            self::squeeze($display->forTransactionPage('LBTref', '42'))
        );
        $this->assertSame([42], $asked);
    }

    public function testTheStatusBlockShowsTheReSendButtonOnlyWhenAsked(): void
    {
        $display = $this->display([42 => ['task_status' => 'rejected', 'reply_date' => null, 'refer_date' => '2026-10-10']]);

        $this->assertStringNotContainsString('referral_resend_form', $display->forTransactionPage('LBTref', 42));
        $this->assertSame(
            '<div class="col-sm-12 mt-3" id="referral_status"><strong>Status:</strong> Rejected <button type="submit" form="referral_resend_form" class="btn btn-secondary btn-sm ml-2">Re-send</button></div>',
            self::squeeze($display->forTransactionPage('LBTref', 42, true))
        );
    }

    public function testTheReSendFormPostsWhatTheEntryPointReads(): void
    {
        $this->assertSame(
            '<form id="referral_resend_form" method="post" action="resend_referral.php" onsubmit="return top.restoreSession()">'
                . '<input type="hidden" name="csrf_token_form" value="a&quot;token" />'
                . '<input type="hidden" name="transid" value="42" />'
                . '<input type="hidden" name="task" value="task-uuid" />'
                . '</form>',
            self::squeeze($this->display()->resendForm(42, 'task-uuid', 'a"token'))
        );
    }

    /**
     * @return array<string, array{mixed, mixed, ?string, list<int>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function resendLookups(): array
    {
        return [
            'a saved referral' => ['LBTref', 42, 'task-uuid', [42]],
            'its id as text' => ['LBTref', '42', 'task-uuid', [42]],
            'a referral with nothing to re-send' => ['LBTref', 43, null, [43]],
            'another transaction type' => ['LBTptreq', 42, null, []],
            'a new referral, not saved yet' => ['LBTref', 0, null, []],
        ];
    }

    /**
     * @param list<int> $expectedAsked
     */
    #[DataProvider('resendLookups')]
    public function testOnlyASavedReferralIsAskedAboutAReSend(mixed $formId, mixed $transactionId, ?string $expected, array $expectedAsked): void
    {
        $asked = [];
        $find = static function (int $id) use (&$asked): ?string {
            $asked[] = $id;
            return $id === 42 ? 'task-uuid' : null;
        };
        $display = new ReferralDisplay(self::twig(), clock: new FrozenClock(new \DateTimeImmutable(self::TODAY)), overdueDays: 14, findResendableTask: $find);

        $this->assertSame($expected, $display->resendableTask($formId, $transactionId));
        $this->assertSame($expectedAsked, $asked);
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function notASavedReferral(): array
    {
        return [
            'another transaction type' => ['LBTptreq', 42],
            'a new referral, not saved yet' => ['LBTref', ''],
            'no id' => ['LBTref', null],
            'id 0' => ['LBTref', 0],
        ];
    }

    #[DataProvider('notASavedReferral')]
    public function testTheTransactionPageShowsNothingElse(mixed $formId, mixed $transactionId): void
    {
        $asked = [];
        $this->assertSame('', $this->display([], $asked)->forTransactionPage($formId, $transactionId));
        $this->assertSame([], $asked, 'nothing is looked up');
    }

    public function testTheTransactionPageShowsNothingForAReferralItCannotFind(): void
    {
        $this->assertSame('', $this->display()->forTransactionPage('LBTref', 42));
    }

    /**
     * The list's referrals have their fields already (getTransByPid()); one lookup finds all their
     * Task statuses.
     */
    public function testTheTransactionsListHasAStatusCellForReferralsOnly(): void
    {
        $asked = [];
        $display = $this->display([], $asked, [7 => null, 9 => 'accepted']);
        $transactions = [
            ['id' => '7', 'title' => 'LBTref', 'reply_date' => '2026-10-12', 'refer_date' => '2026-10-01'],
            ['id' => '8', 'title' => 'LBTptreq'],
            ['id' => '9', 'title' => 'LBTref', 'refer_date' => '2026-10-01'],
        ];

        $statuses = $display->taskStatuses($transactions);
        $this->assertSame('<td> Replied </td>', self::squeeze($display->transactionCell($transactions[0], $statuses)));
        $this->assertSame('<td></td>', self::squeeze($display->transactionCell($transactions[1], $statuses)));
        $this->assertSame('<td> Accepted <span class="text-danger">Overdue</span></td>', self::squeeze($display->transactionCell($transactions[2], $statuses)));
        $this->assertSame([[7, 9]], $asked, 'one lookup, of the referrals, and none per row');
    }

    public function testATransactionsListWithoutReferralsLooksNothingUp(): void
    {
        $asked = [];
        $this->assertSame([], $this->display([], $asked)->taskStatuses([['id' => '8', 'title' => 'LBTptreq'], 'not a row']));
        $this->assertSame([], $asked);
    }

    public function testTheReportHasAStatusCellFromItsRow(): void
    {
        $this->assertSame(
            '<td> Open <span class="text-danger">Overdue</span></td>',
            self::squeeze($this->display()->reportCell(['task_status' => null, 'reply_date' => '', 'refer_date' => '2026-10-05']))
        );
        $this->assertSame(
            '<td> Completed </td>',
            self::squeeze($this->display()->reportCell(['task_status' => 'completed', 'reply_date' => null, 'refer_date' => '2026-01-01']))
        );
    }

    public function testTheShowChoiceIsOpenOverdueOrAll(): void
    {
        $this->assertSame('open', ReferralDisplay::show('open'));
        $this->assertSame('overdue', ReferralDisplay::show('overdue'));
        $this->assertSame('', ReferralDisplay::show(''));
        $this->assertSame('', ReferralDisplay::show('OPEN'));
        $this->assertSame('', ReferralDisplay::show('closed'));
    }

    public function testTheShowFilterSelectsTheChoice(): void
    {
        $html = self::squeeze($this->display()->showFilter('overdue'));
        $this->assertStringStartsWith("<td class='col-form-label'> Show: </td><td><select name='form_show' id='form_show' class='form-control'>", $html);
        $this->assertStringContainsString("<option value=''>All</option><option value='open'>Open, from any date</option><option value='overdue' selected>Overdue, from any date</option>", $html);
        $this->assertStringNotContainsString('selected', self::squeeze($this->display()->showFilter('')));
    }

    /**
     * Open and overdue referrals can be old ones, so under those Show choices the report fetches every
     * Referral Date up to To, not just those since From (the first of the year by default).
     */
    public function testTheWorklistsLookBeforeTheFromDate(): void
    {
        $this->assertSame('', ReferralDisplay::fromDate('overdue', '2026-01-01'));
        $this->assertSame('', ReferralDisplay::fromDate('open', '2026-01-01'), 'an open referral can be from last year too');
        $this->assertSame('2026-01-01', ReferralDisplay::fromDate('', '2026-01-01'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, mixed, bool}>
     */
    public static function rows(): array
    {
        $open = ['task_status' => 'accepted', 'reply_date' => null, 'refer_date' => '2026-10-15', 'facility_id' => '3'];
        $overdue = ['refer_date' => '2026-10-01'] + $open;
        $replied = ['reply_date' => '2026-10-16'] + $open;
        $noFacility = ['facility_id' => null] + $open;
        // row, show, facility => listed
        return [
            'all, any facility' => [$replied, '', '', true],
            'open: an open one' => [$open, 'open', '', true],
            'open: a replied one' => [$replied, 'open', '', false],
            'overdue: an overdue one' => [$overdue, 'overdue', '', true],
            'overdue: an open one not yet overdue' => [$open, 'overdue', '', false],
            'its facility' => [$open, '', '3', true],
            'another facility' => [$open, '', '4', false],
            'its facility, compared loosely' => [$open, '', '3.0', true],
            'a facility, and the row has none' => [$noFacility, '', '3', false],
            'no facility (0): the row has one' => [$open, '', '0', false],
            'no facility (0): the row has none' => [$noFacility, '', '0', true],
            'no facility (0): the row has facility 0' => [['facility_id' => '0'] + $open, '', '0', true],
            'no facility (0): the row has facility 0, as an int' => [['facility_id' => 0] + $open, '', '0', true],
            'its facility, as an int' => [['facility_id' => 3] + $open, '', '3', true],
            'its facility but not open' => [$replied, 'open', '3', false],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('rows')]
    public function testTheReportKeepsRowsUnderItsFilters(array $row, string $show, mixed $facility, bool $listed): void
    {
        $this->assertSame($listed, $this->display()->keeps($row, $show, $facility));
    }

    public function testTheReportSaysTheRecipientsOrganizationElseTheirName(): void
    {
        $this->assertSame('Valley Clinic', ReferralDisplay::referTo(['organization' => 'Valley Clinic', 'referer_to' => 'Ana Ruiz']));
        $this->assertSame('Ana Ruiz', ReferralDisplay::referTo(['organization' => '', 'referer_to' => 'Ana Ruiz']));
        $this->assertSame('Ana Ruiz', ReferralDisplay::referTo(['organization' => null, 'referer_to' => 'Ana Ruiz']));
        $this->assertSame('0', ReferralDisplay::referTo(['organization' => '0', 'referer_to' => 'Ana Ruiz']));
        $this->assertSame('', ReferralDisplay::referTo(['organization' => null, 'referer_to' => null]), 'no longer in the address book');
    }
}
