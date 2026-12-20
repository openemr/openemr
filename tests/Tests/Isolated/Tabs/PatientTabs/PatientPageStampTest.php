<?php

/**
 * PatientPageStamp: what a page is stamped with, and which stamps the server reads back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Tabs\PatientTabs;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Tabs\PatientTabs\PatientPageStamp;
use OpenEMR\Tabs\PatientTabs\PatientTabService;
use OpenEMR\Tabs\PatientTabs\PatientTabSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
class PatientPageStampTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('csrf_private_key', 'session-key');
    }

    private static function philAndWanda(): PatientTabSet
    {
        return PatientTabSet::empty()->open(10, 'a1', 1, 4)->open(20, 'b2', 2, 4);
    }

    public function testAPageIsStampedWithTheShownPatientsTab(): void
    {
        $raw = PatientPageStamp::forShownPatient($this->session, self::philAndWanda());

        $stamp = PatientPageStamp::fromRequestValue($raw, $this->session);

        self::assertSame('b2', $stamp?->tabId);
        self::assertSame(20, $stamp->pid);
    }

    public function testTheLargestPidsRoundTrip(): void
    {
        foreach ([1000000000000000000, PHP_INT_MAX] as $pid) {
            $raw = (new PatientPageStamp('b2', $pid))->sign('session-key');

            self::assertSame($pid, PatientPageStamp::fromRequestValue($raw, $this->session)?->pid);
        }
    }

    public function testNoPatientShownOrNoKeyMeansNoStamp(): void
    {
        self::assertNull(PatientPageStamp::forShownPatient($this->session, PatientTabSet::empty()));
        self::assertNull(PatientPageStamp::forShownPatient(new Session(new MockArraySessionStorage()), self::philAndWanda()));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badStampProvider(): array
    {
        $good = (new PatientPageStamp('b2', 20))->sign('session-key');
        return [
            'another session' => [(new PatientPageStamp('b2', 20))->sign('another key')],
            'patient changed' => [str_replace('.20.', '.10.', $good)],
            'tab changed' => [str_replace('b2.', 'a1.', $good)],
            'cut short' => [substr($good, 0, -1)],
            'not a stamp' => ['b2.20'],
            'past the largest pid' => ['b2.9223372036854775808.' . str_repeat('0', 64)],
            'empty' => [''],
        ];
    }

    #[DataProvider('badStampProvider')]
    public function testAStampTheServerDidNotMakeForThisSessionIsNotRead(string $raw): void
    {
        self::assertNull(PatientPageStamp::fromRequestValue($raw, $this->session));
    }

    public function testTheStampIsNotACsrfToken(): void
    {
        // Same session key, different subject: neither can stand in for the other.
        $stamp = (new PatientPageStamp('b2', 20))->sign('session-key');

        self::assertFalse(CsrfUtils::verifyCsrfToken($stamp, $this->session));
        self::assertNull(PatientPageStamp::fromRequestValue(CsrfUtils::collectCsrfToken($this->session), $this->session));
    }

    public function testTheMetaTagCarriesTheShownPatientsStamp(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        $active = (new \ReflectionClass($factory))->getProperty('activeSession')->getValue($factory);
        $saved = $active instanceof SessionInterface ? $active : null;
        try {
            $this->session->set(PatientTabService::SESSION_KEY, self::philAndWanda()->toSession());
            $factory->setActiveSession($this->session);

            $meta = PatientPageStamp::metaTagForThisPage();

            self::assertMatchesRegularExpression('/^<meta name="oe-patient-page" content="b2\.20\.[0-9a-f]{64}" \/>\n$/', $meta);
        } finally {
            (new \ReflectionClass($factory))->getProperty('activeSession')->setValue($factory, $saved);
        }
    }
}
