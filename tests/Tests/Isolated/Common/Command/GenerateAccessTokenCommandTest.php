<?php

/**
 * Covers the --patient guard in GenerateAccessTokenCommand::getScopesFromInput().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Command\GenerateAccessTokenCommand;
use OpenEMR\FHIR\SMART\SmartLaunchController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;

#[Group('isolated')]
final class GenerateAccessTokenCommandTest extends TestCase
{
    /**
     * "0" is a non-empty patient value: the guard must accept it so the command
     * proceeds to the patient lookup / context block instead of skipping it by
     * truthiness and issuing a launch token with no patient context.
     */
    public function testLaunchScopeWithPatientZeroIsAccepted(): void
    {
        self::assertNotEmpty($this->scopesFor(SmartLaunchController::CLIENT_APP_REQUIRED_LAUNCH_SCOPE, '0'));
    }

    public function testStandaloneLaunchScopeWithPatientZeroIsAccepted(): void
    {
        self::assertNotEmpty($this->scopesFor(SmartLaunchController::CLIENT_APP_STANDALONE_LAUNCH_SCOPE, '0'));
    }

    public function testLaunchScopeWithPatientUuidIsAccepted(): void
    {
        self::assertNotEmpty($this->scopesFor(SmartLaunchController::CLIENT_APP_REQUIRED_LAUNCH_SCOPE, 'a-patient-uuid'));
    }

    public function testLaunchScopeWithoutPatientIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--patient');
        $this->scopesFor(SmartLaunchController::CLIENT_APP_REQUIRED_LAUNCH_SCOPE, null);
    }

    public function testLaunchScopeWithEmptyPatientIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--patient');
        $this->scopesFor(SmartLaunchController::CLIENT_APP_STANDALONE_LAUNCH_SCOPE, '');
    }

    public function testNonLaunchScopeWithoutPatientIsAllowed(): void
    {
        self::assertNotEmpty($this->scopesFor('openid', null));
    }

    /**
     * @return ScopeEntity[]
     */
    private function scopesFor(string $clientScope, ?string $patient): array
    {
        $command = new GenerateAccessTokenCommand();
        $client = new ClientEntity();
        $client->setIdentifier('test-client');
        $client->setScopes([$clientScope]);
        $params = $patient === null ? [] : ['--patient' => $patient];
        $input = new ArrayInput($params, $command->getDefinition());
        $method = new \ReflectionMethod($command, 'getScopesFromInput');
        /** @var ScopeEntity[] $result */
        $result = $method->invoke($command, $input, $client);
        return $result;
    }
}
