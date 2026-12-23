<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use Composer\Pcre\Preg;
    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseEncoding;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseGenerator;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguage;
    use OpenEMR\Modules\OpenPgp\Passphrase\PassphraseLanguageCatalog;
    use OpenEMR\Modules\OpenPgp\Passphrase\WordList;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class PassphraseGeneratorTest extends TestCase
    {
        private static function wordlistsDir(): string
        {
            return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/wordlists';
        }

        private static function moduleRoot(): string
        {
            return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp';
        }

        private static function englishCandidatePath(): string
        {
            $dir = self::wordlistsDir();
            foreach (['en-US.candidate.txt', 'en-US.txt', 'en.txt'] as $name) {
                $path = $dir . '/' . $name;
                if (is_readable($path)) {
                    return $path;
                }
            }
            self::fail('No English word list candidate found');
        }

        public function testEnglishCandidateMeetsEntropyGateAndUsesFourWords(): void
        {
            $list = WordList::fromFile(self::englishCandidatePath());
            $this->assertGreaterThanOrEqual(WordList::MIN_WORDS_FOR_ENTROPY, $list->count());
            $this->assertTrue($list->isUsable());
            $gen = new PassphraseGenerator($list);
            $this->assertSame(4, $gen->wordCount());
            $pass = $gen->generate();
            $this->assertMatchesRegularExpression('/^[a-z]+(-[a-z]+){3}$/', $pass);
            $this->assertSame(PassphraseEncoding::nfc($pass), $pass);
        }

        public function testUndersizedListIsRefused(): void
        {
            $words = [];
            for ($i = 0; $i < WordList::MIN_WORDS_FOR_ENTROPY - 1; $i++) {
                $words[] = 'w' . $i;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'wl');
            self::assertNotFalse($tmp);
            file_put_contents($tmp, implode("\n", $words));
            try {
                $list = WordList::fromFile($tmp);
                $this->assertFalse($list->isUsable());
                $this->expectException(OpenPgpCryptoException::class);
                $list->wordCountForPassphrase();
            } finally {
                unlink($tmp);
            }
        }

        public function testCatalogHidesCandidateLanguagesUntilReviewed(): void
        {
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $this->assertFalse(
                $catalog->isAvailable(PassphraseLanguage::EnglishStandard),
                'en-US must stay unavailable while status is candidate'
            );
            $this->assertFalse(
                $catalog->isAvailable(PassphraseLanguage::NorwegianBokmal),
                'nb must not be offered until reviewed'
            );
            $this->assertFalse(
                $catalog->isAvailable(PassphraseLanguage::Russian),
                'ru must not be offered until reviewed'
            );
            $this->assertSame([], $catalog->available());
        }

        public function testPasswordFallbackUnavailableWhenNoLanguageReviewed(): void
        {
            $catalog = PassphraseLanguageCatalog::fromModuleRoot(self::moduleRoot());
            $this->assertSame([], $catalog->available());

            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::PASSWORD_FALLBACK => '1',
            ]);
            $this->assertTrue($settings->isPasswordFallbackEnabled());
            $this->assertFalse(
                $settings->isPasswordFallbackEffectivelyEnabled($catalog),
                'password fallback must stay unavailable until a language is reviewed'
            );

            $this->expectException(OpenPgpCryptoException::class);
            $catalog->resolve('en-US');
        }

        public function testNorwegianCandidateMeetsEntropyWhenPresent(): void
        {
            $path = self::wordlistsDir() . '/nb.candidate.txt';
            if (!is_readable($path)) {
                $this->markTestSkipped('nb.candidate.txt not present');
            }
            $list = WordList::fromFile($path);
            $this->assertGreaterThanOrEqual(WordList::MIN_WORDS_FOR_ENTROPY, $list->count());
            $this->assertLessThanOrEqual(8000, $list->count());
        }

        public function testRussianCandidateMeetsEntropyWhenPresent(): void
        {
            $path = self::wordlistsDir() . '/ru.candidate.txt';
            if (!is_readable($path)) {
                $this->markTestSkipped('ru.candidate.txt not present');
            }
            $list = WordList::fromFile($path);
            $this->assertGreaterThanOrEqual(WordList::MIN_WORDS_FOR_ENTROPY, $list->count());
            foreach (array_slice($list->words(), 0, 20) as $word) {
                $this->assertSame(PassphraseEncoding::nfc($word), $word);
            }
            // Soft/hard sign cleanup awaits native-speaker review (ru is frozen).
        }

        public function testTenThousandSamplesHaveHighUniqueness(): void
        {
            $list = WordList::fromFile(self::englishCandidatePath());
            $gen = new PassphraseGenerator($list);
            $seen = [];
            for ($i = 0; $i < 10000; $i++) {
                $seen[$gen->generate()] = true;
            }
            $this->assertGreaterThan(9990, count($seen));
        }

        public function testHomophonePairsNotBothPresentInEnglishList(): void
        {
            $list = WordList::fromFile(self::englishCandidatePath());
            $pairs = file(self::wordlistsDir() . '/homophones-en.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertIsArray($pairs);
            foreach ($pairs as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $parts = Preg::split('/\s+/', $line);
                if (count($parts) < 2) {
                    continue;
                }
                $present = 0;
                foreach ($parts as $w) {
                    if ($list->contains($w)) {
                        $present++;
                    }
                }
                $this->assertLessThan(2, $present, 'Homophone pair both present: ' . $line);
            }
        }
    }
}
