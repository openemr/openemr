<?php

/**
 * The order catalog popup hands the chosen order type to the page that opened it, then closes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderTypePopupTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    /**
     * @return array<string, array{string, string}> the posted order type and the id handed over
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function orderTypes(): array
    {
        return [
            'an id' => ['7', '7'],
            'no choice' => ['', '0'],
            'not an integer' => ['1e400', '0'],
        ];
    }

    #[DataProvider('orderTypes')]
    public function testSaveHandsOverTheOrderTypeAndClosesThePopup(string $posted, string $id): void
    {
        [$admin] = $this->signIn('admin', 'pass');

        $page = (string)$admin->post($this->baseUrl . '/interface/orders/types.php?popup=1', [
            'form_params' => ['form_save' => 'Save', 'form_order' => $posted],
        ])->getBody();

        self::assertStringContainsString("opener.set_proc_type($id, ", $page);
        self::assertStringContainsString('window.close();', $page, 'the whole script renders');
    }
}
