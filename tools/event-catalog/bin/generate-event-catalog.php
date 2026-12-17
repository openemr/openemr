#!/usr/bin/env php
<?php

/**
 * Regenerate docs/events/catalog.md, the reference of every event core dispatches.
 *
 * Parses every PHP file git tracks (except vendor, tests, tools, PHPStan baselines, and generated
 * FHIR/QDM models) and writes a Markdown reference of each event class: its
 * event names, every place it is dispatched, its public API, and the in-tree
 * listeners that use it. Notes the source can't express go in the notes file
 * and are shown under the class.
 *
 * A dev tool: it is autoloaded only through autoload-dev, so it is not part of
 * a release. Run by .github/workflows/refresh-event-catalog.yml, which opens a
 * pull request when the catalog changes. It needs no database.
 *
 *   php tools/event-catalog/bin/generate-event-catalog.php
 *   php tools/event-catalog/bin/generate-event-catalog.php --check
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use OpenEMR\Common\LicenseHeaders\GitFileLister;
use OpenEMR\EventCatalog\CatalogNotes;
use OpenEMR\EventCatalog\EventCatalogExtractor;
use OpenEMR\EventCatalog\MarkdownCatalogRenderer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * A required, non-empty string option.
 */
$stringOption = static function (InputInterface $input, string $name): string {
    $value = $input->getOption($name);
    if (!is_string($value) || $value === '') {
        throw new \InvalidArgumentException(sprintf('--%s must be a non-empty string.', $name));
    }
    return $value;
};

/**
 * Tracked PHP files the catalog scans, read lazily.
 *
 * @return \Generator<string, string>
 */
$sources = static function (GitFileLister $git, Filesystem $filesystem, string $projectDir): \Generator {
    foreach ($git->tracked() as $path) {
        $absolute = Path::join($projectDir, $path);
        if (EventCatalogExtractor::wantsPath($path) && is_file($absolute)) {
            yield $path => $filesystem->readFile($absolute);
        }
    }
};

(new SingleCommandApplication())
    ->setName('generate-event-catalog')
    ->setDescription('Regenerate the event catalog in docs/events/catalog.md')
    ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Catalog file, relative to the project root', 'docs/events/catalog.md')
    ->addOption('notes', null, InputOption::VALUE_REQUIRED, 'Hand-written notes file, relative to the project root', 'docs/events/catalog-notes.yaml')
    ->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; exit 1 if the catalog is out of date')
    ->addOption('project-dir', null, InputOption::VALUE_REQUIRED, 'Project root, absolute or relative to the working directory', dirname(__DIR__, 3))
    ->setCode(function (InputInterface $input, OutputInterface $output) use ($stringOption, $sources): int {
        $projectDir = $stringOption($input, 'project-dir');
        if (!Path::isAbsolute($projectDir)) {
            $workingDir = getcwd();
            if ($workingDir === false) {
                throw new \RuntimeException('A relative --project-dir needs a readable working directory.');
            }
            $projectDir = Path::makeAbsolute($projectDir, $workingDir);
        }
        $outputFile = Path::makeAbsolute($stringOption($input, 'output'), $projectDir);
        $notesFile = Path::makeAbsolute($stringOption($input, 'notes'), $projectDir);
        $filesystem = new Filesystem();

        $extractor = new EventCatalogExtractor();
        $catalog = $extractor->extract($sources(new GitFileLister($projectDir), $filesystem, $projectDir));
        foreach ($extractor->skipped() as $path) {
            $output->writeln(sprintf('<comment>Skipped %s: it does not parse.</comment>', $path));
        }
        foreach ($extractor->duplicates() as $duplicate) {
            // Modules may each declare the same non-event helper (ModuleManagerListener); only
            // a clash over an event class changes the catalog.
            if (!$catalog->isEvent($duplicate['fqcn'])) {
                continue;
            }
            $output->writeln(sprintf(
                '<comment>%s is declared in both %s and %s; the catalog uses %s.</comment>',
                $duplicate['fqcn'],
                $duplicate['dropped'],
                $duplicate['kept'],
                $duplicate['kept'],
            ));
        }
        $notes = $filesystem->exists($notesFile) ? CatalogNotes::fromFile($notesFile) : new CatalogNotes();
        foreach ($notes->unmatched($catalog) as $class) {
            $output->writeln(sprintf('<comment>The notes file has an entry for %s, which is not an event class in the catalog.</comment>', $class));
        }
        // Links are relative to wherever the catalog is written.
        $outputDir = Path::getDirectory($outputFile);
        $toRoot = Path::makeRelative($projectDir, $outputDir);
        $renderer = new MarkdownCatalogRenderer(
            $toRoot === '' ? '' : $toRoot . '/',
            Path::makeRelative(Path::join($projectDir, 'docs/events/README.md'), $outputDir),
        );
        $markdown = $renderer->render($catalog, $notes);

        $current = $filesystem->exists($outputFile) ? $filesystem->readFile($outputFile) : null;
        if ($input->getOption('check') === true) {
            if ($current === $markdown) {
                $output->writeln('The event catalog is up to date.');
                return Command::SUCCESS;
            }
            $output->writeln(sprintf('%s is out of date. Run: php tools/event-catalog/bin/generate-event-catalog.php', $stringOption($input, 'output')));
            return Command::FAILURE;
        }

        $filesystem->dumpFile($outputFile, $markdown);
        $output->writeln(sprintf(
            'Wrote %s: %d event classes, %d dispatch sites.',
            $stringOption($input, 'output'),
            count($catalog->events()),
            count($catalog->eventDispatches()),
        ));
        return Command::SUCCESS;
    })
    ->run();
