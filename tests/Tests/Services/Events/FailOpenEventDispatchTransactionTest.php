<?php

/**
 * FailOpenEventDispatch refuses to tell listeners about work inside an open transaction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Events;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Events\FailOpenEventDispatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\GenericEvent;

final class FailOpenEventDispatchTransactionTest extends TestCase
{
    /**
     * Inside a transaction the work may yet roll back, so no listener hears of it and the caller
     * gets a LogicException, which rolls the transaction back. After the commit, listeners are told.
     */
    #[Test]
    public function listenersAreToldOnlyAfterTheCommit(): void
    {
        $dispatcher = new EventDispatcher();
        $heard = new \ArrayObject();
        $dispatcher->addListener('test.event', static function () use ($heard): void {
            $heard->append('told');
        });
        $tell = static fn(): bool => FailOpenEventDispatch::dispatch($dispatcher, new NullLogger(), new GenericEvent(), 'test.event');

        try {
            QueryUtils::inTransaction($tell);
            self::fail('Telling listeners inside a transaction is refused');
        } catch (\LogicException $e) {
            self::assertStringContainsString('test.event', $e->getMessage());
        }
        self::assertCount(0, $heard, 'no listener heard of work that might not commit');
        self::assertFalse(QueryUtils::isInTransaction(), 'the refused transaction was rolled back');

        self::assertTrue($tell());
        self::assertCount(1, $heard, 'after the commit, the listener is told');
    }

    /** A caller that still dispatches before its commit, as the C-CDA document save does, may opt in. */
    #[Test]
    public function aCallerMayAllowAnOpenTransaction(): void
    {
        $dispatcher = new EventDispatcher();
        $heard = new \ArrayObject();
        $dispatcher->addListener('test.event', static function () use ($heard): void {
            $heard->append('told');
        });

        $told = QueryUtils::inTransaction(static fn(): bool => FailOpenEventDispatch::dispatch(
            $dispatcher,
            new NullLogger(),
            new GenericEvent(),
            'test.event',
            allowOpenTransaction: true,
        ));

        self::assertTrue($told);
        self::assertCount(1, $heard);
    }
}
