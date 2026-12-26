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
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use Lcobucci\JWT\Signer\Key\InMemory;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Tools\OAuth2\ClientCredentialsAssertionGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

class CreateClientCredentialsAssertionSymfonyCommand extends Command
{
    public function __construct(private readonly Filesystem $filesystem = new Filesystem())
    {
        parent::__construct();
    }

    protected function configure()
    {
        $this
            ->setName('openemr:create-client-credentials-assertion')
            ->setDescription("Utility class to help test and use the client credentials grant assertion")
            ->addUsage('--site=default')
            ->setDefinition(
                new InputDefinition([
                    new InputOption('issuer', 'i', InputOption::VALUE_REQUIRED, 'JSON Web Token (JWT) Issuer.  This should be the The Client ID received from the OpenEMR registration. Used as the issuer and subject for the JWT'),
                    new InputOption('oauth-token-url', 'a', InputOption::VALUE_REQUIRED, 'OpenEMR OAuth2 Token URL is the audience of the JWT', 'https://localhost:9300/default/oauth2/token'),
                    new InputOption('print-jwks', 'k', InputOption::VALUE_NONE, 'Prints out the JSON Web Key Set public key that can be registered with OpenEMR for the client application'),
                ])
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rootPath = OEGlobalsBag::getInstance()->getProjectDir();

        $keyLocation = $rootPath . DIRECTORY_SEPARATOR . "tests" . DIRECTORY_SEPARATOR . "Tests" . DIRECTORY_SEPARATOR
            . "data" . DIRECTORY_SEPARATOR . "Unit" . DIRECTORY_SEPARATOR . "Common" . DIRECTORY_SEPARATOR . "Auth"
            . DIRECTORY_SEPARATOR . "Grant" . DIRECTORY_SEPARATOR;

        $jwks = $this->filesystem->readFile($keyLocation . 'jwk-public-valid.json');
        if ($input->getOption('print-jwks')) {
            $output->writeln("JSON Web Key Set (Public Key)");
            $output->writeln("WARNING - THIS IS FOR TESTING PURPOSES ONLY!");
            $output->writeln("DO NOT USE THIS IN PRODUCTION AS THE PRIVATE KEYS FOR THIS JWKS IS COMMITTED TO THE SOURCE CODE\n");
            $output->writeln($jwks . "\n");
            return Command::SUCCESS;
        }
        $clientId = $input->getOption('issuer');
        $oauthTokenUrl = $input->getOption('oauth-token-url');
        if (!is_string($clientId) || $clientId === '' || !is_string($oauthTokenUrl) || $oauthTokenUrl === '') {
            $output->writeln("Missing required arguments.");
            $output->writeln($this->getSynopsis());
            return Command::FAILURE;
        }

        $assertion = ClientCredentialsAssertionGenerator::generateAssertion(
            InMemory::file($keyLocation . 'openemr-rsa384-private.key'),
            InMemory::file($keyLocation . 'openemr-rsa384-public.pem'),
            $oauthTokenUrl,
            $clientId,
            ClientCredentialsAssertionGenerator::firstKid($jwks),
        );
        $output->writeln("Generated Client Credentials Assertion");
        $output->writeln($assertion);

        $output->writeln("\n\nSample CURL request using assertion: ");
        $assertionType = CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE;
        $scope = 'system/*.\$export system/*.\$bulkdata-status system/Group.\$export system/Patient.\$export '
        . 'system/Encounter.read system/Binary.read';
        $output->writeln("--> curl -k -X POST --data-urlencode \"client_assertion_type=$assertionType\" \\\n"
        . "  --data-urlencode \"client_assertion=$assertion\" \\\n"
        . "  --data-urlencode \"grant_type=client_credentials\" \\\n"
        . "  --data-urlencode \"scope=$scope\" $oauthTokenUrl");
        return Command::SUCCESS;
    }
}
