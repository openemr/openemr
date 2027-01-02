<?php

/**
 * Keeps renamed classes reachable by their old names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\BC;

/**
 * An autoloader for class names that were renamed to PascalCase or moved into a namespace.
 *
 * Each renamed class's own file declares its old name with class_alias(), so
 * type declarations and instanceof checks that use the old name keep working
 * once the class has loaded. PHP doesn't autoload for those, so this loader
 * covers the other order: code that names the old class first. It loads the
 * new class, whose file makes the alias, and emits a deprecation.
 *
 * The deprecation is best-effort. Once the new class has loaded, later uses
 * of the old name resolve to the alias and never reach this loader, so they
 * emit nothing. They keep working either way.
 *
 * It runs only when no other autoloader finds a class, so code that uses the
 * new names never reaches it. A stub class under the old name would fail the
 * same naming check, which is why the old names are aliases.
 */
final class LegacyClassNames
{
    /**
     * New name => old name. Each old name is deprecated and will be removed.
     */
    private const RENAMED = [
        \OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHcfaPdf::class => 'OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHCFA_PDF',
        \OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHcfaPdfImg::class => 'OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHCFA_PDF_IMG',
        \OpenEMR\Billing\BillingProcessor\Tasks\GeneratorUb04FormPdf::class => 'OpenEMR\Billing\BillingProcessor\Tasks\GeneratorUB04Form_PDF',
        \OpenEMR\Billing\Company::class => 'Company',
        \OpenEMR\Billing\InsuranceCompany::class => 'InsuranceCompany',
        \OpenEMR\Billing\InsuranceNumbers::class => 'InsuranceNumbers',
        \OpenEMR\Billing\OFX::class => 'OFX',
        \OpenEMR\Billing\POSRef::class => 'POSRef',
        \OpenEMR\Billing\Provider::class => 'Provider',
        \OpenEMR\Billing\X12Partner::class => 'X12Partner',
        \OpenEMR\Common\Auth\Totp::class => 'Totp',
        \OpenEMR\Common\TreeMenu\TreeMenu::class => 'HTML_TreeMenu',
        \OpenEMR\Common\TreeMenu\TreeMenuDhtml::class => 'HTML_TreeMenu_DHTML',
        \OpenEMR\Common\TreeMenu\TreeMenuListbox::class => 'HTML_TreeMenu_Listbox',
        \OpenEMR\Common\TreeMenu\TreeMenuPresentation::class => 'HTML_TreeMenu_Presentation',
        \OpenEMR\Common\TreeMenu\TreeNode::class => 'HTML_TreeNode',
        \OpenEMR\Core\Controller::class => 'Controller',
        \OpenEMR\Cqm\PQRIXml::class => 'PQRIXml',
        \OpenEMR\Cqm\QRDAXml::class => 'QRDAXml',
        \OpenEMR\Cqm\XmlWriterOemr::class => 'XmlWriterOemr',
        \OpenEMR\Documents\Document::class => 'Document',
        \OpenEMR\Documents\Note::class => 'Note',
        \OpenEMR\Documents\Storage\CouchDB::class => 'CouchDB',
        \OpenEMR\Documents\Thumbnail\Thumbnail::class => 'Thumbnail',
        \OpenEMR\Documents\Thumbnail\ThumbnailGenerator::class => 'ThumbnailGenerator',
        \OpenEMR\Forms\FeeSheet\Review\FeeSheetOption::class => 'fee_sheet_option',
        \OpenEMR\Hl7\HandlerHl7V2::class => 'Handler_HL7v2',
        \OpenEMR\Hl7\ParserHl7V2::class => 'Parser_HL7v2',
        \OpenEMR\Installer\Installer::class => 'Installer',
        \OpenEMR\Pdf\ConfigMpdf::class => 'OpenEMR\Pdf\Config_Mpdf',
        \OpenEMR\Pdf\PdfLabel::class => 'PDF_Label',
        \OpenEMR\Pdf\RotatedTextPdf::class => 'eFPDF',
        \OpenEMR\Rx\Person::class => 'Person',
        \OpenEMR\Rx\Pharmacy::class => 'Pharmacy',
        \OpenEMR\Rx\Prescription::class => 'Prescription',
        \OpenEMR\Rx\PrescriptionPatient::class => 'PrescriptionPatient',
        \OpenEMR\Services\Email\MyMailer::class => 'MyMailer',
        'OpenEMR\TherapyGroups\Models\GroupStatuses' => 'Group_Statuses',
        'OpenEMR\TherapyGroups\Models\TherapyGroups' => 'Therapy_Groups',
        'OpenEMR\TherapyGroups\Models\TherapyGroupsCounselors' => 'Therapy_Groups_Counselors',
        'OpenEMR\TherapyGroups\Models\TherapyGroupsEncounters' => 'Therapy_Groups_Encounters',
        'OpenEMR\TherapyGroups\Models\TherapyGroupsEvents' => 'Therapy_Groups_Events',
        'OpenEMR\TherapyGroups\Models\TherapyGroupsParticipants' => 'Therapy_groups_participants',
    ];

    /**
     * Names that changed only in case. PHP ignores case in class names, but
     * the classmap and PSR-4 lookups do not, so the old spelling needs help
     * to load. Once loaded, it resolves to the same class, so it stays valid.
     */
    private const RECASED = [
        'ERxGlobals',
        'ERxSoap',
        'ERxStore',
        \OpenEMR\Common\Http\OeHttp::class,
        \OpenEMR\Common\Http\OeHttpRequest::class,
        \OpenEMR\Common\Http\OeHttpResponse::class,
        \OpenEMR\Common\Http\OeOAuth::class,
    ];

    public static function register(): void
    {
        spl_autoload_register(self::load(...));
    }

    public static function load(string $class): void
    {
        foreach (self::RECASED as $new) {
            if (strcasecmp($class, $new) !== 0) {
                continue;
            }
            // The new spelling missed too; there is nothing else to try.
            if ($class === $new) {
                return;
            }
            // class_exists() can't load the new spelling from here: PHP guards
            // against recursive autoloading by the lowercased name, which both
            // spellings share. spl_autoload_call() runs the loaders directly.
            spl_autoload_call($new);
            return;
        }
        foreach (self::RENAMED as $new => $old) {
            if (strcasecmp($class, $old) !== 0) {
                continue;
            }
            if (!class_exists($new)) {
                return;
            }
            // The new class's file declares the alias; make it here if a file did not.
            if (!class_exists($class, false)) {
                class_alias($new, $class);
            }
            // Emit last: in error mode it throws, and the alias must already exist.
            Deprecation::emit('Class ' . $old . ' is renamed to ' . $new . '.');
            return;
        }
    }
}
