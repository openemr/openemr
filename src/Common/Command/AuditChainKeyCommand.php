<?php

/**
 * Command line control for restarting the audit chain or rotating its key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Logging\Audit\AuditChainActivationException;
use OpenEMR\Common\Logging\Audit\AuditChainEpochKind;
use OpenEMR\Common\Logging\Audit\AuditChainKeyChange;
use OpenEMR\Common\Logging\Audit\AuditChainKeyManager;
use OpenEMR\Common\Logging\Audit\AuditChainRefusal;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'openemr:audit-chain-key',
    description: 'Rotate the audit chain key, or restart the chain after the key is lost'
)]
final class AuditChainKeyCommand extends Command
{
    /**
     * The console runner builds commands with no arguments. Tests pass a manager.
     */
    public function __construct(private readonly ?AuditChainKeyManager $manager = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'rotate or restart')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Name of the person responsible for this change')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why the change is needed')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Carry out the change. Without it nothing changes')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default')
            ->setHelp(<<<'HELP'
                Opens a new epoch of the audit chain with a new key. Stored audit rows
                are never changed. The change is recorded in the audit log and shown
                on the Audit Log Tamper Report.

                rotate   Planned key change. The current chain must verify.
                restart  Recovery after a lost key or a damaged chain. The tamper
                         report shows the restart permanently.

                Run as the web server user. See Documentation/audit-chain-key.md.

                Example:
                  <info>php bin/console %command.name% rotate --actor="Jane Doe" --reason="Annual rotation" --confirm</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $kind = match ($input->getArgument('action')) {
            'rotate' => AuditChainEpochKind::Rotation,
            'restart' => AuditChainEpochKind::Restart,
            default => null,
        };
        if ($kind === null) {
            $io->error('The action must be rotate or restart.');

            return Command::INVALID;
        }

        try {
            $change = new AuditChainKeyChange($kind, self::option($input, 'actor'), self::option($input, 'reason'), self::osAccount());
            if ($input->getOption('confirm') !== true) {
                $io->warning('Nothing was changed. Add --confirm to carry out this ' . $kind->value . '. It cannot be undone.');

                return Command::FAILURE;
            }
            $epoch = ($this->manager ?? self::manager())->apply($change);
        } catch (AuditChainRefusal $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        } catch (AuditChainActivationException $activation) {
            ServiceContainer::getLogger()->error('The audit chain key activation failed after commit', [
                'epoch' => $activation->epoch->number,
                'kind' => $activation->epoch->kind->value,
                'archivedFile' => $activation->archivedFile,
                'exception' => $activation,
            ]);
            $io->error(sprintf(
                'Audit chain epoch %s (%s) is already open in the database and the new key was archived as %s, but audit-chain.key was not updated. Do not run this command again. Copy %s to audit-chain.key (mode 0600, owned by the web server user) and to the other web servers, then run the Audit Log Tamper Report.',
                $activation->epoch->number,
                $activation->epoch->kind->value,
                $activation->archivedFile,
                $activation->archivedFile,
            ));

            return Command::FAILURE;
        } catch (DbalException | \RuntimeException $failure) {
            ServiceContainer::getLogger()->error('The audit chain key change failed', ['exception' => $failure]);
            $io->error('The audit chain key change failed. See the error log, then run the Audit Log Tamper Report.');

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Audit chain epoch %s opened (%s). Condition found: %s. New key fingerprint: %s. Back up the audit-chain key files now.',
            $epoch->number,
            $epoch->kind->value,
            $epoch->previousState->value,
            $epoch->keyId,
        ));

        return Command::SUCCESS;
    }

    private static function manager(): AuditChainKeyManager
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            throw new AuditChainRefusal('Run this command without --skip-globals.');
        }

        return EventAuditLogger::chainKeyManager($siteDir);
    }

    private static function option(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }

    private static function osAccount(): string
    {
        try {
            $process = new Process(PHP_OS_FAMILY === 'Windows' ? ['whoami'] : ['id', '-un']);
            $process->run();
            $account = trim($process->getOutput());
        } catch (ProcessExceptionInterface) {
            $account = '';
        }

        return $account === '' ? 'unknown' : mb_substr($account, 0, 255);
    }
}
