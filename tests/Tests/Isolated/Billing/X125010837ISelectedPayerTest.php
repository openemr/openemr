<?php

/**
 * Contract check that 837I and UB-04 accept an optional nullable payer ID
 * so existing callers keep using the stored billing.payer_id while Billing
 * Manager tasks pass the biller's selected payer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\Claim;
use OpenEMR\Billing\X125010837I;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

#[Group('isolated')]
final class X125010837ISelectedPayerTest extends TestCase
{
    public function testGenerateX12837IAcceptsOptionalNullablePayerId(): void
    {
        $method = new ReflectionMethod(X125010837I::class, 'generateX12837I');
        $params = $method->getParameters();
        $this->assertCount(6, $params);

        $payerParam = $params[5];
        $this->assertSame('payerId', $payerParam->getName());
        $this->assertTrue($payerParam->isOptional());
        $this->assertNull($payerParam->getDefaultValue());
        $type = $payerParam->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame('string', $type->getName());
        $this->assertTrue($type->allowsNull());
    }

    public function testClaimConstructorAcceptsPayerIdAsFourthParameter(): void
    {
        $ctor = new ReflectionMethod(Claim::class, '__construct');
        $params = $ctor->getParameters();
        $this->assertGreaterThanOrEqual(4, count($params));
        $this->assertSame('payerId', $params[3]->getName());
        $this->assertTrue($params[3]->isOptional());
        $this->assertNull($params[3]->getDefaultValue());
    }
}
