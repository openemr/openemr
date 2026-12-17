<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Patient;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Patient\Cards\InsuranceViewCard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class InsuranceCardTemplateTest extends TestCase
{
    public function testTemplateOptInPreservesRenderEventsAndExplicitRefresh(): void
    {
        $twig = new Environment(new ArrayLoader([
            'ordinary' => '',
            'replacement' => '{% block provides_insurance_data %}{% endblock %}',
        ]));
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->addListener(RenderEvent::EVENT_HANDLE, static function (RenderEvent $event) use (&$calls): void {
            $calls[] = $event->getCard();
        });
        $globals = OEGlobalsBag::getInstance();
        $eligibility = $globals->get('enable_eligibility_requests');
        $globals->set('enable_eligibility_requests', false);
        try {
            $request = new Request();
            $card = new InsuranceViewCard(99990981, $request, ['dispatcher' => $dispatcher]);
            $ordinary = $card->variablesForTemplate($twig->load('ordinary'), []);
            self::assertArrayHasKey('ins', $ordinary);
            self::assertArrayHasKey('eligibility', $ordinary);
            $replacement = $card->variablesForTemplate($twig->load('replacement'), []);
            self::assertArrayNotHasKey('ins', $replacement);
            self::assertArrayNotHasKey('eligibility', $replacement);
            self::assertSame($ordinary['types'], $replacement['types']);
            self::assertSame($ordinary['prependedInjection'], $replacement['prependedInjection']);
            self::assertSame($ordinary['appendedInjection'], $replacement['appendedInjection']);

            $request->request->set('status_update', 'true');
            $refresh = $card->variablesForTemplate($twig->load('replacement'), []);
            self::assertArrayHasKey('eligibility', $refresh);
            self::assertArrayNotHasKey('ins', $refresh);
            self::assertSame(['insurance', 'insurance', 'insurance'], $calls);

            $custom = new class (99990981, $request, ['dispatcher' => $dispatcher]) extends InsuranceViewCard {
                public function getTemplateVariables(): array
                {
                    return ['third_party' => true];
                }
            };
            self::assertSame(['third_party' => true], $custom->variablesForTemplate($twig->load('replacement'), []));
        } finally {
            $globals->set('enable_eligibility_requests', $eligibility);
        }
    }
}
