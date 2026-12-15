<?php

/**
 * CLI command to check an encounter's claim status with its payer in real
 * time, through the X12 partner's claim status API
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2025-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusClient;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusException;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusResponse;
use OpenEMR\Common\Utils\Json;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ClaimStatusCommand extends Command
{
    public function __construct(
        private readonly ?ClaimStatusRepository $repository = null,
        private readonly ?ClaimStatusClient $client = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('billing:claim-status')
            ->setDescription('Check an encounter\'s claim status with its payer through the X12 partner\'s claim status API')
            ->addArgument('encounter', InputArgument::REQUIRED, 'Encounter number')
            ->addOption('payer-level', 'l', InputOption::VALUE_REQUIRED, 'Payer to ask: 1 primary, 2 secondary, 3 tertiary (default: the level being billed)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the full response as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $encounter = $input->getArgument('encounter');
        if (!is_string($encounter) || !ctype_digit($encounter)) {
            $io->error('The encounter must be a number.');
            return Command::INVALID;
        }

        $levelOption = $input->getOption('payer-level');
        $level = null;
        if ($levelOption !== null) {
            if (!is_string($levelOption) || !in_array($levelOption, ['1', '2', '3'], true)) {
                $io->error('The payer level must be 1, 2 or 3.');
                return Command::INVALID;
            }
            $level = (int) $levelOption;
        }

        $repository = $this->repository ?? new ClaimStatusRepository(ServiceContainer::getCrypto());
        $client = $this->client ?? new ClaimStatusClient(ServiceContainer::getGuzzle());

        try {
            $target = $repository->forEncounter((int) $encounter, $level);
            $response = $client->check($target->partner, $target->inquiry);
        } catch (ClaimStatusException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if ($input->getOption('json') === true) {
            $output->writeln(Json::encode($response->body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::exitCode($response);
        }

        $io->text(sprintf(
            'Encounter %s, %s payer %s, date of service %s, tracking number %s',
            $encounter,
            ['', 'primary', 'secondary', 'tertiary'][$target->payerLevel],
            $target->payerName,
            $target->inquiry->dateOfService->format('Y-m-d'),
            $target->inquiry->trackingNumber,
        ));

        $rows = [];
        foreach ($response->statuses() as $line) {
            $rows[] = [
                trim($line->categoryCode . ' ' . $line->category),
                trim($line->statusCode . ' ' . $line->status),
                $line->effectiveDate,
                $line->submittedAmount,
                $line->amountPaid,
                $line->paidDate,
                $line->checkNumber,
            ];
        }
        if ($rows !== []) {
            $io->table(['Category', 'Status', 'Effective', 'Billed', 'Paid', 'Paid date', 'Check'], $rows);
        }

        $errors = $response->errors();
        if ($errors !== []) {
            $io->error($errors);
        } elseif ($rows === []) {
            $io->warning('The payer returned HTTP ' . $response->httpStatus . ' with no claim status; rerun with --json to see the response.');
        }

        return self::exitCode($response);
    }

    private static function exitCode(ClaimStatusResponse $response): int
    {
        return $response->httpStatus >= 200 && $response->httpStatus < 300 && $response->errors() === []
            ? Command::SUCCESS
            : Command::FAILURE;
    }
}
