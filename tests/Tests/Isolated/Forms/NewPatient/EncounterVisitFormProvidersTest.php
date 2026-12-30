<?php

/**
 * Isolated tests for the encounter form's provider list and its default.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\NewPatient;

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\NewPatient\EncounterVisitFormController;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class EncounterVisitFormProvidersTest extends TestCase
{
    private const PROVIDER_A = 2;
    private const NON_PROVIDER = 5;
    private const PROVIDER_B = 7;
    private const INACTIVE_PROVIDER = 9;

    private SessionWrapperFactory $factory;
    private ?SessionInterface $savedSession = null;
    private bool $savedDisableTranslation = false;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 5);
        require_once $root . '/library/translation.inc.php';
        require_once $root . '/interface/forms/newpatient/C_EncounterVisitForm.class.php';
    }

    protected function setUp(): void
    {
        $this->savedDisableTranslation = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $this->factory = SessionWrapperFactory::getInstance();
        $activeSession = (new \ReflectionClass($this->factory))->getProperty('activeSession')->getValue($this->factory);
        $this->savedSession = $activeSession instanceof SessionInterface ? $activeSession : null;
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass($this->factory))->getProperty('activeSession')->setValue($this->factory, $this->savedSession);
        OEGlobalsBag::getInstance()->set('disable_translation', $this->savedDisableTranslation);
    }

    public function testNewEncounterByNonProviderSelectsNoProvider(): void
    {
        $providers = $this->providersFor(self::NON_PROVIDER, 0);

        $this->assertSame([self::PROVIDER_A, self::PROVIDER_B], array_column($providers, 'id'));
        $this->assertSame([], $this->selectedIds($providers));
    }

    public function testNewEncounterByProviderSelectsThatProvider(): void
    {
        $providers = $this->providersFor(self::PROVIDER_B, 0);

        $this->assertSame([self::PROVIDER_B], $this->selectedIds($providers));
    }

    public function testExistingEncounterKeepsItsProvider(): void
    {
        $providers = $this->providersFor(self::PROVIDER_B, self::PROVIDER_A, true);

        $this->assertSame([self::PROVIDER_A], $this->selectedIds($providers));
    }

    public function testExistingEncounterWithNonProviderListsAndSelectsThem(): void
    {
        $providers = $this->providersFor(self::PROVIDER_A, self::NON_PROVIDER, true);

        $this->assertSame([self::PROVIDER_A, self::NON_PROVIDER, self::PROVIDER_B], array_column($providers, 'id'));
        $this->assertSame([self::NON_PROVIDER], $this->selectedIds($providers));
        $this->assertStringEndsWith('(Non-Provider)', $providers[1]['name']);
    }

    public function testExistingEncounterWithInactiveProviderListsAndSelectsThem(): void
    {
        $providers = $this->providersFor(self::PROVIDER_A, self::INACTIVE_PROVIDER, true);

        $this->assertSame([self::PROVIDER_A, self::PROVIDER_B, self::INACTIVE_PROVIDER], array_column($providers, 'id'));
        $this->assertSame([self::INACTIVE_PROVIDER], $this->selectedIds($providers));
        $this->assertSame('Ina Test (Inactive)', $providers[2]['name']);
    }

    public function testNewEncounterNeverListsAnInactiveProvider(): void
    {
        $providers = $this->providersFor(self::INACTIVE_PROVIDER, 0);

        $this->assertSame([self::PROVIDER_A, self::PROVIDER_B], array_column($providers, 'id'));
        $this->assertSame([], $this->selectedIds($providers));
    }

    public function testNewEncounterOrFollowupWithInactiveProviderSelectsNoProvider(): void
    {
        // Today's appointment, or the followed-up encounter, names an inactive provider.
        $providers = $this->providersFor(self::PROVIDER_A, self::INACTIVE_PROVIDER, false);

        $this->assertSame([self::PROVIDER_A, self::PROVIDER_B], array_column($providers, 'id'));
        $this->assertSame([], $this->selectedIds($providers));
    }

    public function testEncounterWhoseProviderIsGoneSelectsNoProvider(): void
    {
        $providers = $this->providersFor(self::PROVIDER_A, 404, true);

        $this->assertSame([self::PROVIDER_A, self::PROVIDER_B], array_column($providers, 'id'));
        $this->assertSame([], $this->selectedIds($providers));
    }

    /**
     * @return list<array{id: int, name: string, selected: bool}>
     */
    private function providersFor(int $loggedInUserId, int $encounterProviderId, bool $isUpdate = false): array
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', $loggedInUserId);
        $this->factory->setActiveSession($session);

        $userService = $this->createStub(UserService::class);
        $userService->method('getActiveUsers')->willReturn([
            $this->user(self::PROVIDER_A, 1, 'Ann'),
            $this->user(self::NON_PROVIDER, 0, 'Kim'),
            $this->user(self::PROVIDER_B, 1, 'Bo'),
        ]);
        $userService->method('getUser')->willReturnCallback(
            fn(int|string $id): array|false => (int) $id === self::INACTIVE_PROVIDER ? $this->user(self::INACTIVE_PROVIDER, 1, 'Ina') : false
        );

        $form = (new \ReflectionClass(EncounterVisitFormController::class))->newInstanceWithoutConstructor();
        /** @var list<array{id: int, name: string, selected: bool}> */
        return $form->getProvidersForTemplate($userService, ['provider_id' => $encounterProviderId], $isUpdate);
    }

    /**
     * @return array<string, int|string>
     */
    private function user(int $id, int $authorized, string $fname): array
    {
        return [
            'id' => $id,
            'authorized' => $authorized,
            'fname' => $fname,
            'mname' => '',
            'lname' => 'Test',
            'suffix' => '',
            'valedictory' => '',
        ];
    }

    /**
     * @param list<array{id: int, name: string, selected: bool}> $providers
     * @return list<int>
     */
    private function selectedIds(array $providers): array
    {
        return array_column(array_filter($providers, static fn(array $p): bool => $p['selected']), 'id');
    }
}
