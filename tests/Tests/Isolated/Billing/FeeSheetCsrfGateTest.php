<?php

/**
 * Isolated tests for the fee sheet's CSRF gate.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\FeeSheetCsrfGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

#[Group('isolated')]
final class FeeSheetCsrfGateTest extends TestCase
{
    /**
     * @param array<string, string> $post
     */
    #[DataProvider('stateChangingPostProvider')]
    public function testStateChangingPostRequiresToken(array $post): void
    {
        $this->assertTrue(FeeSheetCsrfGate::requiresToken(new InputBag($post)));
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('readOnlyPostProvider')]
    public function testReadOnlyPostDoesNotRequireToken(array $post): void
    {
        $this->assertFalse(FeeSheetCsrfGate::requiresToken(new InputBag($post)));
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function stateChangingPostProvider(): array
    {
        return [
            'save' => [['bn_save' => 'Save']],
            'save and close' => [['bn_save_close' => 'Save and Close']],
            'save and stay' => [['bn_save_stay' => 'Save Current']],
            'reopen button' => [['bn_reopen' => 'Reopen']],
            'reopen form flag' => [['form_reopen' => '1']],
            'ajax diagnosis update' => [['running_as_ajax' => '1', 'dx_update' => '1']],
            // A bare price level change writes patient_data.pricelevel.
            'price level change' => [['pricelevel' => 'standard']],
            'price level change on an ajax refresh' => [['running_as_ajax' => '1', 'pricelevel' => 'standard']],
            'empty price level' => [['pricelevel' => '']],
        ];
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function readOnlyPostProvider(): array
    {
        return [
            'no fields' => [[]],
            'ajax refresh' => [['running_as_ajax' => '1']],
            'diagnosis update without ajax' => [['dx_update' => '1']],
            'search' => [['bn_search' => 'Search', 'search_term' => 'flu']],
            'add more items' => [['bn_addmore' => 'Add More Items']],
        ];
    }
}
