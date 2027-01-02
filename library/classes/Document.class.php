<?php

/**
 * Document - This class is the logical representation of a physical file on some system somewhere
 * that can be referenced with a URL of some type. This URL is not necessarily a web url,
 * it could be a file URL or reference to a BLOB in a db.
 * It is implicit that a document can have other related tables to it at least a one document to many notes
 *  which join on a documents id and categories which do the same.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Documents;

use BadMethodCallException;
use Composer\Pcre\Preg;
use DateTime;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\ORDataObject\ORDataObject;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\DocumentStoragePath;
use OpenEMR\Documents\Storage\CouchDB;
use OpenEMR\Documents\Thumbnail\Thumbnail;
use OpenEMR\Events\PatientDocuments\HeldDocumentNotice;
use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEventNotifier;
use OpenEMR\Events\PatientDocuments\PatientDocumentStoreOffsite;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class Document extends ORDataObject
{
    /**
     * @var EventDispatcherInterface $eventDispatcher
     */
    private $eventDispatcher;

    private readonly PatientDocumentCreatedEventNotifier $documentCreatedNotifier;

    private readonly HeldDocumentNotice $createdNotice;

    public const TABLE_NAME = "documents";

    /**
     * Use the native filesystem to store files at
     */
    public const STORAGE_METHOD_FILESYSTEM = 0;

    /**
     * Use CouchDb to store files at
     */
    public const STORAGE_METHOD_COUCHDB = 1;

    /**
     * Flag that the encryption is on.
     */
    public const ENCRYPTED_ON = 1;

    /**
     * Flag the encryption is off.
     */
    public const ENCRYPTED_OFF = 0;

    /**
     * Date format for the expires field
     */
    public const EXPIRES_DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * Calculate the storage path for a document.
     *
     * This encapsulates the (legacy) logic for determining where a document
     * should be stored, including path sanitization and the random subdirectory
     * behavior for non-patient documents.
     *
     * Note: The patientId is only mutated to 0 when there's no higher level path
     * AND the patient ID is invalid. In other cases it's returned unchanged.
     * This matches the legacy behavior where $patient_id was conditionally
     * reassigned before being used in set_foreign_id().
     *
     * @param string $higherLevelPath Optional subdirectory path (will be sanitized)
     * @param int|string $patientId Patient ID or identifier string
     * @param int $pathDepth Current path depth
     * @param int $randomSubdir Random subdirectory number (1-10000) for non-patient docs
     * @return array{relativePath: string, depth: int, patientId: int|string}
     */
    public static function calculateStoragePath(
        string $higherLevelPath,
        int|string $patientId,
        int $pathDepth,
        int $randomSubdir,
    ): array {
        return DocumentStoragePath::calculate($higherLevelPath, $patientId, $pathDepth, $randomSubdir);
    }

    /**
     * @var string Binary of Unique User Identifier that is for both external reference to this entity and for future offline use.
     */
    public $uuid;

    /*
    *  DB unique identifier reference to A PATIENT RECORD, this is not unique in the document table. For actual foreign
    *  keys to a NON-Patient record use foreign_reference_id.  For backwards compatibility we ONLY use this for patient
    *  documents.
    *   @public int
    */
    public $foreign_id;

    /**
     * DB Unique identifier reference to another table record in the database.  This is not unique in the document. The
     * table that this record points to is in the $foreign_reference_table
     *
     * @public int
     */
    public $foreign_reference_id;

    /**
     * Database table name for the foreign_reference_id.  This value must be populated if $foreign_reference_id is
     * populated.
     *
     * @public string
     */
    public $foreign_reference_table;

    /*
    *   Enumerated DB field which is met information about how to use the URL
    *   @public int can also be a the properly enumerated string
    */
    public $type;

    /*
    *   Array mapping of possible for values for the type variable
    *   mapping is array text name to index
    *   @public array
    */
    public $type_array = [];

    /*
    *   Size of the document in bytes if that is available
    *   @public int
    */
    public $size;

    /*
    *   Date the document was first persisted
    *   @public string
    */
    public $date;

    /**
     * @public string at which the document can no longer be accessed.
     */
    public $date_expires;

    /*
    *   URL which point to the document, may be a file URL, a web URL, a db BLOB URL, or others
    *   @public string
    */
    public $url;

    /*
    *   URL which point to the thumbnail document, may be a file URL, a web URL, a db BLOB URL, or others
    *   @public string
    */
    public $thumb_url;

    /*
    *   Mimetype of the document if available
    *   @public string
    */
    public $mimetype;

    /*
    *   If the document is a multi-page format like tiff and has at least 1 page this will be 1 or greater,
    *   if a non-multi-page format this should be null or empty
    *   @public int
    */
    public $pages;

    /*
    *   Foreign key identifier of who initially persisted the document,
    *   potentially ownership could be changed but that would be up to an external non-document object process
    *   @public int
    */
    public $owner;

    /*
    *   Timestamp of the last time the document was changed and persisted, auto maintained by DB,
    *   manually change at your own peril
    *   @public int
    */
    public $revision;

    /*
    * Date (YYYY-MM-DD) logically associated with the document, e.g. when a picture was taken.
    * @public string
    */
    public $docdate;

    /*
    * hash key of the document from when it was uploaded.
    * @public string
    */
    public $hash;

    /*
    * DB identifier reference to the lists table (the related issue), 0 if none.
    * @public int
    */
    public $list_id;

    // For name (used in OpenEMR 6.0.0+)
    public $name;

    // For label on drive (used in OpenEMR 6.0.0+)
    public $drive_uuid;

    // For tagging with the encounter
    public $encounter_id;
    public $encounter_check;

    /*
    *   Whether the file is already imported
    *   @public int
    */
    public $imported;

    /*
    *   Whether the file is encrypted
    *   @public int
    */
    public $encrypted;

    // Storage method
    public $storagemethod;

    // For storing couch docid
    public $couch_docid;

    // For storing couch revid
    public $couch_revid;

    // For storing path depth
    public $path_depth;

    /**
     * Flag that marks the document as deleted or not
     *
     * @public int 1 if deleted, 0 if not
     */
    public $deleted;

    /**
     * Constructor sets all Document attributes to their default value
     *
     * @param int $id optional existing id of a specific document, if omitted a "blank" document is created
     */
    public function __construct(public $id = "")
    {
        // call the parent constructor so we have a _db to work with
        parent::__construct();
        $this->_table = self::TABLE_NAME;

        // load the enum type from the db using the parent helper function,
        // this uses psuedo-class variables so it is really cheap
        $this->type_array = $this->loadEnum("type");

        $this->type = array_key_first($this->type_array) ?? '';
        $this->size = 0;
        $this->date = date("Y-m-d H:i:s");
        $this->date_expires = null; // typically no expiration date here
        $this->url = "";
        $this->mimetype = "";
        $this->docdate = date("Y-m-d");
        $this->hash = "";
        $this->list_id = 0;
        $this->encounter_id = 0;
        $this->encounter_check = "";
        $this->encrypted = 0;
        $this->deleted = 0;

        if ($this->id != "") {
            $this->populate();
        }

        $this->eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $this->documentCreatedNotifier = new PatientDocumentCreatedEventNotifier(
            $this->eventDispatcher,
            ServiceContainer::getLogger(),
        );
        $this->createdNotice = new HeldDocumentNotice();
    }

    /**
     * Retrieves all of the categories associated with this document
     */
    public function get_categories()
    {
        if (empty($this->get_id())) {
            return [];
        }

        $categories = "Select `id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`,`codes` FROM `categories` "
        . "JOIN `categories_to_documents` `ctd` ON `ctd`.`category_id` = `categories`.`id` "
        . "WHERE `ctd`.`document_id` = ? ";
        $resultSet = sqlStatement($categories, [$this->get_id()]);
        $categories = [];
        while ($category = sqlFetchArray($resultSet)) {
            $categories[] = $category;
        }
        return $categories;
    }

    /**
     * @return bool true if the document expiration date has expired
     */
    public function has_expired(): bool
    {
        if (!empty($this->date_expires)) {
            $dateTime = DateTime::createFromFormat("Y-m-d H:i:s", $this->date_expires);
            if ($dateTime === false) {
                // An unparsable expiration timestamp cannot establish that
                // the document is still within its retention window; treat
                // the document as expired so callers deny + clean up rather
                // than serving stale content indefinitely.
                return true;
            }
            // createFromFormat can return a valid DateTime for inputs that
            // technically parse but overflow (e.g. "2024-02-30 12:00:00"
            // rolls into March) or carry trailing data. Any warning or
            // error means the retention window claim is not trustworthy;
            // fail closed and treat the document as expired.
            $parseErrors = DateTime::getLastErrors();
            if ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0)) {
                return true;
            }
            return $dateTime->getTimestamp() <= time();
        }
        return false;
    }

    public function can_patient_access($pid): bool
    {
        $foreignId = $this->get_foreign_id();
        // TODO: if any information blocking rule checks were to be applied, they can be done here
        if (!is_numeric($foreignId) || !is_numeric($pid)) {
            return false;
        }
        return (int) $foreignId > 0 && (int) $foreignId === (int) $pid;
    }

    /**
     * Checks whether the passed in $user can access the document or not.  It checks against all of the access
     * permissions for the categories the document is in.  If there are any categories that the document is tied to
     * that the owner does NOT have access rights to, the request is denied.  If there are no categories tied to the
     * document, default access is granted.
     *
     * @param string|null $username The user (username) we are checking.
     *                              If no user is provided it checks against the currently logged in user
     * @return bool True if the passed in user or current user can access this document, false otherwise.
     */
    public function can_access($username = null): bool
    {
        $categories = $this->get_categories();

        // no categories to prevent access
        if (empty($categories)) {
            return true;
        }

        // verify that we can access every single category this document is tied to
        foreach ($categories as $category) {
            if (AclMain::aclCheckAcoSpec($category['aco_spec'], $username) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Checks if a document has been deleted or not
     *
     * @return bool true if the document is deleted, false otherwise
     */
    public function is_deleted(): bool
    {
        return $this->get_deleted() != 0;
    }

    /**
     * Handles the deletion of a document
     */
    public function process_deleted(): void
    {
        $this->set_deleted(1);
        $this->persist();
    }

    /**
     * Returns the Document deleted value.  Needed for the ORM to process this value.  Recommended you use
     * is_deleted() instead of this function
     *
     * @return int
     */
    public function get_deleted()
    {
        return $this->deleted;
    }

    /**
     * Sets the Document deleted value.  Used by the ORM to set this flag.
     *
     * @param $deleted 1 if deleted, 0 if not
     */
    public function set_deleted($deleted): void
    {
        $this->deleted = $deleted;
    }

    /**
     * Convenience function to get an array of many document objects that are linked to a patient
     * For really large numbers of documents there is a way more efficient way to do this
     * by overwriting the populate method
     *
     * @param int $foreign_id optional id use to limit array on to a specific relation,
     *                        otherwise every document object is returned
     * @return Document[]
     */
    public function documents_factory($foreign_id = ""): array
    {
        $documents = [];

        $sqlArray = [];

        if (empty($foreign_id)) {
            $foreign_id_sql = " like '%'";
        } else {
            $foreign_id_sql = " = ?";
            $sqlArray[] = strval($foreign_id);
        }

        $d = new Document();
        $sql = "SELECT id FROM " . escape_table_name($d->_table) . " WHERE foreign_id " . $foreign_id_sql;
        $result = $d->_db->Execute($sql, $sqlArray);

        while ($result && !$result->EOF) {
            $documents[] = new Document($result->fields['id']);
            $result->MoveNext();
        }

        return $documents;
    }

    /**
     * Returns an array of many documents that are linked to a foreign table.  If $foreign_reference_id is populated
     * it will return documents that are specific that that foreign record.
     *
     * @param string $foreign_reference_table The table name that we are retrieving documents for
     * @param string $foreign_reference_id The table record that this document references
     * @return Document[]
     */
    public function documents_factory_for_foreign_reference(string $foreign_reference_table, $foreign_reference_id = ""): array
    {
        $documents = [];

        $sqlArray = [$foreign_reference_table];

        if (empty($foreign_reference_id)) {
            $foreign_reference_id_sql = " like '%'";
        } else {
            $foreign_reference_id_sql = " = ?";
            $sqlArray[] = strval($foreign_reference_id);
        }

        $d = new Document();
        $sql = "SELECT id FROM " . escape_table_name($d->_table) . " WHERE foreign_reference_table = ? "
        . "AND foreign_reference_id " . $foreign_reference_id_sql;

        ServiceContainer::getLogger()->debug(
            "documents_factory_for_foreign_reference",
            ['sql' => $sql,
            'sqlArray' => $sqlArray]
        );

        $result = $d->_db->Execute($sql, $sqlArray);

        while ($result && !$result->EOF) {
            $documents[] = new Document($result->fields['id']);
            $result->MoveNext();
        }

        return $documents;
    }
    public static function getDocumentForUuid($uuid): ?Document
    {
        $sql = "SELECT id from " . escape_table_name(self::TABLE_NAME) . " WHERE uuid = ?";
        $id = \OpenEMR\Common\Database\QueryUtils::fetchSingleValue($sql, 'id', [UuidRegistry::uuidToBytes($uuid)]);
        if (!empty($id)) {
            return new Document($id);
        }

        return null;
    }

    /**
     * Returns all of the documents for a specific patient
     *
     * @return array
     */
    public static function getDocumentsForPatient(int $patient_id)
    {
        $doc = new Document();
        return $doc->documents_factory($patient_id);
    }

    /**
     * Return an array of documents that are connected to another table record in the system.
     *
     * @return Document[]
     */
    public static function getDocumentsForForeignReferenceId(string $foreign_table, int $foreign_id)
    {
        $doc = new self();
        return $doc->documents_factory_for_foreign_reference($foreign_table, $foreign_id);
    }

    /**
     * Convenience function to generate string debug data about the object
     */
    public function toString($html = false): string
    {
        $string = "\n"
        . "ID: " . $this->id . "\n"
        . "FID: " . $this->foreign_id . "\n"
        . "type: " . $this->type . "\n"
        . "type_array: " . print_r($this->type_array, true) . "\n"
        . "size: " . $this->size . "\n"
        . "date: " . $this->date . "\n"
        . "url: " . $this->url . "\n"
        . "mimetype: " . $this->mimetype . "\n"
        . "pages: " . $this->pages . "\n"
        . "owner: " . $this->owner . "\n"
        . "revision: " . $this->revision . "\n"
        . "docdate: " . $this->docdate . "\n"
        . "hash: " . $this->hash . "\n"
        . "list_id: " . $this->list_id . "\n"
        . "encounter_id: " . $this->encounter_id . "\n"
        . "encounter_check: " . $this->encounter_check . "\n";
        return $html ? nl2br($string) : $string;
    }

    /**#@+
     *   Getter/Setter methods used by reflection to affect object in persist/poulate operations
     *
     * @param mixed new value for given attribute
     */
    public function set_id($id): void
    {
        $this->id = $id;
    }
    public function get_id()
    {
        return $this->id;
    }

    /**
     * This is a Patient record id
     *
     * @param $fid Unique database identifier for a patient record
     */
    public function set_foreign_id($fid): void
    {
        $this->foreign_id = $fid;
    }

    /**
     * Sets the unique database identifier that this Document is referenced to. If unlinking this document
     * with a foreign table you must set $reference_id and $table_name to be null
     */
    public function set_foreign_reference_id($reference_id): void
    {
        $this->foreign_reference_id = $reference_id;
    }

    /**
     * Sets the table name that this Document references in the foreign_reference_id
     *
     * @param $table_name The database table name
     */
    public function set_foreign_reference_table($table_name): void
    {
        $this->foreign_reference_table = $table_name;
    }

    /**
     * The unique database reference to another table record (Foreign Key)
     */
    public function get_foreign_reference_id(): ?int
    {
        return $this->foreign_reference_id;
    }

    /**
     * Returns the database table name for the foreign reference id
     */
    public function get_foreign_reference_table(): ?string
    {
        return $this->foreign_reference_table;
    }

    public function get_foreign_id()
    {
        return $this->foreign_id;
    }
    public function set_type($type): void
    {
        $this->type = $type;
    }
    public function get_type()
    {
        return $this->type;
    }
    public function set_size($size): void
    {
        $this->size = $size;
    }
    public function get_size()
    {
        return $this->size;
    }
    public function set_date($date): void
    {
        $this->date = $date;
    }
    public function get_date()
    {
        return $this->date;
    }

    /**
     * @return string|null The datetime that the document expires at
     */
    public function get_date_expires(): ?string
    {
        return $this->date_expires;
    }

    /**
     * ORDataObject::populate_array() only assigns fields whose set_<field>
     * method is callable; without this setter, date_expires was silently
     * dropped on every `new Document($id)` load, leaving has_expired()
     * always returning false regardless of the stored value.
     *
     * @param string|null $date_expires The datetime that the document expires at
     */
    public function set_date_expires(?string $date_expires): void
    {
        $this->date_expires = $date_expires;
    }
    public function set_hash($hash): void
    {
        $this->hash = $hash;
    }
    public function get_hash()
    {
        return $this->hash;
    }
    public function get_hash_algo_title(): string
    {
        if (!empty($this->hash) && strlen((string) $this->hash) < 50) {
            return "SHA1";
        }

        return "SHA3-512";
    }
    public function set_url($url): void
    {
        $this->url = $url;
    }
    public function get_url(): ?string
    {
        return is_string($this->url) ? $this->url : null;
    }
    public function set_thumb_url($url): void
    {
        $this->thumb_url = $url;
    }
    public function get_thumb_url()
    {
        return $this->thumb_url;
    }
    /**
     * get the url without the protocol handler
     */
    public function get_url_filepath(): string
    {
        return Preg::replace("|^(.*)://|", "", (string) $this->url);
    }

    /**
     * OpenEMR installation media can be moved to other instances, to get the real filesystem path we use this method.
     * If the document is a couch db document this will return null;
     */
    protected function get_filesystem_filepath(): ?string
    {
        if ($this->get_storagemethod() === self::STORAGE_METHOD_COUCHDB) {
            return null;
        }
        // change full path to current webroot.  this is for documents that may have
        // been moved from a different filesystem and the full path in the database
        // is not current.  this is also for documents that may of been moved to
        // different patients. Note that the path_depth is used to see how far down
        // the path to go. For example, originally the path_depth was always 1, which
        // only allowed things like documents/1/<file>, but now can have more structured
        // directories. For example a path_depth of 2 can give documents/encounters/1/<file>
        // etc.
        // NOTE that $from_filename and basename($url) are the same thing
        $filepath = $this->get_url_filepath();
        $from_all = explode("/", $filepath);
        $from_filename = array_pop($from_all);
        $from_pathname_array = [];
        for ($i = 0; $i < $this->get_path_depth(); $i++) {
            $from_pathname_array[] = array_pop($from_all);
        }
        $from_pathname_array = array_reverse($from_pathname_array);
        $from_pathname = implode("/", $from_pathname_array);
        return OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/' . $from_pathname . '/' . $from_filename;
    }
    /**
     * get the url filename only
     */
    public function get_url_file(): string
    {
        return basename_international(preg_replace("|^(.*)://|", "", (string) $this->url));
    }
    /**
     * get the url path only
     */
    public function get_url_path(): string
    {
        return dirname((string) preg_replace("|^(.*)://|", "", (string) $this->url)) . "/";
    }
    public function get_path_depth()
    {
        return $this->path_depth;
    }
    public function set_path_depth($path_depth): void
    {
        $this->path_depth = $path_depth;
    }
    public function set_mimetype($mimetype): void
    {
        $this->mimetype = $mimetype;
    }
    public function get_mimetype()
    {
        return $this->mimetype;
    }
    public function set_pages($pages): void
    {
        $this->pages = $pages;
    }
    public function get_pages()
    {
        return $this->pages;
    }
    public function set_owner($owner): void
    {
        $this->owner = $owner;
    }
    public function get_owner()
    {
        return $this->owner;
    }
    /*
    *   No getter for revision because it is updated automatically by the DB.
    */
    public function set_revision($revision): void
    {
        $this->revision = $revision;
    }
    public function set_docdate($docdate): void
    {
        $this->docdate = $docdate;
    }
    public function get_docdate()
    {
        return $this->docdate;
    }
    public function set_list_id($list_id): void
    {
        $this->list_id = $list_id;
    }
    public function get_list_id()
    {
        return $this->list_id;
    }
    public function set_name($name): void
    {
        $this->name = $name;
    }

    /**
     * Returns the database human readable filename of the document
     *
     * @return string|null
     */
    public function get_name()
    {
        return $this->name;
    }
    public function set_drive_uuid($drive_uuid): void
    {
        $this->drive_uuid = $drive_uuid;
    }
    public function get_drive_uuid()
    {
        return $this->drive_uuid;
    }
    public function set_encounter_id($encounter_id): void
    {
        $this->encounter_id = $encounter_id;
    }
    public function get_encounter_id()
    {
        return $this->encounter_id;
    }
    public function set_encounter_check($encounter_check): void
    {
        $this->encounter_check = $encounter_check;
    }
    public function get_encounter_check()
    {
        return $this->encounter_check;
    }

    public function get_ccr_type($doc_id)
    {
        $type = sqlQuery(
            "SELECT c.name FROM categories AS c
             LEFT JOIN categories_to_documents AS ctd ON c.id = ctd.category_id
             WHERE ctd.document_id = ?",
            [$doc_id]
        );
        return $type['name'];
    }
    public function set_imported($imported): void
    {
        $this->imported = $imported;
    }
    public function get_imported()
    {
        return $this->imported;
    }
    public function update_imported($doc_id): void
    {
        sqlQuery("UPDATE documents SET imported = 1 WHERE id = ?", [$doc_id]);
    }
    public function set_encrypted($encrypted): void
    {
        $this->encrypted = $encrypted;
    }
    public function get_encrypted()
    {
        return $this->encrypted;
    }
    public function is_encrypted(): bool
    {
        return $this->encrypted == self::ENCRYPTED_ON;
    }
    /*
    *   Overridden function to stor current object state in the db.
    *   current override is to allow for a just in time foreign id, often this is needed
    *   when the object is never directly exposed and is handled as part of a larger
    *   object hierarchy.
    *   @param int $fid foreign id that should be used so that this document can be related (joined) on it later
    */

    public function persist($fid = ""): mixed
    {
        if (!empty($fid)) {
            $this->foreign_id = $fid;
        }

        // need to populate our uuid if its empty

        return parent::persist();
    }

    public function set_storagemethod($str): void
    {
        $this->storagemethod = $str;
    }

    public function get_storagemethod()
    {
        return $this->storagemethod;
    }

    public function set_couch_docid($str): void
    {
        $this->couch_docid = $str;
    }

    public function get_couch_docid(): ?string
    {
        return is_string($this->couch_docid) ? $this->couch_docid : null;
    }

    public function set_couch_revid($str): void
    {
        $this->couch_revid = $str;
    }

    public function get_couch_revid(): ?string
    {
        return is_string($this->couch_revid) ? $this->couch_revid : null;
    }

    public function set_uuid(?string $uuid): void
    {
        $this->uuid = $uuid;
    }

    /**
     * @return string Binary representation of the uuid for this document
     */
    public function get_uuid()
    {
        return $this->uuid;
    }

    /**
     * Gives the document to another patient, and saves only that. The rest of the row can have changed since this
     * object loaded it: saving it all would undo an import that finished in between.
     *
     * @param int|string $new_patient_id
     */
    public function change_patient($new_patient_id): bool
    {
        $this->set_foreign_id($new_patient_id);
        QueryUtils::sqlStatementThrowException('UPDATE documents SET foreign_id = ? WHERE id = ?', [$new_patient_id, $this->id]);

        // Return true for success.
        return true;
    }

    /**
     * Renames the document, and saves only that, for the reason change_patient() gives.
     */
    public function rename(string $name): void
    {
        $this->set_name($name);
        QueryUtils::sqlStatementThrowException('UPDATE documents SET name = ? WHERE id = ?', [$name, $this->id]);
    }

    /**
     * Tags the document to an encounter, and saves only that, for the reason change_patient() gives.
     *
     * @param int|string $encounterId 0 for no encounter
     * @param bool $encounterCreated whether the encounter was created to tag this document
     */
    public function tagToEncounter(int|string $encounterId, bool $encounterCreated): void
    {
        $this->set_encounter_id($encounterId);
        $this->set_encounter_check($encounterCreated ? 1 : 0);
        QueryUtils::sqlStatementThrowException(
            'UPDATE documents SET encounter_id = ?, encounter_check = ? WHERE id = ?',
            [$encounterId, $encounterCreated ? 1 : 0, $this->id]
        );
    }

    /**
     * Saves the hash of the document's content, and only that, for the reason change_patient() gives.
     */
    public function saveHash(string $hash): void
    {
        $this->set_hash($hash);
        QueryUtils::sqlStatementThrowException('UPDATE documents SET hash = ? WHERE id = ?', [$hash, $this->id]);
    }

    /**
     * Create a new document and store its data.
     * This is a mix of new code and code moved from C_Document.class.php.
     *
     * @param  string  $patient_id   Patient pid; if not known then this may be a simple directory name
     * @param int $category_id The desired document category ID
     * @param  string  $filename     The desired filename
     * @param  string  $mimetype     MIME type
     * @param  string  &$data        The actual data to store (not encoded)
     * @param  string  $higher_level_path Optional subdirectory within the local document repository
     * @param  int     $path_depth   Number of directory levels in $higher_level_path, if specified
     * @param int $owner Owner/user/service that is requesting this action
     * @param  string  $tmpfile      The tmp location of file (require for thumbnail generator)
     * @param  string  $date_expires The datetime that the document should no longer be accessible in the system
     * @param  string  $foreign_reference_id The table id to another table record in OpenEMR
     * @param  string  $foreign_reference_table The table name of the foreign_reference_id this document refers to.
     * @return string                Empty string if success, otherwise error message text
     * @throws SqlQueryException if the caller has a transaction open and the document or its category cannot be
     *                           saved; the caller must roll back. Without one, this returns an error message.
     */
    public function createDocument(
        $patient_id,
        $category_id,
        $filename,
        $mimetype,
        &$data,
        $higher_level_path = '',
        int $path_depth = 1,
        $owner = 0,
        $tmpfile = null,
        $date_expires = null,
        $foreign_reference_id = null,
        $foreign_reference_table = null,
        $eid = "",
    ): string {
        if (
            !empty($foreign_reference_id) && empty($foreign_reference_table)
            || empty($foreign_reference_id) && !empty($foreign_reference_table)
        ) {
            return xl('Reference table and reference id must both be set');
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->set_foreign_reference_id($foreign_reference_id);
        $this->set_foreign_reference_table($foreign_reference_table);
        // The original code used the encounter ID but never set it to anything.
        // That was probably a mistake, but we reference it here for documentation
        // and leave it empty. Logically, documents are not tied to encounters.

        // Create a crypto object that will be used for for encryption/decryption
        $cryptoGen = ServiceContainer::getCrypto();

        if (OEGlobalsBag::getInstance()->getBoolean('generate_doc_thumb')) {
            $thumb_size = (OEGlobalsBag::getInstance()->getString('thumb_doc_max_size') > 0) ? OEGlobalsBag::getInstance()->getString('thumb_doc_max_size') : null;
            $thumbnail_class = new Thumbnail($thumb_size);

            $has_thumbnail = !is_null($tmpfile) && $thumbnail_class->file_support_thumbnail($tmpfile);

            if ($has_thumbnail) {
                $thumbnail_resource = $thumbnail_class->create_thumbnail(null, $data);
                if ($thumbnail_resource) {
                    $thumbnail_data = $thumbnail_class->get_string_file($thumbnail_resource);
                } else {
                    $has_thumbnail = false;
                }
            }
        } else {
            $has_thumbnail = false;
        }

        // Note: there used to be couchdb_encryption as a separate toggle, it
        // was removed in #12000. drive_encryption now controls all files.
        if (OEGlobalsBag::getInstance()->getBoolean('drive_encryption')) {
            $this->set_encrypted(self::ENCRYPTED_ON);
        } else {
            $this->set_encrypted(self::ENCRYPTED_OFF);
        }

        $encounter_id = $eid;
        $this->storagemethod = OEGlobalsBag::getInstance()->get('document_storage_method');
        $this->mimetype = $mimetype;
        if ($this->storagemethod == self::STORAGE_METHOD_COUCHDB) {
            // Store it using CouchDB.
            $document = $this->is_encrypted() ? $cryptoGen->encryptForFilesystem($data) : base64_encode($data);
            if ($has_thumbnail) {
                if ($this->is_encrypted()) {
                    $th_document = $cryptoGen->encryptForFilesystem($thumbnail_data);
                } else {
                    $th_document = base64_encode($thumbnail_data);
                }
                $this->thumb_url = $this->get_thumb_name($filename);
            } else {
                $th_document = false;
            }

            $couch = new CouchDB();
            $docid = $couch->createDocId('documents');
            if (!empty($th_document)) {
                $couchdata = ['_id' => $docid, 'data' => $document, 'th_data' => $th_document];
            } else {
                $couchdata = ['_id' => $docid, 'data' => $document];
            }
            $resp = $couch->save_doc($couchdata);
            if (!$resp->id || !$resp->rev) {
                return xl('CouchDB save failed');
            }

            $docid = $resp->id;
            $revid = $resp->rev;

            $this->url = $filename;
            $this->couch_docid = $docid;
            $this->couch_revid = $revid;
        } else {
            // Store it remotely.
            $offSiteUpload = new PatientDocumentStoreOffsite($data);
            $offSiteUpload->setPatientId($patient_id) ?? '';
            $offSiteUpload->setRemoteFileName($filename) ?? '';
            $offSiteUpload->setRemoteMimeType($mimetype) ?? '';
            $offSiteUpload->setRemoteCategory($category_id) ?? '';
            /**
             * There must be a return to terminate processing.
             */
             $this->eventDispatcher->dispatch($offSiteUpload, PatientDocumentStoreOffsite::REMOTE_STORAGE_LOCATION);

            /**
             * If the response from the listener is true then the file was uploaded to another location.
             * Else resume the local file storage
             */

            if (OEGlobalsBag::getInstance()->get('documentStoredRemotely') ?? '') {
                return xlt("Document was uploaded to remote storage"); // terminate processing
            }

            // Storing document files locally.
            $repository = OEGlobalsBag::getInstance()->get('oer_config')['documents']['repository'];
            $storagePathResult = self::calculateStoragePath(
                higherLevelPath: $higher_level_path,
                patientId: $patient_id,
                pathDepth: $path_depth,
                randomSubdir: random_int(1, 10000),
            );
            $filepath = $repository . $storagePathResult['relativePath'];
            $path_depth = $storagePathResult['depth'];
            $patient_id = $storagePathResult['patientId'];

            if (!file_exists($filepath)) {
                if (!mkdir($filepath, 0700, true)) {
                    return xl('Unable to create patient document subdirectory');
                }
            }

            // collect the drive storage filename
            $this->drive_uuid = (new UuidRegistry(['document_drive' => true]))->createUuid();
            $filenameUuid = UuidRegistry::uuidToString($this->drive_uuid);

            $this->url = "file://" . $filepath . $filenameUuid;
            // this is for when directory structure is more than one level
            $this->path_depth = $path_depth;

            // Store the file.
            $storedData = $cryptoGen->encryptForFilesystem($data);
            if (file_exists($filepath . $filenameUuid)) {
                // this should never happen with current uuid mechanism
                return xl('Failed since file already exists') . " $filepath$filenameUuid";
            }
            if (file_put_contents($filepath . $filenameUuid, $storedData) === false) {
                return xl('Failed to create') . " $filepath$filenameUuid";
            }

            if ($has_thumbnail) {
                // Store the thumbnail.
                $this->thumb_url = "file://" . $filepath . $this->get_thumb_name($filenameUuid);
                $storedThumbnailData = $cryptoGen->encryptForFilesystem($thumbnail_data);
                if (file_exists($filepath . $this->get_thumb_name($filenameUuid))) {
                    // this should never happen with current uuid mechanism
                    return xl('Failed since file already exists') .  $filepath . $this->get_thumb_name($filenameUuid);
                }
                if (
                    file_put_contents(
                        $filepath . $this->get_thumb_name($filenameUuid),
                        $storedThumbnailData
                    ) === false
                ) {
                    return xl('Failed to create') .  $filepath . $this->get_thumb_name($filenameUuid);
                }
            }
        }

        // we need our external unique reference identifier that can be mapped back to our table.
        $docUUID = (new UuidRegistry(['table_name' => $this->_table]))->createUuid();
        $this->set_uuid($docUUID);
        $this->name = $filename;
        $this->size  = strlen($data);
        $this->hash  = hash('sha3-512', $data);
        $this->type  = $this->type_array['file_url'];
        $this->owner = $owner ?: $session->get('authUserID');
        $this->date_expires = $date_expires;
        $this->encounter_id = $encounter_id;
        $this->set_foreign_id($patient_id);
        // A second BEGIN would commit the caller's transaction, so join it when there is one. Then a
        // failure must reach the caller, because only the caller can roll back.
        if (QueryUtils::isInTransaction()) {
            $this->persistInCategory($category_id);
        } else {
            try {
                QueryUtils::inTransaction(fn() => $this->persistInCategory($category_id));
            } catch (SqlQueryException $e) {
                ServiceContainer::getLogger()->error('A new document was not stored', ['category_id' => $category_id, 'exception' => $e]);
                // Keep the stored file: when the connection drops during COMMIT, the row may exist and need it.
                // Some callers read only the ID, so it must not name the row that was rolled back.
                $this->set_id('');
                return xl('The document could not be saved');
            }
        }

        // Notify listeners after the document row exists. Fail-open: a throwing
        // listener must not undo storage (see PatientDocumentCreatedEventNotifier).
        // Offsite-only storage returned earlier and never reaches here.
        $documentId = ValidationUtils::validateInt($this->get_id(), min: 1);
        if ($documentId === false) {
            return '';
        }

        $rawPid = $this->get_foreign_id();
        if (in_array($rawPid, ['', null, 0, '0'], true)) {
            $rawPid = $patient_id;
        }
        // Patient-document event only: positive numeric pid (rejects folder names
        // such as system-fhir-export left in memory after CouchDB foreign_id=0).
        $pid = ValidationUtils::validateInt($rawPid, min: 1);
        if ($pid === false) {
            return '';
        }

        $uuidBytes = $this->get_uuid();
        $uuidString = strlen($uuidBytes) === 16
            ? UuidRegistry::uuidToString($uuidBytes)
            : $uuidBytes;

        $mimetype = $this->mimetype;
        $hash = $this->hash;
        $notifier = $this->documentCreatedNotifier;
        $this->createdNotice->send(static fn() => $notifier->notify(
            $documentId,
            $uuidString,
            $pid,
            is_string($mimetype) ? $mimetype : '',
            is_string($hash) ? $hash : '',
            static fn(): string => $data,
        ));

        return '';
    }

    /**
     * Saves the document and its category link. Call it in a transaction: can_access() allows a
     * document that has no category, so one must never be stored without the link it was given.
     *
     * @throws SqlQueryException if the document or its link cannot be saved
     */
    private function persistInCategory(mixed $categoryId): void
    {
        // Without this, persist() ends the request when the database refuses the row.
        $throwsOnError = $this->shouldthrowExceptionOnError();
        $this->setThrowExceptionOnError(true);
        try {
            $this->persist();
        } finally {
            $this->setThrowExceptionOnError($throwsOnError);
        }
        $this->populate();
        $documentId = $this->get_id();
        if (is_numeric($documentId) && is_numeric($categoryId)) {
            QueryUtils::sqlStatementThrowException(
                'REPLACE INTO categories_to_documents SET category_id = ?, document_id = ?',
                [$categoryId, $documentId],
            );
        }
    }

    /**
     * Holds the notice createDocument() sends listeners until sendHeldCreatedNotice(), for a caller
     * that stores the document inside its own transaction: listeners are told once it commits, and
     * never about a document that rolled back.
     */
    public function holdCreatedNotice(): void
    {
        $this->createdNotice->hold();
    }

    /** Sends the notice createDocument() held, once; does nothing when none was held. */
    public function sendHeldCreatedNotice(): void
    {
        $this->createdNotice->release();
    }

    /**
     * Retrieves the document data that has been saved to the filesystem or couch db.  If the $force_no_decrypt flag is
     * set to true, it will return the encrypted version of the data for the document.
     *
     * @throws BadMethodCallException Thrown if the method is called when the document has been marked as deleted
     *                                or expired
     * @return false|string Returns false if the data failed to decrypt, or a string if the data decrypts
     *                      or is unencrypted.
     */
    public function get_data()
    {
        $storagemethod = $this->get_storagemethod();

        if ($this->has_expired()) {
            throw new BadMethodCallException("Should not attempt to retrieve data from expired documents");
        }
        if ($this->is_deleted()) {
            throw new BadMethodCallException("Should not attempt to retrieve data from deleted documents");
        }

        $base64Decode = false;

        if ($storagemethod === self::STORAGE_METHOD_COUCHDB) {
            // encrypting does not use base64 encoding
            if (!$this->is_encrypted()) {
                $base64Decode = true;
            }
            // Taken from ccr/display.php
            $couch_docid = $this->get_couch_docid();
            $couch_revid = $this->get_couch_revid();
            $couch = new CouchDB();
            $resp = $couch->retrieve_doc($couch_docid);
            $data = $resp->data;
        } else {
            $data = $this->get_content_from_filesystem();
        }

        if (!empty($data)) {
            if ($this->is_encrypted()) {
                $data = $this->decrypt_content($data);
            }
            if ($base64Decode) {
                $data = \OpenEMR\Common\Utils\LenientBase64::decode((string) $data);
            }
        }
        return $data;
    }

    /**
     * Given a document data contents it decrypts the document data
     *
     * @param $data The data that needs to be decrypted
     * @return string  Returns false if the encryption failed, otherwise it returns a string
     * @throws RuntimeException If the data cannot be decrypted
     */
    public function decrypt_content($data): string
    {
        $cryptoGen = ServiceContainer::getCrypto();
        try {
            $decryptedData = $cryptoGen->decryptFromFilesystem($data);
        } catch (CryptoGenException $e) {
            throw new RuntimeException("Failed to decrypt the data", previous: $e);
        }
        return $decryptedData;
    }

    /**
     * Returns the content from the filesystem for this document
     *
     * @throws BadMethodCallException If you attempt to retrieve a document that is not stored on the file system
     * @throws RuntimeException if the filesystem file does not exist or content cannot be accessed.
     */
    protected function get_content_from_filesystem(): string
    {
        $path = $this->get_filesystem_filepath();
        if (empty($path)) {
            throw new BadMethodCallException(
                "Attempted to retrieve the content from the filesystem " .
                "for a file that uses a different storage mechanism"
            );
        }
        if (!file_exists($path)) {
            throw new RuntimeException("Saved filepath does not exist at location " . $path);
        }
        $data = file_get_contents($path);
        if ($data === false) {
            throw new RuntimeException(
                "The data could not be retrieved for the file at " .
                $path .
                " Check that access rights to the file have been granted"
            );
        }
        return $data;
    }

    /**
     * @param string $file_name
     * Return file name for thumbnail (adding 'th_')
     */
    public function get_thumb_name($file_name): string
    {
        return 'th_' . $file_name;
    }

    /**
     * Post a patient note that is linked to this document.
     *
     * @param  string  $provider     Login name of the provider to receive this note.
     * @param int $category_id The desired document category ID
     * @param  string  $message      Any desired message text for the note.
     */
    public function postPatientNote($provider, $category_id, $message = '')
    {
        // Build note text in a way that identifies the new document.
        // See pnotes_full.php which uses this to auto-display the document.
        $note = $this->get_url_file();
        for ($tmp = $category_id; $tmp;) {
            $catrow = sqlQuery("SELECT name, parent FROM categories WHERE id = ?", [$tmp]);
            $note = $catrow['name'] . "/$note";
            $tmp = $catrow['parent'];
        }

        $note = "New scanned document " . $this->get_id() . ": $note";
        if ($message) {
            $note .= "\n" . $message;
        }

        $noteid = addPnote($this->get_foreign_id(), $note, 0, '1', 'New Document', $provider);
        // Link the new note to the document.
        setGpRelation(1, $this->get_id(), 6, $noteid);
    }

    /**
     * Return note objects associated with this document using Note::notes_factory
     *
     * @return array<int, Note>
     */
    public function get_notes(): array
    {
        return (Note::notes_factory($this->get_id()));
    }
// end of Document
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Document::class, 'Document');
