<?php

/**
 * Isolated tests for PageLayoutRepository: core and site layout files, and falling back to
 * Classic.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Layout;

use OpenEMR\Patient\Layout\PageLayoutParser;
use OpenEMR\Patient\Layout\PageLayoutRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class PageLayoutRepositoryTest extends TestCase
{
    private string $root;

    private MessageLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new MessageLogger();
        $this->root = sys_get_temp_dir() . '/page-layouts-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/core', 0o777, true);
        mkdir($this->root . '/site', 0o777, true);
        $classic = file_get_contents(dirname(__DIR__, 5) . '/interface/patient_file/summary/layouts/classic.json');
        self::assertIsString($classic);
        file_put_contents($this->root . '/core/classic.json', $classic);
        file_put_contents($this->root . '/core/alpha.json', self::layout('Alpha'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*/*.json') ?: [] as $file) {
            unlink($file);
        }
        foreach (['core', 'site'] as $dir) {
            rmdir($this->root . '/' . $dir);
        }
        rmdir($this->root);
    }

    #[Test]
    public function siteLayoutsFollowTheCoreOnesWithClassicFirst(): void
    {
        file_put_contents($this->root . '/site/front_desk.json', self::layout('Front Desk'));

        self::assertSame(
            ['classic' => 'Classic', 'alpha' => 'Alpha', 'front_desk' => 'Front Desk'],
            $this->repository()->labels()
        );
        self::assertSame('Front Desk', $this->repository()->get('front_desk')->label);
    }

    #[Test]
    public function aSiteFileCantReplaceACoreLayout(): void
    {
        file_put_contents($this->root . '/site/classic.json', self::layout('Not Classic'));

        self::assertSame('Classic', $this->repository()->get('classic')->label);
        self::assertSame(['Site patient page layout has the id of a core layout; ignored'], $this->logged());
    }

    #[Test]
    public function anInvalidLayoutIsLeftOutAndFallsBackToClassic(): void
    {
        file_put_contents($this->root . '/site/broken.json', '{"pages": []}');
        $repository = $this->repository();

        self::assertArrayNotHasKey('broken', $repository->labels());
        self::assertSame('classic', $repository->get('broken')->id);
        self::assertContains('Patient page layout file is invalid', $this->logged());
        self::assertContains('Patient page layout not usable; showing Classic', $this->logged());
    }

    #[Test]
    public function noChoiceOrAnUnknownOneMeansClassic(): void
    {
        $repository = $this->repository();

        self::assertSame('classic', $repository->get('')->id);
        self::assertSame('classic', $repository->get('nowhere')->id);
        self::assertSame(['Patient page layout not usable; showing Classic'], $this->logged());
    }

    #[Test]
    public function aMissingSiteFolderIsFine(): void
    {
        $repository = new PageLayoutRepository($this->root . '/core', $this->root . '/missing', new PageLayoutParser(), $this->logger);

        self::assertSame(['classic' => 'Classic', 'alpha' => 'Alpha'], $repository->labels());
    }

    #[Test]
    public function withoutClassicThereIsNothingToFallBackOn(): void
    {
        unlink($this->root . '/core/classic.json');

        $this->expectException(\LogicException::class);

        $this->repository()->get('');
    }

    private function repository(): PageLayoutRepository
    {
        return new PageLayoutRepository($this->root . '/core', $this->root . '/site', new PageLayoutParser(), $this->logger);
    }

    /**
     * @return list<string>
     */
    private function logged(): array
    {
        return $this->logger->messages;
    }

    private static function layout(string $label): string
    {
        return (string) json_encode([
            'label' => $label,
            'pages' => [['id' => 'dashboard', 'main' => ['@fixed'], 'side' => ['@fixed']]],
        ]);
    }
}
