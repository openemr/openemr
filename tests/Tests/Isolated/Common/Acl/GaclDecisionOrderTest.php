<?php

/**
 * Verify that ranking is reserved for callers that depend on result order.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    alb-cerber
 * @copyright Copyright (c) 2026 alb-cerber
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Acl;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Gacl\Gacl;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class GaclDecisionOrderTest extends TestCase
{
    public function testOnlyBooleanDecisionsSkipRankingAndStillReadEveryTime(): void
    {
        $db = new class () {
            /** @var list<array{string, int|null}> */
            public array $queries = [];

            /** @var list<array{int, int, string}> */
            public array $rules = [];

            public function Quote(string $value): string
            {
                return "'$value'";
            }

            public function SelectLimit(string $sql, int $limit): object
            {
                return $this->Execute($sql, $limit);
            }

            public function Execute(string $sql, ?int $limit = null): object
            {
                $this->queries[] = [$sql, $limit];
                return new class ($this->rules) {
                    public bool $EOF = true;

                    /** @param list<array{int, int, string}> $rows */
                    public function __construct(private array $rows)
                    {
                    }

                    /** @return array{int, int, string}|false */
                    public function FetchRow(): array|false
                    {
                        return array_shift($this->rows) ?? false;
                    }
                };
            }
        };
        $acl = (new ReflectionClass(Gacl::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Gacl::class, 'db'))->setValue($acl, $db);
        $first = $acl->acl_query('patients', 'demo', 'users', 'reader', debug: true);
        $all = $acl->acl_query('patients', 'demo', 'users', 'reader', return_all: true);
        self::assertIsArray($first);
        self::assertIsString($first['query']);
        self::assertSame([['acl_id' => null, 'return_value' => null, 'allow' => false]], $all);
        self::assertSame([$first['query'], 1], $db->queries[1]);
        self::assertSame([$first['query'], null], $db->queries[3]);
        self::assertStringContainsString('a.updated_date DESC', $first['query']);

        $sessions = new ReflectionProperty(SessionWrapperFactory::class, 'instances');
        $previous = $sessions->getValue();
        $factory = new SessionWrapperFactory('');
        $factory->setActiveSession($this->createStub(SessionInterface::class));
        $connection = new ReflectionProperty(AclMain::class, 'gaclObject');
        $original = $connection->getValue();
        $superuserCache = new ReflectionProperty(AclMain::class, 'superuserCache');
        $savedCache = $superuserCache->getValue();
        try {
            $sessions->setValue(null, [SessionWrapperFactory::class => $factory]);
            $connection->setValue(null, $acl);
            AclMain::clearSuperuserCache();
            $check = static fn (string|array $level): bool => AclMain::aclCheckCore('patients', 'demo', 'reader', $level);
            self::assertFalse($check('view'));
            $db->rules = [[1, 1, 'view'], [2, 0, 'write']];
            self::assertTrue($check('view'));
            self::assertFalse($check(['view', 'write']));
            $db->rules = array_reverse($db->rules);
            self::assertFalse($check(['view', 'write']));
            $db->rules[] = [3, 0, 'view'];
            self::assertFalse($check('view'));
        } finally {
            $connection->setValue(null, $original);
            $superuserCache->setValue(null, $savedCache);
            $sessions->setValue(null, $previous);
        }

        // The first non-admin check includes the existing superuser probe.
        self::assertCount(16, $db->queries);
        foreach ([6, 8, 10, 12, 14] as $i) {
            self::assertSame($db->queries[0], $db->queries[$i]);
            self::assertNull($db->queries[$i + 1][1]);
            self::assertStringNotContainsString('ORDER BY', $db->queries[$i + 1][0]);
            self::assertSame(rtrim(explode('ORDER BY', $first['query'])[0]), rtrim($db->queries[$i + 1][0]));
        }
    }
}
