<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Patient\Cards\PrescriptionCardContent;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PrescriptionCardContentTest extends TestCase
{
    public function testOnlyAnOptedInTemplateCanSkipLoadingTheNativeFragment(): void
    {
        $twig = new Environment(new ArrayLoader([
            'ordinary' => '{{ content }}',
            'unmarked' => 'other',
            'replacement' => '{% block lazy_prescription_fragment %}{% endblock %}{% if native %}{{ content }}{{ content }}{% else %}other{% endif %}',
        ]));
        $calls = 0;
        $fragment = static function () use (&$calls): string {
            ++$calls;
            return 'native';
        };

        self::assertSame('native', PrescriptionCardContent::render($twig->load('ordinary'), [], $fragment));
        self::assertSame('other', PrescriptionCardContent::render($twig->load('unmarked'), [], $fragment));
        self::assertSame(2, $calls);
        self::assertSame('other', PrescriptionCardContent::render($twig->load('replacement'), ['native' => false], $fragment));
        self::assertSame(2, $calls);
        self::assertSame('nativenative', PrescriptionCardContent::render($twig->load('replacement'), ['native' => true], $fragment));
        self::assertSame(3, $calls);
    }
}
