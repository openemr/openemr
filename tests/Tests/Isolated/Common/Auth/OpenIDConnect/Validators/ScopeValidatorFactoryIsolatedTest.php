<?php

/**
 * Isolated tests for ScopeValidatorFactory::buildScopeValidatorArray() --
 * scope grouping by lookup key and conversion
 * from strings to entities.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Harsh Saini (mrcyberharsh) <cyber.h4rsh@zohomail.in>
 * @copyright Copyright (c) 2027 MR. Cyber Pulse
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\Validators;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ResourceScopeEntityList;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Validators\ScopeValidatorFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ScopeValidatorFactoryIsolatedTest extends TestCase
{
    #[Test]
    public function scopeEntityObjectsInputGroupedByLookupKey(): void
    {
        $factory = new ScopeValidatorFactory();

        $entities = [
            ScopeEntity::createFromString('user/Patient.read'),
            ScopeEntity::createFromString('user/Patient.cud'),
            ScopeEntity::createFromString('patient/Observation.rs'),
        ];

        $result = $factory->buildScopeValidatorArray($entities);

        self::assertCount(2, $result);
        self::assertArrayHasKey('user/Patient', $result);
        self::assertArrayHasKey('patient/Observation', $result);

        self::assertCount(2, $result['user/Patient']);
        self::assertCount(1, $result['patient/Observation']);

        self::assertSame(['user/Patient.read', 'user/Patient.cud'], self::identifiers($result['user/Patient']));
        self::assertSame(['patient/Observation.rs'], self::identifiers($result['patient/Observation']));
    }

    #[Test]
    public function rawStringInputConvertedAndGrouped(): void
    {
        $factory = new ScopeValidatorFactory();

        $strings = [
            'user/QuestionnaireResponse.rs',
            'user/QuestionnaireResponse.cud',
            'api:oemr',
            'openid',
        ];

        $result = $factory->buildScopeValidatorArray($strings);

        self::assertCount(3, $result);
        self::assertArrayHasKey('user/QuestionnaireResponse', $result);
        self::assertArrayHasKey('api/oemr', $result);
        self::assertArrayHasKey('openid', $result);

        self::assertCount(2, $result['user/QuestionnaireResponse']);
        self::assertCount(1, $result['api/oemr']);
        self::assertCount(1, $result['openid']);

        self::assertSame(['user/QuestionnaireResponse.rs', 'user/QuestionnaireResponse.cud'], self::identifiers($result['user/QuestionnaireResponse']));
    }

    #[Test]
    public function mixedEntitiesAndStringsHandled(): void
    {
        $factory = new ScopeValidatorFactory();

        $mixed = [
            ScopeEntity::createFromString('user/Patient.read'),
            'user/Patient.cud',
            'patient/Observation.rs',
            ScopeEntity::createFromString('api:fhir'),
        ];

        $result = $factory->buildScopeValidatorArray($mixed);

        self::assertCount(3, $result);
        self::assertArrayHasKey('user/Patient', $result);
        self::assertArrayHasKey('patient/Observation', $result);
        self::assertArrayHasKey('api/fhir', $result);

        self::assertCount(2, $result['user/Patient']);
        self::assertCount(1, $result['patient/Observation']);
        self::assertCount(1, $result['api/fhir']);

        self::assertSame(['user/Patient.read', 'user/Patient.cud'], self::identifiers($result['user/Patient']));
    }

    #[Test]
    public function sameLookupKeyScopesAppendToSameList(): void
    {
        $factory = new ScopeValidatorFactory();

        $input = [
            ScopeEntity::createFromString('user/Patient.read'),
            'user/Patient.cud',
            ScopeEntity::createFromString('user/Patient.rs'),
        ];

        $result = $factory->buildScopeValidatorArray($input);

        self::assertCount(1, $result);
        self::assertArrayHasKey('user/Patient', $result);
        self::assertCount(3, $result['user/Patient']);

        self::assertSame(['user/Patient.read', 'user/Patient.cud', 'user/Patient.rs'], self::identifiers($result['user/Patient']));
    }

    #[Test]
    public function emptyInputReturnsEmptyArray(): void
    {
        $factory = new ScopeValidatorFactory();

        $result = $factory->buildScopeValidatorArray([]);

        self::assertSame([], $result);
    }

    #[Test]
    public function userPatientSystemAndPlainScopesSeparateKeys(): void
    {
        $factory = new ScopeValidatorFactory();

        $input = [
            'user/Patient.read',
            'user/Patient.cud',
            'patient/Observation.rs',
            'system/Patient.read',
            'api:oemr',
            'openid',
            'launch/patient',
        ];

        $result = $factory->buildScopeValidatorArray($input);

        self::assertCount(6, $result);
        self::assertArrayHasKey('user/Patient', $result);
        self::assertArrayHasKey('patient/Observation', $result);
        self::assertArrayHasKey('system/Patient', $result);
        self::assertArrayHasKey('api/oemr', $result);
        self::assertArrayHasKey('openid', $result);
        self::assertArrayHasKey('launch/patient', $result);

        self::assertCount(2, $result['user/Patient']);
        self::assertCount(1, $result['patient/Observation']);
        self::assertCount(1, $result['system/Patient']);
        self::assertCount(1, $result['api/oemr']);
        self::assertCount(1, $result['openid']);
        self::assertCount(1, $result['launch/patient']);

        self::assertSame(['user/Patient.read', 'user/Patient.cud'], self::identifiers($result['user/Patient']));
        self::assertSame(['patient/Observation.rs'], self::identifiers($result['patient/Observation']));
        self::assertSame(['system/Patient.read'], self::identifiers($result['system/Patient']));
    }

    /**
     * @return list<string>
     */
    private static function identifiers(ResourceScopeEntityList $list): array
    {
        /** @var list<ScopeEntity> $scopes */
        $scopes = $list->getArrayCopy();
        /** @var list<string> $identifiers */
        $identifiers = [];
        foreach ($scopes as $s) {
            $id = $s->getIdentifier();
            $identifiers[] = is_string($id) ? $id : '';
        }
        return $identifiers;
    }
}
