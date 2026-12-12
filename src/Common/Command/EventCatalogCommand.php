<?php

/**
 * Regenerates docs/events/catalog.md, the reference of every event core dispatches
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use OpenEMR\Common\EventCatalog\CatalogNotes;
use OpenEMR\Common\EventCatalog\EventCatalogExtractor;
use OpenEMR\Common\EventCatalog\MarkdownCatalogRenderer;
use OpenEMR\Common\LicenseHeaders\GitFileLister;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

#[AsCommand(
    name: 'openemr:event-catalog',
    description: 'Regenerate the event catalog in docs/events/catalog.md'
)]
final class EventCatalogCommand extends Command
{
    /**
     * Declare the output, notes, check, and project-dir options.
     */
    protected function configure(): void
    {
        $this
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Catalog file, relative to the project root', 'docs/events/catalog.md')
            ->addOption('notes', null, InputOption::VALUE_REQUIRED, 'Hand-written notes file, relative to the project root', 'docs/events/catalog-notes.yaml')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; exit 1 if the catalog is out of date')
            ->addOption('project-dir', null, InputOption::VALUE_REQUIRED, 'Project root', dirname(__DIR__, 3))
            ->setHelp(<<<'HELP'
                Parses every PHP file git tracks (except vendor, tests, and generated
                FHIR/QDM models) and writes a Markdown reference of each event class:
                its event names, every place it is dispatched, its public API, and the
                in-tree listeners that use it. Notes the source can't express go in the
                notes file and are shown under the class.

                Run with --skip-globals; the command needs no database.

                Examples:
                  <info>php bin/console --skip-globals %command.name%</info>
                  <info>php bin/console --skip-globals %command.name% --check</info>
                HELP);
    }

    /**
     * Extract the catalog, render it, and write it, or with --check compare it to the committed file.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectDir = $this->stringOption($input, 'project-dir');
        $outputFile = Path::makeAbsolute($this->stringOption($input, 'output'), $projectDir);
        $notesFile = Path::makeAbsolute($this->stringOption($input, 'notes'), $projectDir);
        $filesystem = new Filesystem();

        $extractor = new EventCatalogExtractor();
        $catalog = $extractor->extract($this->sources(new GitFileLister($projectDir), $filesystem, $projectDir));
        foreach ($extractor->skipped() as $path) {
            $output->writeln(sprintf('<comment>Skipped %s: it does not parse.</comment>', $path));
        }
        $notes = $filesystem->exists($notesFile) ? CatalogNotes::fromFile($notesFile) : new CatalogNotes();
        $markdown = (new MarkdownCatalogRenderer())->render($catalog, $notes);

        $current = $filesystem->exists($outputFile) ? $filesystem->readFile($outputFile) : null;
        if ($input->getOption('check') === true) {
            if ($current === $markdown) {
                $output->writeln('The event catalog is up to date.');
                return Command::SUCCESS;
            }
            $output->writeln(sprintf('%s is out of date. Run: php bin/console --skip-globals %s', $this->stringOption($input, 'output'), $this->getName() ?? 'openemr:event-catalog'));
            return Command::FAILURE;
        }

        $filesystem->dumpFile($outputFile, $markdown);
        $output->writeln(sprintf(
            'Wrote %s: %d event classes, %d dispatch sites.',
            $this->stringOption($input, 'output'),
            count($catalog->events()),
            count($catalog->eventDispatches()),
        ));
        return Command::SUCCESS;
    }

    /**
     * Tracked PHP files the catalog scans, read lazily.
     *
     * @return \Generator<string, string>
     */
    private function sources(GitFileLister $git, Filesystem $filesystem, string $projectDir): \Generator
    {
        foreach ($git->tracked() as $path) {
            $absolute = Path::join($projectDir, $path);
            if (EventCatalogExtractor::wantsPath($path) && is_file($absolute)) {
                yield $path => $filesystem->readFile($absolute);
            }
        }
    }

    /**
     * A required, non-empty string option.
     */
    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException(sprintf('--%s must be a non-empty string.', $name));
        }
        return $value;
    }
}
