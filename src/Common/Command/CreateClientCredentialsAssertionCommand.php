<?php

/**
 * CreateClientCredentialsAssertion Is a helper utility to create a Client Credentials Grant assertion statement as
 * well as print out the Public JSON Web Key Set that can be used for a test System App.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use Lcobucci\JWT\Signer\Key\InMemory;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Command\Runner\CommandContext;
use OpenEMR\Tools\OAuth2\ClientCredentialsAssertionGenerator;
use Symfony\Component\Filesystem\Filesystem;

class CreateClientCredentialsAssertionCommand implements IOpenEMRCommand
{
    public function __construct(private readonly Filesystem $filesystem = new Filesystem())
    {
    }

    /**
     * Returns the summary description of this command.
     * @param CommandContext $context
     * @return string
     */
    public function getDescription(CommandContext $context): string
    {
        return "utility class to help test and use the client credentials grant assertion";
    }

    /**
     * Prints out how to use this command.
     * @param CommandContext $context
     */
    public function printUsage(CommandContext $context): void
    {
        echo "Command Usage: " . $context->getScriptName() . " -c CreateClientCredentialsAssertion -i <JWT_Issuer> "
            . " -a <OpenEMR_OAUTH2_Token_URL>\n";
        echo "-i <CLIENT_ID> The Client ID received from the OpenEMR registration. Used as the issuer and subject for the JWT\n";
        echo "-a <OpenEMR_OAUTH2_Token_URL> is the audience of the JWT which should be the OpenEMR Oauth2 Token URL Endpoint\n";
        echo "-h Prints out this help message\n";
        echo "-k Prints out the JSON Web Key Set public key that can be registered with OpenEMR for the client application\n\n";
    }

    /**
     * Runs the command
     * @param CommandContext $context
     * @throws \Exception
     */
    public function execute(CommandContext $context): void
    {
        echo "Executing command 'CreateClientCredentialsAssertion'\n";
        $opts = getopt('c:i:a:hk');

        $keyLocation = $context->getRootPath() . "tests" . DIRECTORY_SEPARATOR . "Tests" . DIRECTORY_SEPARATOR
            . "data" . DIRECTORY_SEPARATOR . "Unit" . DIRECTORY_SEPARATOR . "Common" . DIRECTORY_SEPARATOR . "Auth"
            . DIRECTORY_SEPARATOR . "Grant" . DIRECTORY_SEPARATOR;

        $jwks = $this->filesystem->readFile($keyLocation . 'jwk-public-valid.json');
        if (isset($opts['k'])) {
            echo "JSON Web Key Set (Public Key)\n";
            echo "WARNING - THIS IS FOR TESTING PURPOSES ONLY!\n";
            echo "DO NOT USE THIS IN PRODUCTION AS THE PRIVATE KEYS FOR THIS JWKS IS COMMITTED TO THE SOURCE CODE\n\n";
            echo $jwks . "\n\n";
            return;
        }

        $oauthTokenUrl = $opts['a'] ?? null;
        $clientId = $opts['i'] ?? null;
        if (!is_string($oauthTokenUrl) || $oauthTokenUrl === '' || !is_string($clientId) || $clientId === '') {
            echo "Missing required arguments.\n";
            $this->printUsage($context);
            return;
        }
        $assertion = ClientCredentialsAssertionGenerator::generateAssertion(
            InMemory::file($keyLocation . 'openemr-rsa384-private.key'),
            InMemory::file($keyLocation . 'openemr-rsa384-public.pem'),
            $oauthTokenUrl,
            $clientId,
            ClientCredentialsAssertionGenerator::firstKid($jwks),
        );
        echo "Generated Client Credentials Assertion\n";
        echo $assertion . "\n";

        echo "\n\nSample CURL request using assertion: \n";
        $assertionType = CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE;
        $scope = 'system/*.\$export system/*.\$bulkdata-status system/Group.\$export system/Patient.\$export '
        . 'system/Encounter.read system/Binary.read';
        echo "--> curl -k -X POST --data-urlencode \"client_assertion_type=$assertionType\" \\\n"
        . "  --data-urlencode \"client_assertion=$assertion\" \\\n"
        . "  --data-urlencode \"grant_type=client_credentials\" \\\n"
        . "  --data-urlencode \"scope=$scope\" $oauthTokenUrl\n";
    }
}
