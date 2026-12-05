<?php

/**
 * Isolated tests for ListItemAddPolicy, the rule library/ajax/addlistitem.php applies before it
 * adds an item to a list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Lists;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Lists\ListItemAddLookup;
use OpenEMR\Services\Lists\ListItemAddPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ListItemAddPolicyTest extends TestCase
{
    /**
     * @param array<int, list<string>> $layoutFields list ids of the layout fields, by data type
     * @param list<string> $listAcos list-specific ACOs that exist
     * @param list<string> $userAcos lists ACOs the user holds
     */
    private static function lookup(
        array $layoutFields = [],
        array $listAcos = [],
        array $userAcos = [],
        bool $superuser = false,
    ): ListItemAddLookup {
        return new class ($layoutFields, $listAcos, $userAcos, $superuser) implements ListItemAddLookup {
            /**
             * @param array<int, list<string>> $layoutFields
             * @param list<string> $listAcos
             * @param list<string> $userAcos
             */
            public function __construct(
                private readonly array $layoutFields,
                private readonly array $listAcos,
                private readonly array $userAcos,
                private readonly bool $superuser,
            ) {
            }

            public function layoutHasField(int $dataType, ?string $listId = null): bool
            {
                $lists = $this->layoutFields[$dataType] ?? [];
                return $listId === null ? $lists !== [] : in_array($listId, $lists, true);
            }

            public function listAcoExists(string $listId): bool
            {
                return in_array($listId, $this->listAcos, true);
            }

            public function userHasListAco(string $aco): bool
            {
                return $this->superuser || in_array($aco, $this->userAcos, true);
            }

            public function userIsSuperuser(): bool
            {
                return $this->superuser;
            }
        };
    }

    /**
     * @param array<string, string> $globals
     */
    private static function policy(ListItemAddLookup $lookup, array $globals = []): ListItemAddPolicy
    {
        return new ListItemAddPolicy($lookup, new OEGlobalsBag($globals));
    }

    #[Test]
    public function aLayoutListWithAnAddButtonTakesTheDefaultListsPermission(): void
    {
        $layout = [ListItemAddPolicy::LIST_WITH_ADD_BUTTON => ['refsource']];

        $this->assertTrue(self::policy(self::lookup($layout, userAcos: ['default']))->allows('refsource'));
        $this->assertFalse(self::policy(self::lookup($layout))->allows('refsource'));
    }

    #[Test]
    public function aListWithItsOwnAcoTakesThatAcoInsteadOfTheDefault(): void
    {
        $layout = [ListItemAddPolicy::LIST_WITH_ADD_BUTTON => ['language']];

        $this->assertTrue(self::policy(self::lookup($layout, ['language'], ['language']))->allows('language'));
        $this->assertFalse(self::policy(self::lookup($layout, ['language'], ['default']))->allows('language'));
    }

    #[Test]
    public function aListWithoutAnAddButtonIsRefusedEvenForAnAdministrator(): void
    {
        $layout = [ListItemAddPolicy::LIST_WITH_ADD_BUTTON => ['refsource'], 1 => ['sex']];

        $this->assertFalse(self::policy(self::lookup($layout, userAcos: ['default'], superuser: true))->allows('sex'));
        $this->assertFalse(self::policy(self::lookup($layout, userAcos: ['default'], superuser: true))->allows(''));
    }

    #[Test]
    public function aPatientFinderColumnListTakesTheAdministratorPermission(): void
    {
        $this->assertTrue(self::policy(self::lookup(superuser: true))->allows('ptlistcols'));
        $this->assertTrue(self::policy(self::lookup(superuser: true))->allows('recent_patient_columns'));
        $this->assertFalse(self::policy(self::lookup(userAcos: ['default', 'ptlistcols']))->allows('ptlistcols'));
    }

    /**
     * @return array<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fieldListProvider(): array
    {
        return [
            'address type' => [54, 'address-types'],
            'address country' => [54, 'country'],
            'telecom system' => [55, 'telecom_systems'],
            'related person role' => [56, 'related_person_role'],
        ];
    }

    #[Test]
    #[DataProvider('fieldListProvider')]
    public function aListOfAnAddressTelecomOrRelatedPersonFieldNeedsThatFieldInALayout(int $dataType, string $listId): void
    {
        $this->assertTrue(self::policy(self::lookup([$dataType => ['']], userAcos: ['default']))->allows($listId));
        $this->assertFalse(self::policy(self::lookup(userAcos: ['default']))->allows($listId));
    }

    #[Test]
    public function theEmployerAndSubscriberListsFollowTheirDataTypeGlobals(): void
    {
        $lookup = self::lookup(userAcos: ['default']);
        $withAdd = ['state_data_type' => '26', 'state_list' => 'state', 'country_data_type' => '26', 'country_list' => 'nations'];
        $withoutAdd = ['state_data_type' => '1', 'state_list' => 'state', 'country_data_type' => '2', 'country_list' => 'nations'];

        $this->assertTrue(self::policy($lookup, $withAdd)->allows('state'));
        $this->assertTrue(self::policy($lookup, $withAdd)->allows('nations'));
        $this->assertFalse(self::policy($lookup, $withoutAdd)->allows('state'));
        $this->assertFalse(self::policy($lookup, $withoutAdd)->allows('nations'));
    }
}
