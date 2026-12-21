<?php

/**
 * Isolated tests for PatientMatchFormKey: a patient-match key carried in a form field name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use OpenEMR\Services\Procedure\PatientMatchFormKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PatientMatchFormKeyTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function matchKeys(): array
    {
        return [
            'JSON with quotes' => ['{"lname":"Smith","fname":"Ann"}'],
            'a plus sign' => ['{"phone_home":"+1 555 0100"}'],
            'a percent escape' => ['{"lname":"100%22"}'],
            'a closing bracket' => ['{"lname":"Smith]"}'],
            'UTF-8 letters' => ['{"lname":"Muñoz"}'],
        ];
    }

    #[DataProvider('matchKeys')]
    public function testKeySurvivesTheRoundTrip(string $matchKey): void
    {
        $formKey = PatientMatchFormKey::encode($matchKey);

        self::assertMatchesRegularExpression('/^[0-9a-f]+$/', $formKey);
        self::assertSame($matchKey, PatientMatchFormKey::decode($formKey));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function foreignNames(): array
    {
        return [
            'empty' => [''],
            'raw JSON' => ['{"lname":"Smith"}'],
            'odd length' => ['7b2'],
            'not hex' => ['7g'],
        ];
    }

    #[DataProvider('foreignNames')]
    public function testNameItDidNotEncodeIsNull(string $formKey): void
    {
        self::assertNull(PatientMatchFormKey::decode($formKey));
    }
}
