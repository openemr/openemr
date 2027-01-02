<?php

/**
 * The chain walk, fed rows instead of the class source.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainChecker;
use OpenEMR\Common\Logging\Audit\AuditChainEpoch;
use OpenEMR\Common\Logging\Audit\AuditChainEpochKind;
use OpenEMR\Common\Logging\Audit\AuditChainFailure;
use OpenEMR\Common\Logging\Audit\AuditChainFailureItem;
use OpenEMR\Common\Logging\Audit\AuditChainReader;
use OpenEMR\Common\Logging\Audit\AuditChainRows;
use OpenEMR\Common\Logging\Audit\AuditChainState;
use PHPUnit\Framework\TestCase;

class AuditChainReaderTest extends TestCase
{
    private const string KEY = 'site-key';

    /**
     * A row with no chain is missing, even when it sits inside the window.
     */
    public function testAnUnchainedRowIsMissing(): void
    {
        $checker = new AuditChainChecker(AuditChain::genesis(), self::KEY);
        $checker->add('12', 'checksum', '');

        $this->assertSame([AuditChainFailure::Missing], $this->kinds($checker));
    }

    /**
     * A link that was not produced from the previous row is a break.
     */
    public function testTheReportAsksForARepeatableSnapshot(): void
    {
        self::assertSame(
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
            AuditChainReader::repeatableReadStatement(),
        );
    }

    public function testARewoundLinkBreaksTheWalk(): void
    {
        $first = AuditChain::link(AuditChain::genesis(), '10', 'sum-10', self::KEY);
        $second = AuditChain::link($first, '11', 'sum-11', self::KEY);
        $checker = new AuditChainChecker(AuditChain::genesis(), self::KEY);
        $checker->add('10', 'sum-10', $first);
        $checker->add('11', 'sum-11', $second);
        $checker->add('12', 'sum-12', $first);

        $this->assertSame([AuditChainFailure::Break], $this->kinds($checker));
    }

    /**
     * An anchor that still matches the stored row is not reported as a deleted tail.
     * A dropped delete trigger can put an older matching anchor back, and this check cannot see that.
     */
    public function testAMatchingAnchorIsNotADeletedTail(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '11', 'sum-11', self::KEY);

        $this->assertFalse(AuditChainChecker::anchorDeleted('11', $chain, $chain));
    }

    /**
     * An anchor that names a row whose stored chain differs was rewound or rewritten.
     */
    public function testAnAnchorThatDoesNotMatchTheRowIsDeleted(): void
    {
        $stored = AuditChain::link(AuditChain::genesis(), '12', 'sum-12', self::KEY);
        $older = AuditChain::link(AuditChain::genesis(), '11', 'sum-11', self::KEY);

        $this->assertTrue(AuditChainChecker::anchorDeleted('12', $older, $stored));
        $this->assertTrue(AuditChainChecker::anchorDeleted('12', $older, null));
    }

    /**
     * A gap inside the window is missing, and a matching anchor is not a deleted tail.
     */
    public function testTheReaderReportsAnUnchainedRowAndKeepsAMatchingAnchor(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '10', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '10', 'max_id' => '10'],
                'MIN(log_id)' => ['min_id' => '10'],
                'log_chain_anchor' => self::anchor('10', $chain),
                'k.linked_after_log_id = ?' => ['chain' => $chain],
            ],
            [
                'c.log_id >= ?' => [['log_id' => '10', 'checksum' => '', 'chain' => $chain]],
                'c.log_id IS NULL' => [['log_id' => '12']],
            ],
        );

        $this->assertSame(
            [AuditChainFailure::Missing],
            $this->readerKinds($rows),
        );
    }

    /**
     * A day with no chained row still has to connect the link before it to the link after it.
     */
    public function testTheReaderLinksAcrossAnEmptyWindow(): void
    {
        $before = AuditChain::link(AuditChain::genesis(), '1', '', self::KEY);
        $after = AuditChain::link(AuditChain::genesis(), '2', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'l.date < ?' => ['log_id' => '1', 'checksum' => '', 'chain' => $before],
                'l.date > ?' => ['log_id' => '2', 'checksum' => '', 'chain' => $after],
            ],
            [
                'c.log_id >= ?' => [
                    ['log_id' => '1', 'checksum' => '', 'chain' => $before],
                    ['log_id' => '2', 'checksum' => '', 'chain' => $after],
                ],
            ],
        );

        $this->assertSame(
            [AuditChainFailure::Break],
            $this->readerKinds($rows),
        );
    }

    /**
     * Two rows before a quiet day stay valid. The row next to the gap
     * is linked from the row before it, not from the start of the chain.
     */
    public function testAnEmptyWindowKeepsTheLinkBeforeTheQuietDay(): void
    {
        $first = AuditChain::link(AuditChain::genesis(), '1', '', self::KEY);
        $second = AuditChain::link($first, '2', '', self::KEY);
        $third = AuditChain::link($second, '3', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'l.date < ?' => ['log_id' => '2', 'checksum' => '', 'chain' => $second],
                'COALESCE(k.linked_after_log_id, c.log_id) < ?' => ['chain' => $first],
                'l.date > ?' => ['log_id' => '3', 'checksum' => '', 'chain' => $third],
            ],
            [
                'c.log_id >= ?' => [
                    ['log_id' => '2', 'checksum' => '', 'chain' => $second],
                    ['log_id' => '3', 'checksum' => '', 'chain' => $third],
                ],
            ],
        );

        $this->assertSame([], $this->readerKinds($rows));
    }

    /**
     * An anchor whose stored chain was replaced is a deleted tail.
     */
    public function testTheReaderReportsARewoundAnchor(): void
    {
        $stored = AuditChain::link(AuditChain::genesis(), '12', '', self::KEY);
        $older = AuditChain::link(AuditChain::genesis(), '11', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '12', 'max_id' => '12'],
                'log_chain_anchor' => self::anchor('12', $older),
                'k.linked_after_log_id = ?' => ['chain' => $stored],
            ],
            [
                'c.log_id >= ?' => [['log_id' => '12', 'checksum' => '', 'chain' => $stored]],
            ],
        );

        $this->assertSame(
            [AuditChainFailure::Anchor],
            $this->readerKinds($rows),
        );
    }


    public function testAMissingAnchorIsReportedWhenAnotherDayHasALink(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '4', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'log_chain_anchor' => null,
            ],
            [],
        );

        $this->assertSame([AuditChainFailure::Anchor], $this->readerKinds($rows));
        unset($chain);
    }

    public function testAGenesisAnchorIsReportedWhenALinkExists(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '4', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '4', 'max_id' => '4'],
                'log_chain_anchor' => self::anchor('0', AuditChain::genesis()),
                'log_id > ?' => ['log_id' => '4'],
            ],
            [
                'c.log_id >= ?' => [['log_id' => '4', 'checksum' => '', 'chain' => $chain]],
            ],
        );

        $this->assertContains(AuditChainFailure::Anchor, $this->readerKinds($rows));
    }

    public function testAnOlderAnchorIsReportedWhenANewerLinkExists(): void
    {
        $older = AuditChain::link(AuditChain::genesis(), '4', '', self::KEY);
        $newer = AuditChain::link($older, '9', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '4', 'max_id' => '9'],
                'log_chain_anchor' => self::anchor('4', $older),
                'k.linked_after_log_id = ?' => ['chain' => $older],
                'log_id > ?' => ['log_id' => '9'],
            ],
            [
                'c.log_id >= ?' => [
                    ['log_id' => '4', 'checksum' => '', 'chain' => $older],
                    ['log_id' => '9', 'checksum' => '', 'chain' => $newer],
                ],
            ],
        );

        $this->assertContains(AuditChainFailure::Anchor, $this->readerKinds($rows));
    }

    public function testAnEmptyWindowWalksTheBoundaryInIdOrder(): void
    {
        $low = AuditChain::link(AuditChain::genesis(), '3', '', self::KEY);
        $mid = AuditChain::link($low, '4', '', self::KEY);
        $high = AuditChain::link($mid, '5', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'l.date < ?' => ['log_id' => '5', 'checksum' => '', 'chain' => $high],
                'l.date > ?' => ['log_id' => '3', 'checksum' => '', 'chain' => $low],
                'COALESCE(k.linked_after_log_id, c.log_id) < ?' => ['chain' => AuditChain::genesis()],
            ],
            [
                'c.log_id >= ?' => [
                    ['log_id' => '3', 'checksum' => '', 'chain' => $low],
                    ['log_id' => '4', 'checksum' => '', 'chain' => $mid],
                    ['log_id' => '5', 'checksum' => '', 'chain' => $high],
                ],
            ],
        );

        $this->assertSame([], $this->readerKinds($rows));
    }

    public function testAVersionFourRowAfterTheFirstLinkIsMissing(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '10', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '10', 'max_id' => '10'],
                'MIN(log_id)' => ['min_id' => '10'],
                'log_chain_anchor' => self::anchor('10', $chain),
                'k.linked_after_log_id = ?' => ['chain' => $chain],
            ],
            [
                'c.log_id >= ?' => [['log_id' => '10', 'checksum' => '', 'chain' => $chain]],
                'c.version <> 6' => [['log_id' => '11']],
            ],
        );

        $this->assertContains(AuditChainFailure::Missing, $this->readerKinds($rows));
    }

    public function testAVersionFiveRowWithNoChainIsMissingWhenNoLinkExists(): void
    {
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'MIN(log_id)' => ['min_id' => null],
            ],
            [
                'c.version = 5' => [['log_id' => '9']],
            ],
        );

        $this->assertSame([AuditChainFailure::Missing], $this->readerKinds($rows));
    }

    public function testAVersionSixRowWithNoLinkIsAWarning(): void
    {
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => null, 'max_id' => null],
                'MIN(log_id)' => ['min_id' => null],
                'c.version = 6' => ['log_id' => '8', 'total' => '3'],
            ],
            [],
        );

        $this->assertSame([AuditChainFailure::Checksum], $this->readerKinds($rows));
    }

    public function testAWalkThatDoesNotAdvanceIsNotAnchored(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '10', '', self::KEY);
        $page = [];
        for ($i = 0; $i < 500; $i++) {
            $page[] = ['log_id' => '10', 'checksum' => '', 'chain' => $chain];
        }
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '10', 'max_id' => '99'],
                'MIN(log_id)' => ['min_id' => '10'],
                'log_chain_anchor' => self::anchor('10', $chain),
                'k.linked_after_log_id = ?' => ['chain' => $chain],
            ],
            [
                'c.log_id >= ?' => $page,
            ],
        );

        $report = AuditChainReader::reportFrom($rows, '2026-01-01', '2026-01-02', self::KEY);
        $kinds = array_map(
            static fn (AuditChainFailureItem $item): AuditChainFailure => $item->kind,
            $report['failures'],
        );
        $this->assertContains(AuditChainFailure::Truncated, $kinds);
        $this->assertFalse($report['anchored']);
    }

    public function testTheGapReadStopsAfterTheMessageBudget(): void
    {
        $checker = new AuditChainChecker(AuditChain::genesis(), self::KEY);
        self::assertSame(21, $checker->remaining());
        for ($i = 0; $i < 20; $i++) {
            $checker->add((string) $i, '', null);
        }
        self::assertSame(1, $checker->remaining());
    }

    public function testAPermissionFailureIsNotAnUpgrade(): void
    {
        $failure = new SqlQueryException('SELECT 1', 'SELECT command denied', 1142, null, 'SELECT command denied');

        self::assertSame(AuditChainFailure::Read, AuditChainReader::kindForQueryFailure($failure));
    }

    public function testAMissingTableIsAnUpgrade(): void
    {
        $failure = new SqlQueryException("SHOW TABLES", "Table 'openemr.log_chain_anchor' doesn't exist", 1146);

        self::assertSame(AuditChainFailure::Upgrade, AuditChainReader::kindForQueryFailure($failure));
    }

    public function testADriverCodeForAMissingTableIsAnUpgrade(): void
    {
        $failure = new SqlQueryException('SHOW TABLES', 'query failed', 1146);

        self::assertSame(AuditChainFailure::Upgrade, AuditChainReader::kindForQueryFailure($failure));
    }

    public function testAnAccountNameContainingAnErrorCodeIsNotAnUpgrade(): void
    {
        $failure = new SqlQueryException(
            'SELECT 1',
            'SELECT command denied to report1146@localhost',
            1142,
            null,
            'SELECT command denied to report1146@localhost',
        );

        self::assertSame(AuditChainFailure::Read, AuditChainReader::kindForQueryFailure($failure));
    }

    public function testAStandaloneMissingTableCodeIsAnUpgrade(): void
    {
        $failure = new SqlQueryException('SHOW TABLES', 'error 1146: table is gone', 0);

        self::assertSame(AuditChainFailure::Upgrade, AuditChainReader::kindForQueryFailure($failure));
    }

    public function testAMismatchShowsTheRecomputedDigest(): void
    {
        $values = ['2026-01-01', 'login'];
        $stored = AuditChain::boundedChecksum(['other']);

        self::assertSame(AuditChain::boundedChecksum($values), AuditChain::digestForDisplay($stored, $values));
        self::assertSame($stored, AuditChain::digestForDisplay($stored, ['other']));
    }

    public function testADeletedLogRowIsNotThePreviousLink(): void
    {
        $orphan = AuditChain::link(AuditChain::genesis(), '2', '', self::KEY);
        $rowChain = AuditChain::link($orphan, '3', '', self::KEY);
        $rows = new readonly class ($orphan, $rowChain) implements AuditChainRows {
            public function __construct(private string $orphan, private string $rowChain)
            {
            }

            public function one(string $sql, array $params): ?array
            {
                if (str_contains($sql, 'MIN(COALESCE(k.linked_after_log_id, c.log_id))')) {
                    return ['min_id' => '3', 'max_id' => '3'];
                }
                if (str_contains($sql, 'log_id <')) {
                    return str_contains($sql, 'INNER JOIN log') ? null : ['chain' => $this->orphan];
                }
                if (str_contains($sql, 'log_chain_anchor')) {
                    return ['log_id' => '3', 'chain' => $this->rowChain, 'mac' => AuditChain::anchorMac('3', $this->rowChain, 'site-key')];
                }
                if (str_contains($sql, 'log_id = ?')) {
                    return ['chain' => $this->rowChain];
                }

                return null;
            }

            public function many(string $sql, array $params): array
            {
                if (str_contains($sql, 'c.log_id >= ?') || str_contains($sql, 'c.log_id > ?')) {
                    return [['log_id' => '3', 'checksum' => '', 'chain' => $this->rowChain]];
                }

                return [];
            }
        };

        $this->assertContains(AuditChainFailure::Break, $this->readerKinds($rows));
    }

    public function testAClearedVersionFiveChainIsStillALink(): void
    {
        $rows = new ScriptedChainRows(
            [
                'anchor' => self::anchor('0', AuditChain::genesis()),
                'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => null,
                'log_chain_anchor' => null,
            ],
            [],
        );

        $this->assertContains(AuditChainFailure::Anchor, $this->readerKinds($rows));
    }

    public function testReportDistinguishesAnEmptyLedgerFromAVerifiedAnchor(): void
    {
        $wiped = AuditChainReader::reportFrom(new ScriptedChainRows([], []), '2026-01-01', '2026-01-02', self::KEY);
        self::assertCount(1, $wiped['failures']);
        self::assertSame(AuditChainFailure::Anchor, $wiped['failures'][0]->kind);

        $empty = AuditChainReader::reportFrom(
            new ScriptedChainRows(['log_chain_anchor' => self::anchor('0', AuditChain::genesis())], []),
            '2026-01-01',
            '2026-01-02',
            self::KEY,
        );
        self::assertSame([], $empty['failures']);
        self::assertFalse($empty['anchored']);

        $chain = AuditChain::link(AuditChain::genesis(), '10', '', self::KEY);
        $anchored = AuditChainReader::reportFrom(
            new ScriptedChainRows(
                [
                    'anchor' => self::anchor('0', AuditChain::genesis()),
                    'MIN(COALESCE(k.linked_after_log_id, c.log_id))' => ['min_id' => '10', 'max_id' => '10'],
                    'MIN(log_id)' => ['min_id' => '10'],
                    'log_chain_anchor' => self::anchor('10', $chain),
                    'k.linked_after_log_id = ?' => ['chain' => $chain],
                ],
                [
                    'c.log_id >= ?' => [['log_id' => '10', 'checksum' => '', 'chain' => $chain]],
                ],
            ),
            '2026-01-01',
            '2026-01-02',
            self::KEY,
        );
        self::assertSame([], $anchored['failures']);
        self::assertTrue($anchored['anchored']);
    }

    public function testAnAnchorCopiedFromAnOlderRowIsReported(): void
    {
        $older = AuditChain::link(AuditChain::genesis(), '4', '', self::KEY);
        $newer = AuditChain::link($older, '5', '', self::KEY);
        $rows = new ScriptedChainRows(
            [
                'log_chain_anchor' => ['log_id' => '4', 'chain' => $older, 'mac' => AuditChain::anchorMac('5', $newer, self::KEY)],
                'k.linked_after_log_id = ?' => ['chain' => $older],
            ],
            [],
        );

        self::assertSame([AuditChainFailure::Anchor], $this->readerKinds($rows));
    }

    public function testAnchorQueryRejectsAnUnlinkedDeferredRow(): void
    {
        $chain = AuditChain::link(AuditChain::genesis(), '5', '', self::KEY);
        $queries = [];
        $rows = new class (self::anchor('5', $chain), $queries) implements \OpenEMR\Common\Logging\Audit\AuditChainRows {
            /**
             * @param array<string, string> $anchor
             * @param list<string> $queries
             */
            public function __construct(
                private readonly array $anchor,
                public array &$queries,
            ) {
            }

            public function one(string $sql, array $params): ?array
            {
                $this->queries[] = $sql;
                if (str_contains($sql, 'log_chain_anchor')) {
                    return $this->anchor;
                }
                return null;
            }

            public function many(string $sql, array $params): array
            {
                return [];
            }
        };

        $report = AuditChainReader::reportFrom($rows, '2026-01-01', '2026-01-02', self::KEY);
        self::assertFalse($report['anchored']);
        self::assertSame([AuditChainFailure::Anchor], array_map(static fn (AuditChainFailureItem $i): AuditChainFailure => $i->kind, $report['failures']));
        $anchorQueries = array_values(array_filter($queries, static fn (string $q): bool => str_contains($q, 'k.linked_after_log_id = ?')));
        self::assertCount(1, $anchorQueries);
        self::assertStringContainsString('CASE WHEN c.version = 7 THEN k.chain ELSE c.chain END', $anchorQueries[0]);
        self::assertStringContainsString('c.version <> 7', $anchorQueries[0]);
        self::assertStringContainsString('k.log_id IS NOT NULL', $anchorQueries[0]);
    }

    public function testClosedTailIntactComparesDeferredLinkPosition(): void
    {
        $oldKey = self::KEY;
        $newKey = str_repeat('b', 64);
        $chain1 = AuditChain::link(AuditChain::genesis(), '1', '', $oldKey);
        $chain2 = AuditChain::link($chain1, '2', '', $oldKey);
        $epoch = (new AuditChainEpoch(
            number: '1',
            kind: AuditChainEpochKind::Rotation,
            afterLogId: '1',
            createdAt: '2026-01-01 00:00:00',
            actor: 'tester',
            osAccount: 'root',
            reason: 'rotate',
            keyId: AuditChainEpoch::keyId($newKey),
            previousKeyId: AuditChainEpoch::keyId($oldKey),
            previousState: AuditChainState::Verified,
            previousLogId: '1',
            previousChain: $chain2,
            previousAnchor: AuditChain::anchorMac('1', $chain2, $oldKey),
            previousRows: '2',
            previousDigest: '',
        ))->signed($newKey, $oldKey);
        $chain3 = AuditChain::link($chain2, '3', '', $newKey);

        $rows = new readonly class ($epoch, $chain2, $chain3, $newKey) implements AuditChainRows {
            public function __construct(
                private AuditChainEpoch $epoch,
                private string $chain2,
                private string $chain3,
                private string $newKey,
            ) {
            }

            public function one(string $sql, array $params): ?array
            {
                if (str_contains($sql, 'log_chain_anchor')) {
                    return [
                        'log_id' => '3',
                        'chain' => $this->chain3,
                        'mac' => AuditChain::anchorMac('3', $this->chain3, AuditChain::anchorKey($this->newKey, $this->epoch->mac)),
                    ];
                }
                if (str_contains($sql, 'MIN(COALESCE(k.linked_after_log_id')) {
                    return ['min_id' => '3', 'max_id' => '3'];
                }
                if (str_contains($sql, 'AND COALESCE(k.linked_after_log_id, c.log_id) < ?')) {
                    return ['log_id' => '2', 'link_pos' => '1', 'chain' => $this->chain2];
                }
                if (str_contains($sql, 'k.linked_after_log_id = ?')) {
                    return ['log_id' => '3', 'chain' => $this->chain3];
                }
                if (str_contains($sql, 'SELECT MIN(c.log_id) AS min_id')) {
                    return ['min_id' => '1'];
                }
                return null;
            }

            public function many(string $sql, array $params): array
            {
                if (str_contains($sql, 'FROM log_chain_epoch')) {
                    return [$this->epoch->columns()];
                }
                if (str_contains($sql, 'LIMIT 500') && ($params[2] ?? '') === '3') {
                    return [['log_id' => '3', 'link_pos' => '3', 'link_id' => '0', 'checksum' => '', 'checksum_api' => '', 'chain' => $this->chain3]];
                }
                return [];
            }
        };

        $failures = AuditChainReader::reportFrom(
            $rows,
            '2026-01-02 00:00:00',
            '2026-01-02 23:59:59',
            $newKey,
            static fn (string $id): string => $id === AuditChainEpoch::keyId($oldKey) ? $oldKey : '',
        )['failures'];
        self::assertSame([], array_map(static fn (AuditChainFailureItem $i): AuditChainFailure => $i->kind, $failures));
    }

    public function testEmptyWindowAfterDeferredTailUsesLinkPosition(): void
    {
        $key = self::KEY;
        $chain1 = AuditChain::link(AuditChain::genesis(), '1', '', $key);
        $chain3 = AuditChain::link($chain1, '3', '', $key);
        $chain2 = AuditChain::link($chain3, '2', '', $key);

        $rows = new readonly class ($chain1, $chain2, $chain3, $key) implements AuditChainRows {
            public function __construct(
                private string $chain1,
                private string $chain2,
                private string $chain3,
                private string $key,
            ) {
            }

            public function one(string $sql, array $params): ?array
            {
                if (str_contains($sql, 'log_chain_anchor')) {
                    return ['log_id' => '3', 'chain' => $this->chain2, 'mac' => AuditChain::anchorMac('3', $this->chain2, $this->key)];
                }
                if (str_contains($sql, 'AND l.date < ?')) {
                    return ['log_id' => '2', 'link_pos' => '3', 'checksum' => '', 'checksum_api' => '', 'chain' => $this->chain2];
                }
                if (str_contains($sql, 'AND COALESCE(k.linked_after_log_id, c.log_id) < ?')) {
                    return ($params[0] ?? '') === '3'
                        ? ['log_id' => '1', 'link_pos' => '1', 'chain' => $this->chain1]
                        : null;
                }
                if (str_contains($sql, 'k.linked_after_log_id = ?')) {
                    return ['log_id' => '2', 'chain' => $this->chain2];
                }
                return null;
            }

            public function many(string $sql, array $params): array
            {
                if (str_contains($sql, 'LIMIT 500') && ($params[0] ?? '') === '3' && ($params[1] ?? '') === '3') {
                    return [
                        ['log_id' => '3', 'link_pos' => '3', 'link_id' => '0', 'checksum' => '', 'checksum_api' => '', 'chain' => $this->chain3],
                        ['log_id' => '2', 'link_pos' => '3', 'link_id' => '1', 'checksum' => '', 'checksum_api' => '', 'chain' => $this->chain2],
                    ];
                }
                return [];
            }
        };

        self::assertSame([], $this->readerKinds($rows));
    }

    public function testAForgedDeferredSealIsABreak(): void
    {
        $rows = new ScriptedChainRows(
            ['log_chain_anchor' => self::anchor('0', AuditChain::genesis())],
            ['c.version = 7' => [
                ['log_id' => '6', 'checksum' => '', 'chain' => AuditChain::deferredSeal('6', '', self::KEY)],
                ['log_id' => '7', 'checksum' => '', 'chain' => 'forged'],
            ]],
        );

        self::assertSame([AuditChainFailure::Break, AuditChainFailure::Deferred], $this->readerKinds($rows));
    }

    /**
     * @return array<string, string>
     */
    private static function anchor(string $logId, string $chain): array
    {
        return ['log_id' => $logId, 'chain' => $chain, 'mac' => AuditChain::anchorMac($logId, $chain, self::KEY)];
    }

    /**
     * @return list<AuditChainFailure>
     */
    private function readerKinds(AuditChainRows $rows): array
    {
        return array_map(
            static fn (AuditChainFailureItem $item): AuditChainFailure => $item->kind,
            AuditChainReader::failuresFrom($rows, '2026-01-01', '2026-01-02', self::KEY),
        );
    }

    /**
     * @return list<AuditChainFailure>
     */
    private function kinds(AuditChainChecker $checker): array
    {
        return array_map(
            static fn (AuditChainFailureItem $item): AuditChainFailure => $item->kind,
            $checker->failures(),
        );
    }
}
