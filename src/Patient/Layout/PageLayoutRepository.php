<?php

/**
 * The page layouts a site can choose: the ones core ships, in
 * interface/patient_file/summary/layouts/, and the site's own, in
 * sites/<site>/documents/custom_menus/patient_layouts/ (the same folder custom patient menus
 * use). A layout's id is its file name without .json. A site file can't replace a core
 * layout, so Classic is always there to fall back on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerInterface;

final class PageLayoutRepository
{
    /** Today's Dashboard, with every card on one page. */
    public const CLASSIC = 'classic';

    /** The global that holds the site's layout id. */
    public const GLOBAL_NAME = 'patient_page_layout';

    /** @var array<string, string>|null layout id => file, core first */
    private ?array $files = null;

    public function __construct(
        private readonly string $coreDir,
        private readonly ?string $siteDir,
        private readonly PageLayoutParser $parser,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The layouts of the site OpenEMR is running for.
     */
    public static function forSite(OEGlobalsBag $globals): self
    {
        $siteDir = $globals->getString('OE_SITE_DIR');

        return new self(
            $globals->getProjectDir() . '/interface/patient_file/summary/layouts',
            $siteDir === '' ? null : $siteDir . '/documents/custom_menus/patient_layouts',
            new PageLayoutParser(),
            ServiceContainer::getLogger(),
        );
    }

    /**
     * The layout the site chose in Globals.
     */
    public function active(OEGlobalsBag $globals): PageLayout
    {
        return $this->get($globals->getString(self::GLOBAL_NAME));
    }

    /**
     * The layout with this id. Classic when the id is empty, unknown, or names a file that
     * can't be used; the problem goes to the log.
     */
    public function get(string $id): PageLayout
    {
        if ($id !== '' && $id !== self::CLASSIC) {
            $layout = $this->load($id);
            if ($layout !== null) {
                return $layout;
            }
            $this->logger->warning('Patient page layout not usable; showing Classic', ['layout' => $id]);
        }

        $classic = $this->load(self::CLASSIC);
        if ($classic === null) {
            throw new \LogicException('The Classic patient page layout is missing or invalid');
        }

        return $classic;
    }

    /**
     * The layouts that can be used, as id => label (untranslated), Classic first.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];
        foreach (array_keys($this->files()) as $id) {
            $layout = $this->load($id);
            if ($layout !== null) {
                $labels[$id] = $layout->label;
            }
        }

        return $labels;
    }

    /**
     * The choices for the patient_page_layout global: id => translated label, Classic first.
     * Classic is always there, even where the layout folders can't be found (as in the
     * installer).
     *
     * @return array<string, string>
     */
    public function globalsOptions(): array
    {
        $options = [self::CLASSIC => xl('Classic')];
        foreach ($this->labels() as $id => $label) {
            if ($id !== self::CLASSIC) {
                // Labels come from layout files, so they translate like layout labels.
                $options[$id] = xl_layout_label($label);
            }
        }

        return $options;
    }

    private function load(string $id): ?PageLayout
    {
        $file = $this->files()[$id] ?? null;
        if ($file === null) {
            return null;
        }
        $json = file_get_contents($file);
        if ($json === false) {
            $this->logger->error('Patient page layout file could not be read', ['file' => $file]);
            return null;
        }
        try {
            return $this->parser->parse($id, $json);
        } catch (InvalidPageLayoutException $e) {
            $this->logger->error('Patient page layout file is invalid', ['file' => $file, 'exception' => $e]);
            return null;
        }
    }

    /**
     * @return array<string, string> layout id => file, core first, Classic first of all
     */
    private function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        $files = [];
        foreach (self::jsonFiles($this->coreDir) as $id => $file) {
            $files[$id] = $file;
        }
        if ($this->siteDir !== null) {
            foreach (self::jsonFiles($this->siteDir) as $id => $file) {
                if (array_key_exists($id, $files)) {
                    $this->logger->warning('Site patient page layout has the id of a core layout; ignored', ['file' => $file]);
                    continue;
                }
                $files[$id] = $file;
            }
        }
        if (array_key_exists(self::CLASSIC, $files)) {
            $files = [self::CLASSIC => $files[self::CLASSIC]] + $files;
        }

        return $this->files = $files;
    }

    /**
     * @return array<string, string> layout id => file, by id
     */
    private static function jsonFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $paths = glob($dir . '/*.json');
        $files = [];
        foreach ($paths === false ? [] : $paths as $path) {
            $files[basename($path, '.json')] = $path;
        }
        ksort($files);

        return $files;
    }
}
