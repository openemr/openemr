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

use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainChecker;
use OpenEMR\Common\Logging\Audit\AuditChainFailure;
use OpenEMR\Common\Logging\Audit\AuditChainFailureItem;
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
