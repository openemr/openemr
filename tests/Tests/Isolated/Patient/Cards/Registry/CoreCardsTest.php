<?php

/**
 * Isolated tests for the core registry cards that need no database: whether each shows, and
 * what it hands its template.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards\Registry;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Events\Patient\Summary\Card\RenderModel;
use OpenEMR\Patient\Cards\Registry\BillingCard;
use OpenEMR\Patient\Cards\Registry\CoreCards;
use OpenEMR\Patient\Cards\Registry\DeletePatientCard;
use OpenEMR\Patient\Cards\Registry\DemographicsRecords;
use OpenEMR\Patient\Cards\Registry\DisclosuresCard;
use OpenEMR\Patient\Cards\Registry\ErxCard;
use OpenEMR\Patient\Cards\Registry\InsuranceCard;
use OpenEMR\Patient\Cards\Registry\MessagesCard;
use OpenEMR\Patient\Cards\Registry\PatientCardContext;
use OpenEMR\Patient\Cards\Registry\PatientPortalCard;
use OpenEMR\Patient\Cards\Registry\PatientRemindersCard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
class CoreCardsTest extends TestCase
{
    private bool $translationWas = false;

    protected function setUp(): void
    {
        // xl() would otherwise query the translation tables.
        $this->translationWas = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWas);
    }

    #[Test]
    public function coreRegistersTheCardsTheClassicLayoutPlaces(): void
    {
        $registry = CoreCards::registry(self::records(), new Request(), 'token');

        self::assertSame(
            ['demographics', 'billing', 'insurance', 'patient_portal', 'photos', 'messages', 'patient_reminders', 'disclosures', 'amendments', 'erx', 'delete_patient'],
            $registry->ids()
        );
    }

    #[Test]
    public function erxShowsOnlyWhenTurnedOnAndTakesItsOwnInjections(): void
    {
        self::assertNull((new ErxCard())->view(self::context()));

        $dispatcher = new EventDispatcher();
        $injected = new RenderModel('erx_extra.html.twig', []);
        $dispatcher->addListener(RenderEvent::EVENT_HANDLE, static function (RenderEvent $event) use ($injected): void {
            if ($event->getCard() === 'erx') {
                $event->addAppendedData($injected);
            }
        });
        $view = (new ErxCard())->view(self::context(globals: ['erx_enable' => '1'], dispatcher: $dispatcher));

        self::assertNotNull($view);
        self::assertSame('patient/partials/erx.html.twig', $view->template);
        self::assertSame([$injected], $view->vars['appendedInjection']);
    }

    #[Test]
    public function deletePatientTellsTheTemplateWhoMayDelete(): void
    {
        $view = (new DeletePatientCard('csrf'))->view(self::context(
            globals: ['allow_pat_delete' => '1'],
            acl: static fn(string $section, string $value): bool => $section === 'admin' && $value === 'super',
        ));

        self::assertSame(['isAdmin' => true, 'allowPatientDelete' => true, 'csrf' => 'csrf', 'pid' => 42], $view->vars);
    }

    #[Test]
    public function messagesNeedTheNotesAcl(): void
    {
        self::assertNull((new MessagesCard())->view(self::context(acl: static fn(): bool => false)));

        $view = (new MessagesCard())->view(self::context(
            acl: static fn(string $section, string $value, string $user = '', string|array $returnValue = ''): bool => $returnValue === '',
            collapsed: static fn(string $id): bool => $id === MessagesCard::ELEMENT_ID,
        ));

        self::assertNotNull($view);
        self::assertSame('pnotes_ps_expand', $view->vars['id']);
        self::assertTrue($view->vars['initiallyCollapsed']);
        self::assertFalse($view->vars['auth']);
    }

    #[Test]
    public function patientRemindersNeedTheRulesTurnedOnAndNotHidden(): void
    {
        $on = ['enable_cdr' => '1', 'enable_cdr_prw' => '1'];

        self::assertNull((new PatientRemindersCard())->view(self::context(globals: ['enable_cdr' => '1'])));
        self::assertNull((new PatientRemindersCard())->view(self::context(globals: $on, hidden: ['card_patientreminders'])));
        $view = (new PatientRemindersCard())->view(self::context(globals: $on));
        self::assertNotNull($view);
        self::assertSame('../reminder/patient_reminders.php?mode=simple&patient_id=42', $view->vars['btnLink']);
    }

    #[Test]
    public function disclosuresMayBeHiddenAndAllowAddOnlyUsers(): void
    {
        self::assertNull((new DisclosuresCard())->view(self::context(hidden: ['card_disclosure'])));

        $view = (new DisclosuresCard())->view(self::context(
            acl: static fn(string $section, string $value, string $user = '', string|array $returnValue = ''): bool => $returnValue !== 'write',
        ));

        self::assertNotNull($view);
        self::assertTrue($view->vars['auth']);
    }

    #[Test]
    public function cardsTheSiteTurnsOffDoNotShow(): void
    {
        self::assertNull((new BillingCard(self::records()))->view(self::context(globals: ['hide_billing_widget' => '1'])));
        self::assertNull((new InsuranceCard(new Request()))->view(self::context(hidden: ['card_insurance'])));
        self::assertNull((new PatientPortalCard())->view(self::context()));
    }

    private static function records(): DemographicsRecords
    {
        return new DemographicsRecords([], [], false, '');
    }

    /**
     * @param array<string, mixed> $globals
     * @param ?\Closure(string, string, string=, string|list<string>=): bool $acl
     * @param list<string> $hidden
     * @param ?\Closure(string): bool $collapsed
     */
    private static function context(
        array $globals = [],
        ?\Closure $acl = null,
        array $hidden = [],
        ?\Closure $collapsed = null,
        ?EventDispatcher $dispatcher = null,
    ): PatientCardContext {
        return new PatientCardContext(
            42,
            $dispatcher ?? new EventDispatcher(),
            new OEGlobalsBag($globals),
            $acl ?? static fn(string $section, string $value, string $user = '', string|array $returnValue = ''): bool => true,
            $hidden,
            $collapsed ?? static fn(string $id): bool => false,
        );
    }
}
