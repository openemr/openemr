<?php

/**
 * Passphrase word-list languages (separate from the OpenEMR UI language).
 *
 * Codes match OpenEMR language *names* using BCP-47-style tags (en-US for
 * English Standard, nb for Norwegian, etc.). A language is only offered in
 * settings when its wordlists/<code>.status is "reviewed" and the list meets
 * the entropy threshold.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Passphrase;

enum PassphraseLanguage: string
{
    case EnglishStandard = 'en-US';
    case EnglishIndian = 'en-IN';
    case Albanian = 'sq';
    case Arabic = 'ar';
    case Armenian = 'hy';
    case BahasaIndonesia = 'id';
    case ChineseSimplified = 'zh-Hans';
    case ChineseTraditional = 'zh-Hant';
    case Czech = 'cs';
    case Danish = 'da';
    case Dutch = 'nl';
    case Finnish = 'fi';
    case FrenchCanadian = 'fr-CA';
    case FrenchStandard = 'fr-FR';
    case German = 'de';
    case Greek = 'el';
    case Hebrew = 'he';
    case Hindi = 'hi';
    case Italian = 'it';
    case Japanese = 'ja';
    case Marathi = 'mr';
    case Persian = 'fa';
    case Polish = 'pl';
    case PortugueseBrazilian = 'pt-BR';
    case PortugueseEuropean = 'pt-PT';
    case Romanian = 'ro';
    case Russian = 'ru';
    case SpanishLatinAmerican = 'es-419';
    case SpanishSpain = 'es-ES';
    case Swedish = 'sv';
    case Tamil = 'ta';
    case Turkish = 'tr';
    case Ukrainian = 'uk';
    case Vietnamese = 'vi';
    case NorwegianBokmal = 'nb';

    public function wordListFileName(): string
    {
        return $this->value . '.txt';
    }

    public function statusFileName(): string
    {
        return $this->value . '.status';
    }

    public function openEmrName(): string
    {
        return match ($this) {
            self::EnglishStandard => 'English (Standard)',
            self::EnglishIndian => 'English (Indian)',
            self::Albanian => 'Albanian',
            self::Arabic => 'Arabic',
            self::Armenian => 'Armenian',
            self::BahasaIndonesia => 'Bahasa Indonesia',
            self::ChineseSimplified => 'Chinese (Simplified)',
            self::ChineseTraditional => 'Chinese (Traditional)',
            self::Czech => 'Czech',
            self::Danish => 'Danish',
            self::Dutch => 'Dutch',
            self::Finnish => 'Finnish',
            self::FrenchCanadian => 'French (Canadian)',
            self::FrenchStandard => 'French (Standard)',
            self::German => 'German',
            self::Greek => 'Greek',
            self::Hebrew => 'Hebrew',
            self::Hindi => 'Hindi',
            self::Italian => 'Italian',
            self::Japanese => 'Japanese',
            self::Marathi => 'Marathi',
            self::Persian => 'Persian',
            self::Polish => 'Polish',
            self::PortugueseBrazilian => 'Portuguese (Brazilian)',
            self::PortugueseEuropean => 'Portuguese (European)',
            self::Romanian => 'Romanian',
            self::Russian => 'Russian',
            self::SpanishLatinAmerican => 'Spanish (Latin American)',
            self::SpanishSpain => 'Spanish (Spain)',
            self::Swedish => 'Swedish',
            self::Tamil => 'Tamil',
            self::Turkish => 'Turkish',
            self::Ukrainian => 'Ukrainian',
            self::Vietnamese => 'Vietnamese',
            self::NorwegianBokmal => 'Norwegian',
        };
    }
}
