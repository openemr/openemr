<?php

/**
 * Installer class
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Andrew Moore <amoore@cpan.org>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2010 Andrew Moore <amoore@cpan.org>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2025-2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Installer;

use Composer\Pcre\Preg;
use mysqli;
use mysqli_result;
use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Auth\Totp;
use OpenEMR\Common\Command\RootCliGuard;
use OpenEMR\Common\Crypto\KeyVersion;
use OpenEMR\Common\Crypto\PasswordBasedCrypto;
use OpenEMR\Common\Installer\InstallerInterface;
use OpenEMR\Common\Installer\SiteCopySource;
use OpenEMR\Common\Logging\Audit\AuditDatabaseCredential;
use OpenEMR\Common\Logging\Audit\AuditLogGrantPlan;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\VersionFile;
use OpenEMR\Gacl\GaclApi;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @phpstan-import-type InstallParams from InstallerInterface
 */
class Installer implements InstallerInterface
{
    public array $custom_globals;
    public array $dumpfiles;
    public mysqli|false $dbh;
    public string $additional_users;
    public string $clone_database;
    public string $collate;
    public string $conffile;
    public string $cvx;
    public string $dbname;
    public string $debug_message;
    public string $devel_translation_sql;
    public string $development_translations;
    public string $error_message;
    public string $i2faEnable;
    public string $i2faSecret;
    public string $igroup;
    public string $ippf_specific;
    public string $ippf_sql;
    public string $iufname;
    public string $iuname;
    public string $iuser;
    public string $iuserpass;
    public string $login;
    public string $loginhost;
    public string $main_sql;
    public string $new_theme;
    public string $no_root_db_access;
    public string $pass;
    public string $port;
    public string $root;
    public string $rootpass;
    public string $server;
    public string $site;
    public string $source_site_id;
    public string $translation_sql;

    /**
     * Initialize the Installer with configuration variables.
     *
     * @param InstallParams $cgi_variables Configuration array containing installation parameters
     */
    public function __construct(array $cgi_variables, private LoggerInterface $logger)
    {
        $this->initializeParams($cgi_variables);
    }

    /**
     * @param InstallParams $cgi_variables
     */
    protected function initializeParams(array $cgi_variables): void
    {
        // Installation variables
        // For a good explanation of these variables, see documentation in
        //   the contrib/util/installScripts/InstallerAuto.php file.
        $this->iuser                    = $cgi_variables['iuser'] ?? '';
        $this->iuserpass                = $cgi_variables['iuserpass'] ?? '';
        $this->iuname                   = $cgi_variables['iuname'] ?? '';
        $this->iufname                  = $cgi_variables['iufname'] ?? '';
        $this->igroup                   = $cgi_variables['igroup'] ?? '';
        $this->i2faEnable               = $cgi_variables['i2faenable'] ?? '';
        $this->i2faSecret               = $cgi_variables['i2fasecret'] ?? '';
        $this->server                   = $cgi_variables['server'] ?? ''; // mysql server (usually localhost)
        $this->loginhost                = $cgi_variables['loginhost'] ?? ''; // php/apache server (usually localhost)
        $this->port                     = (string) ($cgi_variables['port'] ?? '');
        $this->root                     = $cgi_variables['root'] ?? '';
        $this->rootpass                 = $cgi_variables['rootpass'] ?? '';
        $this->login                    = $cgi_variables['login'] ?? '';
        $this->pass                     = $cgi_variables['pass'] ?? '';
        $this->dbname                   = $cgi_variables['dbname'] ?? '';
        $this->collate                  = $cgi_variables['collate'] ?? '';
        $this->site                     = $cgi_variables['site'] ?? 'default'; // set to default if not set in order for install script to work correctly
        $this->source_site_id           = $cgi_variables['source_site_id'] ?? '';
        $this->clone_database           = $cgi_variables['clone_database'] ?? '';
        $this->no_root_db_access        = $cgi_variables['no_root_db_access'] ?? ''; // no root access to database. user/privileges pre-configured
        $this->development_translations = $cgi_variables['development_translations'] ?? '';
        $this->new_theme                = $cgi_variables['new_theme'] ?? '';
        $this->custom_globals           = isset($cgi_variables['custom_globals']) ? json_decode($cgi_variables['custom_globals'], true) : [];
        // Make this true for IPPF.
        $this->ippf_specific = false;

        // Record name of sql access file
        $GLOBALS['OE_SITES_BASE'] = __DIR__ . '/../../sites';
        $GLOBALS['OE_SITE_DIR'] = $GLOBALS['OE_SITES_BASE'] . '/' . $this->site;
        $this->conffile  =  $GLOBALS['OE_SITE_DIR'] . '/sqlconf.php';

        // Record names of sql table files
        $this->main_sql = __DIR__ . '/../../sql/database.sql';
        $this->translation_sql = __DIR__ . '/../../contrib/util/language_translations/currentLanguage_utf8.sql';
        $this->devel_translation_sql = "http://translations.openemr.io/languageTranslations_utf8.sql";
        $this->ippf_sql = __DIR__ . "/../../sql/ippf_layout.sql";
        $this->cvx = __DIR__ . "/../../sql/cvx_codes.sql";
        $this->additional_users = __DIR__ . "/../../sql/official_additional_users.sql";

        // Prepare the dumpfile list
        $this->initialize_dumpfile_list();

        // Entities to hold error and debug messages
        $this->error_message = '';
        $this->debug_message = '';

        // Entity to hold sql connection
        $this->dbh = false;
    }

    /**
     * Validate if the database login is valid.
     *
     * @return bool True if login is valid, false otherwise
     */
    public function login_is_valid(): bool
    {
        if ($this->login === '') {
            $this->error_message = "login is invalid: '$this->login'";
            return false;
        }

        return true;
    }

    /**
     * Validate if input text contains only safe characters.
     *
     * Prevents PHP injection by checking for dangerous characters.
     *
     * @param string $input_text Text to validate
     * @return bool True if text is safe, false otherwise
     */
    public function char_is_valid(?string $input_text): bool
    {
        $input_text ??= '';
        // to prevent php injection
        $input_text = trim($input_text);
        if ($input_text == '') {
            return false;
        }
        return !Preg::isMatch('@[\\\\;()<>/\'"]@', $input_text);
    }

    /**
     * Validate if database name contains only allowed characters.
     *
     * @param string $name Database name to validate
     * @return bool True if name is valid, false otherwise
     */
    public function databaseNameIsValid(?string $name): bool
    {
        if (empty($name)) {
            return false;
        }
        return !Preg::isMatch('/[^A-Za-z0-9_-]/', $name);
    }

    /**
     * Validate if collation name contains only allowed characters.
     *
     * @param string $name Collation name to validate
     * @return bool True if name is valid, false otherwise
     */
    public function collateNameIsValid(?string $name): bool
    {

        if (empty($name)) {
            return false;
        }
        return !Preg::isMatch('/[^A-Za-z0-9_-]/', $name);
    }

    /**
     * Validate if the initial user name is valid.
     *
     * @return bool True if initial user is valid, false otherwise
     */
    public function iuser_is_valid(): bool
    {
        if (strpos($this->iuser, " ")) {
            $this->error_message = "Initial user is invalid: '$this->iuser'";
            return false;
        }

        return true;
    }

    /**
     * Validate if the initial user last name is valid.
     *
     * @return bool True if initial user last name is valid, false otherwise
     */
    public function iuname_is_valid(): bool
    {
        if ($this->iuname === '') {
            $this->error_message = "Initial user last name is invalid: '$this->iuname'";
            return false;
        }

        return true;
    }

    /**
     * Validate if the initial group is valid.
     *
     * @return bool True if initial group is valid, false otherwise
     */
    public function igroup_is_valid(): bool
    {
        if ($this->igroup === '') {
            $this->error_message = "Initial group is invalid: '$this->igroup'";
            return false;
        }

        return true;
    }

    /**
     * Validate if the database password is valid.
     *
     * @return bool True if password is valid, false otherwise
     */
    public function password_is_valid(): bool
    {
        if ($this->pass === '') {
            $this->error_message = "The password for the new database account is invalid: '$this->pass'";
            return false;
        }

        return true;
    }

    /**
     * Validate if the initial user password is valid.
     *
     * @return bool True if user password is valid, false otherwise
     */
    public function user_password_is_valid(): bool
    {
        if ($this->iuserpass === '') {
            $this->error_message = "The password for the user is invalid: '$this->iuserpass'";
            return false;
        }

        return true;
    }

    /**
     * Establish a database connection using root credentials.
     *
     * Connects to the database server using root privileges and sets strict SQL mode.
     *
     * @return bool True if connection successful, false otherwise
     */
    public function root_database_connection(): bool
    {
        $this->dbh = $this->connect_to_database($this->server, $this->root, $this->rootpass, $this->port);
        if ($this->dbh) {
            if (!$this->set_sql_strict()) {
                $this->error_message = 'unable to set strict sql setting';
                return false;
            }

            return true;
        }

        $this->error_message = 'unable to connect to database as root';
        return false;
    }

    /**
     * Establish a database connection using user credentials.
     *
     * Connects to the database server using the configured user account,
     * sets strict SQL mode, collation, and selects the target database.
     *
     * @return bool True if connection successful, false otherwise
     */
    public function user_database_connection(): bool
    {
        $this->dbh = $this->connect_to_database($this->server, $this->login, $this->pass, $this->port, $this->dbname);
        if (! $this->dbh) {
            $this->error_message = "unable to connect to database as user: '$this->login'";
            return false;
        }

        if (! $this->set_sql_strict()) {
            $this->error_message = 'unable to set strict sql setting';
            return false;
        }

        if (! $this->set_collation()) {
            $this->error_message = 'unable to set sql collation';
            return false;
        }

        if (! $this->mysqliSelectDb($this->dbh, $this->dbname)) {
            $this->error_message = "unable to select database: '$this->dbname'";
            return false;
        }

        return true;
    }

    /**
     * Create the target database with UTF8MB4 character set.
     *
     * Creates the database using the configured name and collation,
     * defaulting to utf8mb4_general_ci if not specified.
     *
     * @return bool True if database creation successful, false otherwise
     */
    public function create_database(): bool
    {
        $sql = "create database " . $this->escapeDatabaseName($this->dbname);
        if (empty($this->collate) || ($this->collate === 'utf8_general_ci')) {
            $this->collate = 'utf8mb4_general_ci';
        }
        $sql .= " character set utf8mb4 collate " . $this->escapeCollateName($this->collate);
        $this->set_collation();

        return $this->execute_sql($sql);
    }

    /**
     * Drop the target database if it exists.
     *
     * @return bool True if database drop successful, false otherwise
     */
    public function drop_database(): bool
    {
        $sql = "drop database if exists " . $this->escapeDatabaseName($this->dbname);
        return $this->execute_sql($sql);
    }

    /**
     * Create or update the database user account.
     *
     * Checks if the user exists in mysql.user (or mysql.global_priv for MariaDB 10.4+),
     * creates the user if it doesn't exist, or updates the password if it does.
     * Supports X509 and SSL connection requirements based on environment variables.
     *
     * @return mysqli_result|bool Query result or false on error
     */
    public function create_database_user(): mysqli_result|bool
    {
        $escapedLogin = $this->escapeSql($this->login);
        $escapedHost = $this->escapeSql($this->loginhost);
        $escapedPass = $this->escapeSql($this->pass);

        // First, check for database user in the mysql.user table (this works for all except mariadb 10.4+)
        $checkUser = $this->execute_sql("SELECT user FROM mysql.user WHERE user = '{$escapedLogin}' AND host = '{$escapedHost}'", false);
        if ($checkUser === false) {
            // Above caused error, so is MariaDB 10.4+, and need to do below query instead in the mysql.global_priv table
            $checkUser = $this->execute_sql("SELECT user FROM mysql.global_priv WHERE user = '{$escapedLogin}' AND host = '{$escapedHost}'");
        }
        if ($checkUser === false) {
            // there was an error in the check database user query, so return false
            return false;
        }

        if ($this->mysqliNumRows($checkUser) > 0) {
            // the mysql user already exists, so do not need to create the user, but need to set the password
            // Note need to try two different methods, first is for newer mysql versions and second is for older mysql versions (if the first method fails)
            $returnSql = $this->execute_sql("ALTER USER '{$escapedLogin}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPass}'", false);
            if ($returnSql === false) {
                error_log("Using older mysql version method to set password for the mysql user");
                $returnSql = $this->execute_sql("SET PASSWORD FOR '{$escapedLogin}'@'{$escapedHost}' = PASSWORD('{$escapedPass}')");
            }
            return $returnSql;
        }
        // the mysql user does not yet exist, so create the user
        if (getenv('FORCE_DATABASE_X509_CONNECT', true) == 1) {
            // this use case is to allow enforcement of x509 database connection use in applicable docker and kubernetes auto installations
            return $this->execute_sql("CREATE USER '{$escapedLogin}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPass}' REQUIRE X509");
        }

        if (getenv('FORCE_DATABASE_SSL_CONNECT', true) == 1) {
            // this use case is to allow enforcement of ssl database connection use in applicable docker and kubernetes auto installations
            return $this->execute_sql("CREATE USER '{$escapedLogin}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPass}' REQUIRE SSL");
        }

        return $this->execute_sql("CREATE USER '{$escapedLogin}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPass}'");
    }

    /**
     * Grant all privileges on the database to the user account.
     *
     * @return bool True if privileges granted successfully, false otherwise
     */
    public function grant_privileges(): bool
    {
        // Schema import drops and recreates tables. The narrower grant is
        // applied after that import, once the table list is known.
        return $this->execute_sql("GRANT ALL PRIVILEGES ON " . $this->escapeDatabaseName($this->dbname) . ".* TO '" . $this->escapeSql($this->login) . "'@'" . $this->escapeSql($this->loginhost) . "'");
    }

  /**
   * This method creates any dumpfiles necessary.
   * This is actually only done if we're cloning an existing site
   * and we need to dump their database into a file.
   *
   * @return string name of the backup file
   */
    public function create_dumpfiles(): string
    {
        return $this->dumpSourceDatabase();
    }

    /**
     * Load all configured database dump files.
     *
     * Iterates through the list of dump files and loads each one,
     * accumulating results and returning combined output.
     *
     * @return string|false Combined results from all loaded files, or false on error
     */
    public function load_dumpfiles(): string|false
    {
        $sql_results = ''; // information string which is returned
        foreach ($this->dumpfiles as $filename => $title) {
            $sql_results_temp = $this->load_file($filename, $title);
            if ($sql_results_temp == false) {
                return false;
            }

            $sql_results .= $sql_results_temp;
        }

        return $sql_results;
    }

    /**
     * Load and execute SQL commands from a database dump file.
     *
     * Opens the specified file, reads it line by line, and executes
     * SQL statements. Uses transactions for improved performance with InnoDB.
     * Ignores comment lines starting with -- or #.
     *
     * @param string $filename Path to the SQL dump file
     * @param string $title Descriptive title for the operation
     * @return string|false Success message or false on error
     */
    public function load_file(string $filename, string $title): string|false
    {
        $sql_results = ''; // information string which is returned
        $sql_results .= "Creating $title tables...\n";
        $fd = $this->openFile($filename, 'r');
        if ($fd == false) {
            $this->error_message = "ERROR.  Could not open dumpfile '$filename'.\n";
            return false;
        }

        $query = "";
        $line = "";

        // Settings to drastically speed up installation with InnoDB
        if (! $this->execute_sql("SET autocommit=0;")) {
            return false;
        }

        if (! $this->execute_sql("START TRANSACTION;")) {
            return false;
        }

        while (!$this->atEndOfFile($fd)) {
            $rawLine = $this->getLine($fd);
            if ($rawLine === false) {
                continue;
            }
            $line = rtrim($rawLine);
            if ($line === "" || str_starts_with($line, "--") || str_starts_with($line, "#")) {
                continue;
            }

            // Insert a newline separator between concatenated lines.
            // A space would fuse a SQL "--" comment with the following line,
            // swallowing it (see #11465). A newline terminates the comment
            // at the line boundary as SQL requires.
            if ($query !== "") {
                $query .= "\n";
            }
            $query .= $line;
            $chr = substr($query, strlen($query) - 1, 1);
            if ($chr === ";") { // valid query, execute
                $query = rtrim($query, ";");
                if (! $this->execute_sql($query)) {
                    return false;
                }

                $query = "";
            }
        }

        // Settings to drastically speed up installation with InnoDB
        if (! $this->execute_sql("COMMIT;")) {
            return false;
        }

        if (! $this->execute_sql("SET autocommit=1;")) {
            return false;
        }

        $sql_results .= "<span class='text-success'><b>OK</b></span>.<br>\n";
        $this->closeFile($fd);
        return $sql_results;
    }

    /**
     * Add version information to the database.
     *
     * Loads version constants from version.php and updates the version table
     * with current OpenEMR version information.
     *
     * @return bool True if version info added successfully, false otherwise
     */
    public function add_version_info(): bool
    {
        $version = VersionFile::load(dirname(__DIR__, 2));
        $version_fields = array_map($this->escapeSql(...), [
            'v_major' => $version->major,
            'v_minor' => $version->minor,
            'v_patch' => $version->patch,
            'v_realpatch' => $version->realpatch,
            'v_tag' => $version->tag,
            'v_database' => (string) $version->database,
            'v_acl' => (string) $version->acl
        ]);
        $update_parts = array_map(fn($field): string => sprintf("%s = '%s'", $field, $version_fields[$field]), array_keys($version_fields));

        // Join the parts with commas
        $update_sql = "UPDATE version SET " . implode(", ", $update_parts);

        if ($this->execute_sql($update_sql) !== false) {
            return true;
        }
        $this->error_message = "ERROR. Unable insert version information into database\n" .
        "<p>" . $this->mysqliError($this->dbh) . " (#" . $this->mysqliErrno($this->dbh) . ")\n";
        return false;
    }

    /**
     * Add the initial administrator user to the database.
     *
     * Creates the initial user group, user account, secure password hash,
     * and optionally sets up 2FA if enabled during installation.
     *
     * @return bool True if initial user added successfully, false otherwise
     */
    public function add_initial_user(): bool
    {
        $escapedGroup = $this->escapeSql($this->igroup);
        $escapedUser = $this->escapeSql($this->iuser);
        $escapedFirstName = $this->escapeSql($this->iufname);
        $escapedLastName = $this->escapeSql($this->iuname);
        if ($this->execute_sql("INSERT INTO `groups` (id, name, user) VALUES (1,'{$escapedGroup}', '{$escapedUser}')") == false) {
            $this->error_message = "ERROR. Unable to add initial user group\n" .
            "<p>" . $this->mysqliError($this->dbh) . " (#" . $this->mysqliErrno($this->dbh) . ")\n";
            return false;
        }

        if ($this->execute_sql("INSERT INTO users (id, username, password, authorized, lname, fname, facility_id, calendar, cal_ui) VALUES (1,'{$escapedUser}','NoLongerUsed',1,'{$escapedLastName}','{$escapedFirstName}',3,1,3)") == false) {
            $this->error_message = "ERROR. Unable to add initial user\n" .
            "<p>" . $this->mysqliError($this->dbh) . " (#" . $this->mysqliErrno($this->dbh) . ")\n";
            return false;
        }

        $hash = password_hash($this->iuserpass, PASSWORD_DEFAULT);
        $escapedHash = $this->escapeSql($hash);
        if (empty($hash)) {
            // Something is seriously wrong
            error_log('OpenEMR Error : OpenEMR is not working because unable to create a hash.');
            $this->die("OpenEMR Error : OpenEMR is not working because unable to create a hash.");
        }
        if ($this->execute_sql("INSERT INTO users_secure (id, username, password, last_update_password) VALUES (1,'{$escapedUser}','{$escapedHash}',NOW())") == false) {
            $this->error_message = "ERROR. Unable to add initial user login credentials\n" .
            "<p>" . $this->mysqliError($this->dbh) . " (#" . $this->mysqliErrno($this->dbh) . ")\n";
            return false;
        }

        // Create new 2fa if enabled
        if (($this->i2faEnable) && (!empty($this->i2faSecret)) && $this->totpClassExists() && $this->cryptoGenClassExists()) {
            // Encrypt the new secret with the hashed password
            $secret = $this->encryptTotpSecret($this->i2faSecret, $hash);
            $escapedSecret = $this->escapeSql($secret);
            if ($this->execute_sql("INSERT INTO login_mfa_registrations (user_id, name, method, var1, var2) VALUES (1, 'App Based 2FA', 'TOTP', '{$escapedSecret}', '')") == false) {
                $this->error_message = "ERROR. Unable to add initial user's 2FA credentials\n" .
                    "<p>" . $this->mysqliError($this->dbh) . " (#" . $this->mysqliErrno($this->dbh) . ")\n";
                return false;
            }
        }

        return true;
    }

    /**
     * Handle the additional users now that our gacl's have finished installing.
     */
    public function install_additional_users(): bool
    {
        // Add the official openemr users (services)
        return $this->load_file($this->additional_users, 'Additional Official Users') !== false;
    }

    /**
     * Configure Care Coordination module ACL permissions.
     *
     * Sets up module access control by linking the Carecoordination module
     * to the admin group with appropriate permissions.
     *
     * @return bool True if configuration successful, false otherwise
     */
    public function on_care_coordination(): bool
    {
        $resource = $this->execute_sql("SELECT `mod_id` FROM `modules` WHERE `mod_name` = 'Carecoordination' LIMIT 1");
        $resource_array = $this->mysqliFetchArray($resource, MYSQLI_ASSOC);
        $modId = $resource_array['mod_id'];
        if (empty($modId)) {
            $this->error_message = "ERROR configuring Care Coordination module. Unable to get mod_id for Carecoordination module\n";
            return false;
        }

        $resource = $this->execute_sql("SELECT `section_id` FROM `module_acl_sections` WHERE `section_identifier` = 'carecoordination' LIMIT 1");
        $resource_array = $this->mysqliFetchArray($resource, MYSQLI_ASSOC);
        $sectionId = $resource_array['section_id'];
        if (empty($sectionId)) {
            $this->error_message = "ERROR configuring Care Coordination module. Unable to get section_id for carecoordination module section\n";
            return false;
        }

        $resource = $this->execute_sql("SELECT `id` FROM `gacl_aro_groups` WHERE `value` = 'admin' LIMIT 1");
        $resource_array = $this->mysqliFetchArray($resource, MYSQLI_ASSOC);
        $groupId = $resource_array['id'];
        if (empty($groupId)) {
            $this->error_message = "ERROR configuring Care Coordination module. Unable to get id for gacl_aro_groups admin section\n";
            return false;
        }

        if ($this->execute_sql("INSERT INTO `module_acl_group_settings` (`module_id`, `group_id`, `section_id`, `allowed`) VALUES ('" . $this->escapeSql($modId) . "', '" . $this->escapeSql($groupId) . "', '" . $this->escapeSql($sectionId) . "', 1)") == false) {
            $this->error_message = "ERROR configuring Care Coordination module. Unable to add the module_acl_group_settings acl entry\n";
            return false;
        }

        return true;
    }

    /**
     * Generates the initial user's 2FA QR Code
     */
    public function get_initial_user_mfa_totp(): Totp|false
    {
        if (($this->i2faEnable) && (!empty($this->i2faSecret)) && $this->totpClassExists()) {
            return $this->createTotpInstance($this->i2faSecret, $this->iuser);
        }
        return false;
    }

    private function siteDirectoryExists(): bool
    {
        return $this->fileExists(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'));
    }

    public function validate_site_source(): bool
    {
        return $this->siteDirectoryExists() || $this->validateCopySource();
    }

    private function validateCopySource(): bool
    {
        $base = OEGlobalsBag::getInstance()->getString('OE_SITES_BASE');
        $error = SiteCopySource::validationError($this->source_site_id, $base);
        if ($error !== null) {
            $this->error_message = $error;
            return false;
        }
        return true;
    }

    public function create_site_directory(): bool
    {
        if (!$this->siteDirectoryExists()) {
            if (!$this->validateCopySource()) {
                return false;
            }
            $source_directory      = $GLOBALS['OE_SITES_BASE'] . "/" . $this->source_site_id;
            $destination_directory = $GLOBALS['OE_SITE_DIR'];
            if (! $this->recurse_copy($source_directory, $destination_directory)) {
                $this->error_message = "unable to copy directory: '$source_directory' to '$destination_directory'. " . $this->error_message;
                return false;
            }
            // the new site will create it's own keys so okay to delete these copied from the source site
            if (!$this->clone_database) {
                $files = $this->globPattern($destination_directory . "/documents/logs_and_misc/methods/*");
                if ($files !== false) {
                    array_map($this->unlinkFile(...), $files);
                }
            }
            // A cloned or copied site must never inherit the source site's audit database credentials.
            if (is_string($destination_directory)) {
                foreach (['audit-db.php', 'audit-db.json'] as $auditCredFile) {
                    $credPath = $destination_directory . '/documents/logs_and_misc/' . $auditCredFile;
                    if (is_file($credPath) && !$this->unlinkFile($credPath)) {
                        $this->error_message = "unable to remove copied audit credential: '$credPath'.";
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Write the database configuration file (sqlconf.php).
     *
     * Creates the site directory if needed and writes the database
     * connection configuration to the sqlconf.php file.
     *
     * @return bool True if configuration written successfully, false otherwise
     */
    public function write_configuration_file(bool $configured = true): bool
    {
        if (!$this->create_site_directory()) {
            return false;
        }
        @$this->touchFile($this->conffile); // php bug
        $fd = @$this->openFile($this->conffile, 'w');
        if (! $fd) {
            $this->error_message = 'unable to open configuration file for writing: ' . $this->conffile;
            return false;
        }

        $string = '<?php
//  OpenEMR
//  MySQL Config

';

        $it_died = 0;   // fmg: variable keeps running track of any errors

        // writeToFile returns int|false — bytes written, or false. The
        // prior `writeToFile(...) or $it_died++` idiom only caught false
        // (and empty-string writes); a short write (fwrite returning
        // fewer bytes than requested, e.g. disk full mid-write) returned
        // a truthy positive int and was silently accepted, leaving
        // sqlconf.php truncated while quick_install reported success.
        // Treat any return value shorter than strlen() as a failure.
        $writeFull = fn(string $data): bool => $this->writeToFile($fd, $data) === strlen($data);

        if (!$writeFull($string)) {
            $it_died++;
        }
        if (!$writeFull("\$host\t= '$this->server';\n")) {
            $it_died++;
        }
        if (!$writeFull("\$port\t= '$this->port';\n")) {
            $it_died++;
        }
        if (!$writeFull("\$login\t= '$this->login';\n")) {
            $it_died++;
        }
        if (!$writeFull("\$pass\t= '$this->pass';\n")) {
            $it_died++;
        }
        if (!$writeFull("\$dbase\t= '$this->dbname';\n")) {
            $it_died++;
        }

        // The $config marker tells the docker entrypoint (and setup.php
        // web flow) whether install has fully committed. Callers writing
        // credentials mid-install pass $configured=false — so Gacl and
        // other helpers that read sqlconf.php can find connection
        // details — then re-call with $configured=true after every
        // seeding step has committed. See the two-phase write in
        // quick_install() below.
        $configMarker = $configured ? '1' : '0';
        $string = '
$sqlconf = [];
global $sqlconf;
$sqlconf["host"]= $host;
$sqlconf["port"] = $port;
$sqlconf["login"] = $login;
$sqlconf["pass"] = $pass;
$sqlconf["dbase"] = $dbase;

//////////////////////////
//////////////////////////
//////////////////////////
//////DO NOT TOUCH THIS///
$config = ' . $configMarker . '; /////////////
//////////////////////////
//////////////////////////
//////////////////////////
?>
';

        if (!$writeFull($string)) {
            $it_died++;
        }
        if (!$this->closeFile($fd)) {
            $it_died++;
        }

        // it's rather irresponsible to not report errors when writing this file.
        if ($it_died != 0) {
            $this->error_message = "ERROR. Couldn't write $it_died lines to config file '$this->conffile'.\n";
            return false;
        }

        // Tell PHP that its cached bytecode version of sqlconf.php is no longer usable.
        // @codeCoverageIgnoreStart
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->conffile, true);
        }
        // @codeCoverageIgnoreEnd

        $siteDir = dirname($this->conffile);
        if ($siteDir !== '' && $siteDir !== '.') {
            \OpenEMR\BC\DatabaseConnectionOptions::forget($siteDir);
        }

        return true;
    }

    /**
     * Insert global configuration settings into the database.
     *
     * Loads the global settings metadata and inserts default values
     * into the globals table for system configuration.
     *
     * @return true Always returns true
     */
    public function insert_globals(): true
    {
        $GLOBALS['temp_skip_translations'] = true;
        $skipGlobalEvent = true; // use in globals.inc.php script to skip event stuff
        require(__DIR__ . '/../globals.inc.php');
        /** @phpstan-ignore variable.undefined */
        foreach ($GLOBALS_METADATA as $grparr) {
            foreach ($grparr as $fldid => $fldarr) {
                [$fldname, $fldtype, $flddef, $flddesc] = $fldarr;
                if (is_array($fldtype) || !str_starts_with((string) $fldtype, 'm_')) {
                    $this->writeGlobal($fldid, $flddef, 0, true);
                }
            }
        }

        return true;
    }

    /**
     * Write a global setting to the database
     *
     * @param string $name Global name
     * @param string $value Global value
     * @param int $index Global index (default: 0)
     * @param bool $insert_only If true, only insert if not exists; if false, use REPLACE INTO (default: false)
     * @return bool True on success, false on failure
     */
    protected function writeGlobal(string $name, string $value, int $index = 0, bool $insert_only = false): bool
    {
        $expression = "%s INTO globals ( gl_name, gl_index, gl_value ) VALUES ( '%s', '%d', '%s' )";
        if ($insert_only) {
            $check_sql = "SELECT count(*) AS count FROM globals WHERE gl_name = '%s'";
            $sql = sprintf($check_sql, $this->escapeSql($name));
            $res = $this->execute_sql($sql);
            $row = $this->mysqliFetchArray($res, MYSQLI_ASSOC);

            if (!empty($row['count'])) {
                return true; // Already exists, skip
            }

            $sql = sprintf($expression, 'INSERT', $this->escapeSql($name), $index, $this->escapeSql($value));
        } else {
            $sql = sprintf($expression, 'REPLACE', $this->escapeSql($name), $index, $this->escapeSql($value));
        }

        return $this->execute_sql($sql) !== false;
    }

    /**
     * Add arbitrary custom globals to the database after insert_globals
     *
     * @param array $new_globals Associative array where keys are global names and values are configuration arrays.
     *                           Each configuration array can contain:
     *                           - 'value' (string): The global value (default: '')
     *                           - 'index' (int): The global index (default: 0)
     * @return bool True on success, false on failure
     */
    public function upsertCustomGlobals(array $new_globals): bool
    {
        foreach ($new_globals as $global_name => $global_config) {
            if (!is_array($global_config) || empty($global_name)) {
                continue;
            }

            $global_value = $global_config['value'] ?? '';
            $global_index = isset($global_config['index']) ? intval($global_config['index']) : 0;

            if (!$this->writeGlobal($global_name, $global_value, $global_index, false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Install the Generic Access Control List (GACL) system.
     *
     * Creates all access control objects (ACOs), sections, and groups
     * needed for OpenEMR's role-based access control system.
     *
     * @return bool True if GACL installation successful, false otherwise
     */
    public function install_gacl(): bool
    {
        $gacl = $this->newGaclApi();

        // Create the ACO sections.  Every ACO must have a section.
        if ($gacl->add_object_section('Accounting', 'acct', 10, 0, 'ACO') === false) {
            $this->error_message = "ERROR, Unable to create the access controls for OpenEMR.";
            return false;
        }
        // xl('Accounting')
        $gacl->add_object_section('Administration', 'admin', 10, 0, 'ACO');
        // xl('Administration')
        $gacl->add_object_section('Encounters', 'encounters', 10, 0, 'ACO');
        // xl('Encounters')
        $gacl->add_object_section('Lists', 'lists', 10, 0, 'ACO');
        // xl('Lists')
        $gacl->add_object_section('Patients', 'patients', 10, 0, 'ACO');
        // xl('Patients')
        $gacl->add_object_section('Sensitivities', 'sensitivities', 10, 0, 'ACO');
        // xl('Sensitivities')
        $gacl->add_object_section('Placeholder', 'placeholder', 10, 0, 'ACO');
        // xl('Placeholder')
        $gacl->add_object_section('Nation Notes', 'nationnotes', 10, 0, 'ACO');
        // xl('Nation Notes')
        $gacl->add_object_section('CAMOS', 'camos', 10, 0, 'ACO');
        // xl('CAMOS')
        $gacl->add_object_section('Patient Portal', 'patientportal', 10, 0, 'ACO');
        // xl('Patient Portal')
        $gacl->add_object_section('Menus', 'menus', 10, 0, 'ACO');
        // xl('Menus')
        $gacl->add_object_section('Groups', 'groups', 10, 0, 'ACO');
        // xl('Groups')
        $gacl->add_object_section('Inventory', 'inventory', 10, 0, 'ACO');
        // xl('Inventory')

        // Create Accounting ACOs.
        $gacl->add_object('acct', 'Billing (write optional)', 'bill', 10, 0, 'ACO');
        // xl('Billing (write optional)')
        $gacl->add_object('acct', 'Price Discounting', 'disc', 10, 0, 'ACO');
        // xl('Price Discounting')
        $gacl->add_object('acct', 'EOB Data Entry', 'eob', 10, 0, 'ACO');
        // xl('EOB Data Entry')
        $gacl->add_object('acct', 'Financial Reporting - my encounters', 'rep', 10, 0, 'ACO');
        // xl('Financial Reporting - my encounters')
        $gacl->add_object('acct', 'Financial Reporting - anything', 'rep_a', 10, 0, 'ACO');
        // xl('Financial Reporting - anything')

        // Create Administration ACOs.
        $gacl->add_object('admin', 'Superuser', 'super', 10, 0, 'ACO');
        // xl('Superuser')
        $gacl->add_object('admin', 'Calendar Settings', 'calendar', 10, 0, 'ACO');
        // xl('Calendar Settings')
        $gacl->add_object('admin', 'Database Reporting', 'database', 10, 0, 'ACO');
        // xl('Database Reporting')
        $gacl->add_object('admin', 'Forms Administration', 'forms', 10, 0, 'ACO');
        // xl('Forms Administration')
        $gacl->add_object('admin', 'Practice Settings', 'practice', 10, 0, 'ACO');
        // xl('Practice Settings')
        $gacl->add_object('admin', 'Superbill Codes Administration', 'superbill', 10, 0, 'ACO');
        // xl('Superbill Codes Administration')
        $gacl->add_object('admin', 'Users/Groups/Logs Administration', 'users', 10, 0, 'ACO');
        // xl('Users/Groups/Logs Administration')
        $gacl->add_object('admin', 'Batch Communication Tool', 'batchcom', 10, 0, 'ACO');
        // xl('Batch Communication Tool')
        $gacl->add_object('admin', 'Language Interface Tool', 'language', 10, 0, 'ACO');
        // xl('Language Interface Tool')
        $gacl->add_object('admin', 'Inventory Administration', 'drugs', 10, 0, 'ACO');
        // xl('Inventory Administration')
        $gacl->add_object('admin', 'ACL Administration', 'acl', 10, 0, 'ACO');
        // xl('ACL Administration')
        $gacl->add_object('admin', 'Menu', 'menu', 10, 0, 'ACO');
        // xl('Menu')
        $gacl->add_object('admin', 'Manage modules', 'manage_modules', 10, 0, 'ACO');
        // xl('Manage modules')


        // Create ACOs for encounters.
        $gacl->add_object('encounters', 'Authorize - my encounters', 'auth', 10, 0, 'ACO');
        // xl('Authorize - my encounters')
        $gacl->add_object('encounters', 'Authorize - any encounters', 'auth_a', 10, 0, 'ACO');
        // xl('Authorize - any encounters')
        $gacl->add_object('encounters', 'Coding - my encounters (write,wsome optional)', 'coding', 10, 0, 'ACO');
        // xl('Coding - my encounters (write,wsome optional)')
        $gacl->add_object('encounters', 'Coding - any encounters (write,wsome optional)', 'coding_a', 10, 0, 'ACO');
        // xl('Coding - any encounters (write,wsome optional)')
        $gacl->add_object('encounters', 'Notes - my encounters (write,addonly optional)', 'notes', 10, 0, 'ACO');
        // xl('Notes - my encounters (write,addonly optional)')
        $gacl->add_object('encounters', 'Notes - any encounters (write,addonly optional)', 'notes_a', 10, 0, 'ACO');
        // xl('Notes - any encounters (write,addonly optional)')
        $gacl->add_object('encounters', 'Fix encounter dates - any encounters', 'date_a', 10, 0, 'ACO');
        // xl('Fix encounter dates - any encounters')
        $gacl->add_object('encounters', 'Less-protected information (write,addonly optional)', 'relaxed', 10, 0, 'ACO');
        // xl('Less-protected information (write,addonly optional)')

        // Create ACOs for lists.
        $gacl->add_object('lists', 'Default List (write,addonly optional)', 'default', 10, 0, 'ACO');
        // xl('Default List (write,addonly optional)')
        $gacl->add_object('lists', 'State List (write,addonly optional)', 'state', 10, 0, 'ACO');
        // xl('State List (write,addonly optional)')
        $gacl->add_object('lists', 'Country List (write,addonly optional)', 'country', 10, 0, 'ACO');
        // xl('Country List (write,addonly optional)')
        $gacl->add_object('lists', 'Language List (write,addonly optional)', 'language', 10, 0, 'ACO');
        // xl('Language List (write,addonly optional)')
        $gacl->add_object('lists', 'Ethnicity-Race List (write,addonly optional)', 'ethrace', 10, 0, 'ACO');
        // xl('Ethnicity-Race List (write,addonly optional)')

        // Create ACOs for patientportal.
        $gacl->add_object('patientportal', 'Patient Portal', 'portal', 10, 0, 'ACO');
        // xl('Patient Portal')

        // Create ACOs for modules.
        $gacl->add_object('menus', 'Modules', 'modle', 10, 0, 'ACO');
        // xl('Modules')

        // Create ACOs for patients.
        $gacl->add_object('patients', 'Appointments (write,wsome optional)', 'appt', 10, 0, 'ACO');
        // xl('Appointments (write,wsome optional)')
        $gacl->add_object('patients', 'Demographics (write,addonly optional)', 'demo', 10, 0, 'ACO');
        // xl('Demographics (write,addonly optional)')
        $gacl->add_object('patients', 'Medical/History (write,addonly optional)', 'med', 10, 0, 'ACO');
        // xl('Medical/History (write,addonly optional)')
        $gacl->add_object('patients', 'Transactions (write optional)', 'trans', 10, 0, 'ACO');
        // xl('Transactions (write optional)')
        $gacl->add_object('patients', 'Documents (write,addonly optional)', 'docs', 10, 0, 'ACO');
        // xl('Documents (write,addonly optional)')
        $gacl->add_object('patients', 'Documents Delete', 'docs_rm', 10, 0, 'ACO');
        // xl('Documents Delete')
        $gacl->add_object('patients', 'Patient Notes (write,addonly optional)', 'notes', 10, 0, 'ACO');
        // xl('Patient Notes (write,addonly optional)')
        $gacl->add_object('patients', 'Sign Lab Results (write,addonly optional)', 'sign', 10, 0, 'ACO');
        // xl('Sign Lab Results (write,addonly optional)')
        $gacl->add_object('patients', 'Patient Reminders (write,addonly optional)', 'reminder', 10, 0, 'ACO');
        // xl('Patient Reminders (write,addonly optional)')
        $gacl->add_object('patients', 'Clinical Reminders/Alerts (write,addonly optional)', 'alert', 10, 0, 'ACO');
        // xl('Clinical Reminders/Alerts (write,addonly optional)')
        $gacl->add_object('patients', 'Disclosures (write,addonly optional)', 'disclosure', 10, 0, 'ACO');
        // xl('Disclosures (write,addonly optional)')
        $gacl->add_object('patients', 'Prescriptions (write,addonly optional)', 'rx', 10, 0, 'ACO');
        // xl('Prescriptions (write,addonly optional)')
        $gacl->add_object('patients', 'Amendments (write,addonly optional)', 'amendment', 10, 0, 'ACO');
        // xl('Amendments (write,addonly optional)')
        $gacl->add_object('patients', 'Lab Results (write,addonly optional)', 'lab', 10, 0, 'ACO');
        // xl('Lab Results (write,addonly optional)')
        $gacl->add_object('patients', 'Patient Report', 'pat_rep', 10, 0, 'ACO');
        // xl('Patient Report')
        $gacl->add_object('patients', 'Patient Flags (write optional)', 'flags', 10, 0, 'ACO');
        // xl('Patient Flags (write optional)')


        $gacl->add_object('groups', 'View/Add/Update groups', 'gadd', 10, 0, 'ACO');
        // xl('View/Add/Update groups')
        $gacl->add_object('groups', 'View/Create/Update groups appointment in calendar', 'gcalendar', 10, 0, 'ACO');
        // xl('View/Create/Update groups appointment in calendar')
        $gacl->add_object('groups', 'Group encounter log', 'glog', 10, 0, 'ACO');
        // xl('Group encounter log')
        $gacl->add_object('groups', 'Group detailed log of appointment in patient record', 'gdlog', 10, 0, 'ACO');
        // xl('Group detailed log of appointment in patient record')
        $gacl->add_object('groups', 'Send message from the permanent group therapist to the personal therapist', 'gm', 10, 0, 'ACO');
        // xl('Send message from the permanent group therapist to the personal therapist')

        // Create ACOs for sensitivities.
        $gacl->add_object('sensitivities', 'Normal', 'normal', 10, 0, 'ACO');
        // xl('Normal')
        $gacl->add_object('sensitivities', 'High', 'high', 20, 0, 'ACO');
        // xl('High')

        // Create ACO for placeholder.
        $gacl->add_object('placeholder', 'Placeholder (Maintains empty ACLs)', 'filler', 10, 0, 'ACO');
        // xl('Placeholder (Maintains empty ACLs)')

        // Create ACO for nationnotes.
        $gacl->add_object('nationnotes', 'Nation Notes Configure', 'nn_configure', 10, 0, 'ACO');
        // xl('Nation Notes Configure')

        // Create ACO for CAMOS template curation.
        $gacl->add_object('camos', 'CAMOS Template Curator', 'administer', 10, 0, 'ACO');
        // xl('CAMOS Template Curator')

        // Create ACOs for Inventory.
        $gacl->add_object('inventory', 'Lots', 'lots', 10, 0, 'ACO');
        // xl('Lots')
        $gacl->add_object('inventory', 'Sales', 'sales', 20, 0, 'ACO');
        // xl('Sales')
        $gacl->add_object('inventory', 'Purchases', 'purchases', 30, 0, 'ACO');
        // xl('Purchases')
        $gacl->add_object('inventory', 'Transfers', 'transfers', 40, 0, 'ACO');
        // xl('Transfers')
        $gacl->add_object('inventory', 'Adjustments', 'adjustments', 50, 0, 'ACO');
        // xl('Adjustments')
        $gacl->add_object('inventory', 'Consumption', 'consumption', 60, 0, 'ACO');
        // xl('Consumption')
        $gacl->add_object('inventory', 'Destruction', 'destruction', 70, 0, 'ACO');
        // xl('Destruction')
        $gacl->add_object('inventory', 'Reporting', 'reporting', 80, 0, 'ACO');
        // xl('Reporting')

        // Create ARO groups.
        $users = $gacl->add_group('users', 'OpenEMR Users', 0, 'ARO');
        // xl('OpenEMR Users')
        $admin = $gacl->add_group('admin', 'Administrators', $users, 'ARO');
        // xl('Administrators')
        $clin  = $gacl->add_group('clin', 'Clinicians', $users, 'ARO');
        // xl('Clinicians')
        $doc   = $gacl->add_group('doc', 'Physicians', $users, 'ARO');
        // xl('Physicians')
        $front = $gacl->add_group('front', 'Front Office', $users, 'ARO');
        // xl('Front Office')
        $back  = $gacl->add_group('back', 'Accounting', $users, 'ARO');
        // xl('Accounting')
        $breakglass  = $gacl->add_group('breakglass', 'Emergency Login', $users, 'ARO');
        // xl('Emergency Login')


        // Create a Users section for the AROs (humans).
        $gacl->add_object_section('Users', 'users', 10, 0, 'ARO');
        // xl('Users')

        // Create the Administrator in the above-created "users" section
        // and add him/her to the above-created "admin" group.
        // If this script is being used by OpenEMR's setup, then will
        //   incorporate the installation values. Otherwise will
        //    hardcode the 'admin' user.
        $gacl->add_object('users', $this->iuname, $this->iuser, 10, 0, 'ARO');
        $gacl->add_group_object($admin, 'users', $this->iuser, 'ARO');

        // Declare return terms for language translations
        //  xl('write') xl('wsome') xl('addonly') xl('view')

        // Set permissions for administrators.
        $gacl->add_acl(
            [
                'acct' => ['bill', 'disc', 'eob', 'rep', 'rep_a'],
                'admin' => ['calendar', 'database', 'forms', 'practice', 'superbill', 'users', 'batchcom', 'language', 'super', 'drugs', 'acl', 'menu', 'manage_modules'],
                'encounters' => ['auth_a', 'auth', 'coding_a', 'coding', 'notes_a', 'notes', 'date_a', 'relaxed'],
                'inventory' => ['lots', 'sales', 'purchases', 'transfers', 'adjustments', 'consumption', 'destruction', 'reporting'],
                'lists' => ['default','state','country','language','ethrace'],
                'patients' => ['appt', 'demo', 'med', 'trans', 'docs', 'notes', 'sign', 'reminder', 'alert', 'disclosure', 'rx', 'amendment', 'lab', 'docs_rm','pat_rep', 'flags'],
                'sensitivities' => ['normal', 'high'],
                'nationnotes' => ['nn_configure'],
                'camos' => ['administer'],
                'patientportal' => ['portal'],
                'menus' => ['modle'],
                'groups' => ['gadd','gcalendar','glog','gdlog','gm']
            ],
            null,
            [$admin],
            null,
            null,
            1,
            1,
            'write',
            'Administrators can do anything'
        );
        // xl('Administrators can do anything')

        // Set permissions for physicians.
        $gacl->add_acl(
            [
                'patients' => ['pat_rep']
            ],
            null,
            [$doc],
            null,
            null,
            1,
            1,
            'view',
            'Things that physicians can only read'
        );
        // xl('Things that physicians can only read')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$doc],
            null,
            null,
            1,
            1,
            'addonly',
            'Things that physicians can read and enter but not modify'
        );
        // xl('Things that physicians can read and enter but not modify')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$doc],
            null,
            null,
            1,
            1,
            'wsome',
            'Things that physicians can read and partly modify'
        );
        // xl('Things that physicians can read and partly modify')
        $gacl->add_acl(
            [
                'acct' => ['disc', 'rep'],
                'admin' => ['drugs'],
                'encounters' => ['auth_a', 'auth', 'coding_a', 'coding', 'notes_a', 'notes', 'date_a', 'relaxed'],
                'patients' => ['appt', 'demo', 'med', 'trans', 'docs', 'notes', 'sign', 'reminder', 'alert',
                    'disclosure', 'rx', 'amendment', 'lab', 'flags'],
                'sensitivities' => ['normal', 'high'],
                'camos' => ['administer'],
                'groups' => ['gcalendar','glog']
            ],
            null,
            [$doc],
            null,
            null,
            1,
            1,
            'write',
            'Things that physicians can read and modify'
        );
        // xl('Things that physicians can read and modify')

        // Set permissions for clinicians.
        $gacl->add_acl(
            [
                'patients' => ['pat_rep']
            ],
            null,
            [$clin],
            null,
            null,
            1,
            1,
            'view',
            'Things that clinicians can only read'
        );
        // xl('Things that clinicians can only read')
        $gacl->add_acl(
            [
                'encounters' => ['notes', 'relaxed'],
                'patients' => ['demo', 'docs', 'notes','trans', 'reminder', 'alert', 'disclosure', 'rx', 'amendment', 'lab'],
                'sensitivities' => ['normal']
            ],
            null,
            [$clin],
            null,
            null,
            1,
            1,
            'addonly',
            'Things that clinicians can read and enter but not modify'
        );
        // xl('Things that clinicians can read and enter but not modify')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$clin],
            null,
            null,
            1,
            1,
            'wsome',
            'Things that clinicians can read and partly modify'
        );
        // xl('Things that clinicians can read and partly modify')
        $gacl->add_acl(
            [
                'admin' => ['drugs'],
                'camos' => ['administer'],
                'encounters' => ['auth', 'coding', 'notes'],
                'patients' => ['appt', 'med', 'flags'],
                'groups' => ['gcalendar', 'glog']
            ],
            null,
            [$clin],
            null,
            null,
            1,
            1,
            'write',
            'Things that clinicians can read and modify'
        );
        // xl('Things that clinicians can read and modify')

        // Set permissions for front office staff.
        $gacl->add_acl(
            [
                'patients' => ['alert']
            ],
            null,
            [$front],
            null,
            null,
            1,
            1,
            'view',
            'Things that front office can only read'
        );
        // xl('Things that front office can only read')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$front],
            null,
            null,
            1,
            1,
            'addonly',
            'Things that front office can read and enter but not modify'
        );
        // xl('Things that front office can read and enter but not modify')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$front],
            null,
            null,
            1,
            1,
            'wsome',
            'Things that front office can read and partly modify'
        );
        // xl('Things that front office can read and partly modify')
        $gacl->add_acl(
            [
                'patients' => ['appt', 'demo', 'flags'],
                'groups' => ['gcalendar']
            ],
            null,
            [$front],
            null,
            null,
            1,
            1,
            'write',
            'Things that front office can read and modify'
        );
        // xl('Things that front office can read and modify')

        // Set permissions for back office staff.
        $gacl->add_acl(
            [
                'patients' => ['alert', 'flags']
            ],
            null,
            [$back],
            null,
            null,
            1,
            1,
            'view',
            'Things that back office can only read'
        );
        // xl('Things that back office can only read')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$back],
            null,
            null,
            1,
            1,
            'addonly',
            'Things that back office can read and enter but not modify'
        );
        // xl('Things that back office can read and enter but not modify')
        $gacl->add_acl(
            [
                'placeholder' => ['filler']
            ],
            null,
            [$back],
            null,
            null,
            1,
            1,
            'wsome',
            'Things that back office can read and partly modify'
        );
        // xl('Things that back office can read and partly modify')
        $gacl->add_acl(
            [
                'acct' => ['bill', 'disc', 'eob', 'rep', 'rep_a'],
                'admin' => ['practice', 'superbill'],
                'encounters' => ['auth_a', 'coding_a', 'date_a'],
                'patients' => ['appt', 'demo']
            ],
            null,
            [$back],
            null,
            null,
            1,
            1,
            'write',
            'Things that back office can read and modify'
        );
        // xl('Things that back office can read and modify')

        // Set permissions for Emergency Login.
        $gacl->add_acl(
            [
                'acct' => ['bill', 'disc', 'eob', 'rep', 'rep_a'],
                'admin' => ['calendar', 'database', 'forms', 'practice', 'superbill', 'users', 'batchcom', 'language', 'super', 'drugs', 'acl', 'menu', 'manage_modules'],
                'encounters' => ['auth_a', 'auth', 'coding_a', 'coding', 'notes_a', 'notes', 'date_a', 'relaxed'],
                'inventory' => ['lots', 'sales', 'purchases', 'transfers', 'adjustments', 'consumption', 'destruction', 'reporting'],
                'lists' => ['default','state','country','language','ethrace'],
                'patients' => ['appt', 'demo', 'med', 'trans', 'docs', 'notes', 'sign', 'reminder', 'alert', 'disclosure', 'rx', 'amendment', 'lab', 'docs_rm','pat_rep', 'flags'],
                'sensitivities' => ['normal', 'high'],
                'nationnotes' => ['nn_configure'],
                'camos' => ['administer'],
                'patientportal' => ['portal'],
                'menus' => ['modle'],
                'groups' => ['gadd','gcalendar','glog','gdlog','gm']
            ],
            null,
            [$breakglass],
            null,
            null,
            1,
            1,
            'write',
            'Emergency Login user can do anything'
        );
        // xl('Emergency Login user can do anything')

        return true;
    }


    /**
     * Create the insert-only audit account with the root connection.
     *
     * CREATE USER is exclusive, so an account that already exists keeps
     * its password. The credential file is written only when this process
     * can store it. Otherwise the application account still appends.
     */
    public function installAuditAccount(): bool
    {
        $bag = \OpenEMR\Core\OEGlobalsBag::getInstance();
        $base = $bag->getString('OE_SITES_BASE');
        if ($base !== '') {
            $siteDir = $base . '/' . $this->site;
        } else {
            $siteDir = $bag->getString('OE_SITE_DIR');
            if ($siteDir === '') {
                return false;
            }
        }
        $existingCredential = AuditDatabaseCredential::read($siteDir);
        if ($existingCredential instanceof AuditDatabaseCredential) {
            if (!$this->no_root_db_access && AuditLogGrantPlan::accepts($this->dbname, $existingCredential->user, $this->loginhost)) {
                $this->disconnect();
                if ($this->root_database_connection()) {
                    $tables = $this->applicationTableNames();
                    $existingPlan = new AuditLogGrantPlan(
                        database: $this->dbname,
                        applicationUser: $this->login,
                        applicationHost: $this->loginhost,
                        auditUser: $existingCredential->user,
                        auditHost: $this->loginhost,
                    );
                    foreach (
                        $existingPlan->grantStatements(
                            in_array('log_chain_anchor', $tables, true),
                            in_array('log_chain_link', $tables, true),
                            in_array('log_chain_epoch', $tables, true),
                        ) as $statement
                    ) {
                        if ($this->execute_sql($statement, false) === false) {
                            $this->logger->warning('Unable to reapply grants for the existing audit database account');
                            break;
                        }
                    }
                    $this->disconnect();
                }
                $this->user_database_connection();
            }

            return true;
        }
        if ($this->no_root_db_access) {
            return false;
        }
        if (!AuditDatabaseCredential::canStore($siteDir)) {
            return false;
        }
        if (!AuditLogGrantPlan::accepts($this->dbname, $this->login, $this->loginhost)) {
            return false;
        }

        $auditUser = 'oe_audit_' . substr(hash('sha256', $this->dbname), 0, 12);
        $plan = new AuditLogGrantPlan(
            database: $this->dbname,
            applicationUser: $this->login,
            applicationHost: $this->loginhost,
            auditUser: $auditUser,
            auditHost: $this->loginhost,
        );
        $this->disconnect();
        if (!$this->root_database_connection()) {
            $this->user_database_connection();

            return false;
        }
        if ($this->auditAccountAlreadyExists($auditUser, $this->loginhost) !== false) {
            $this->disconnect();
            $this->user_database_connection();

            return false;
        }
        $tables = $this->applicationTableNames();
        $includeChainAnchor = in_array('log_chain_anchor', $tables, true);
        $includeChainLink = in_array('log_chain_link', $tables, true);
        $includeChainEpoch = in_array('log_chain_epoch', $tables, true);

        $password = bin2hex(random_bytes(24));
        $requireClause = '';
        if (getenv('FORCE_DATABASE_X509_CONNECT', true) == 1) {
            $requireClause = 'REQUIRE X509';
        } elseif (getenv('FORCE_DATABASE_SSL_CONNECT', true) == 1) {
            $requireClause = 'REQUIRE SSL';
        }
        $created = $this->execute_sql($plan->createAccountStatement($password, $requireClause), false);
        if ($created === false) {
            $this->disconnect();
            $this->user_database_connection();

            return false;
        }
        foreach ($plan->grantStatements($includeChainAnchor, $includeChainLink, $includeChainEpoch) as $statement) {
            if ($this->execute_sql($statement, false) === false) {
                $this->execute_sql($plan->dropAccountStatement(), false);
                $this->disconnect();
                $this->user_database_connection();

                return false;
            }
        }
        $stored = true;
        try {
            AuditDatabaseCredential::create($auditUser, $password)->write($siteDir);
        } catch (\RuntimeException $failure) {
            $stored = false;
            $this->logger->error('Unable to store the audit database account', ['exception' => $failure]);
            $this->execute_sql($plan->dropAccountStatement(), false);
        }
        if ($stored && $tables !== []) {
            $this->narrowApplicationPrivileges($tables);
        }
        $this->disconnect();
        $this->user_database_connection();

        return $stored;
    }

    /**
     * Narrow the application database account using the active root connection
     * so it cannot UPDATE, DELETE, DROP, ALTER, TRIGGER, or INDEX on audit tables.
     *
     * @param list<string> $tables
     */
    private function narrowApplicationPrivileges(array $tables): void
    {
        if (!AuditLogGrantPlan::accepts($this->dbname, $this->login, $this->loginhost)) {
            $this->logger->warning('Skipping application privilege narrowing for non-simple identifier');

            return;
        }
        $revoked = false;
        $statements = [
            ...AuditLogGrantPlan::narrowApplicationStatements($this->dbname, $this->login, $this->loginhost),
            ...AuditLogGrantPlan::tablePrivilegeStatements($this->dbname, $this->login, $this->loginhost, $tables),
        ];
        foreach ($statements as $index => $statement) {
            if ($this->execute_sql($statement, false) === false) {
                $this->logger->warning('Unable to narrow application privileges on audit tables');
                if ($revoked) {
                    $restore = AuditLogGrantPlan::restoreApplicationPrivilegesStatement(
                        $this->dbname,
                        $this->login,
                        $this->loginhost,
                    );
                    if ($this->execute_sql($restore, false) === false) {
                        $this->logger->error('Unable to restore application database privileges after narrowing failure');
                    }
                }

                return;
            }
            if ($index === 0) {
                $revoked = true;
            }
        }
    }

    /**
     * @return list<string>
     */
    protected function applicationTableNames(): array
    {
        $result = $this->execute_sql(
            "SHOW FULL TABLES FROM `" . $this->dbname . "` WHERE Table_type = 'BASE TABLE'",
            false,
        );
        if (!$result instanceof \mysqli_result) {
            return [];
        }
        $names = [];
        while (true) {
            $row = $this->mysqliFetchArray($result, MYSQLI_NUM);
            if (!is_array($row)) {
                break;
            }
            $name = $row[0] ?? null;
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * True when the audit account is already present, false when it is
     * absent, null when the server did not answer.
     */
    protected function auditAccountAlreadyExists(string $user, string $host): ?bool
    {
        $escapedUser = $this->escapeSql($user);
        $escapedHost = $this->escapeSql($host);
        $check = $this->execute_sql(
            "SELECT user FROM mysql.user WHERE user = '{$escapedUser}' AND host = '{$escapedHost}'",
            false
        );
        if ($check === false) {
            $check = $this->execute_sql(
                "SELECT user FROM mysql.global_priv WHERE user = '{$escapedUser}' AND host = '{$escapedHost}'",
                false
            );
        }
        if (!$check instanceof \mysqli_result) {
            return null;
        }

        return $this->mysqliNumRows($check) > 0;
    }

    /** Validate settings, prepare the database and commit the site configuration. */
    public function quick_install(): bool
    {
        // Refuse to run the installer as root from the CLI. The Installer
        // does substantial filesystem writes (site directory copy, key
        // material, generated config) and root-owned outputs would brick
        // the web server later. CLI entry points are InstallerAuto.php
        // (this repo) and auto_configure.php (openemr-devops); the web
        // setup.php is also a caller but RootCliGuard short-circuits for
        // non-CLI SAPI so web installs are unaffected. Skipped under
        // PHPUnit so InstallerTest can construct/exercise the class.
        if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
            RootCliGuard::assertNotRoot();
        }

        // Validation of OpenEMR user settings
        //   (applicable if not cloning from another database)
        if (empty($this->clone_database)) {
            $this->logger->debug('Validating installation parameters');
            if (
                ! $this->login_is_valid() || ! $this->iuser_is_valid()
                || ! $this->user_password_is_valid() || ! $this->igroup_is_valid()
            ) {
                return false;
            }
        }

        if (! $this->password_is_valid() || ! $this->validate_site_source()) {
            return false;
        }

        if (! $this->no_root_db_access) {
            // Connect to mysql via root user
            $this->logger->debug('Connecting to database as root');
            if (! $this->root_database_connection()) {
                return false;
            }

            // Create the dumpfile
            //   (applicable if cloning from another database)
            if (! empty($this->clone_database)) {
                $this->logger->debug('Creating database dumpfiles for cloning');
                if (! $this->create_dumpfiles()) {
                    return false;
                }
            }

            // Create the site directory
            //   (applicable if mirroring another local site)
            if (! empty($this->source_site_id)) {
                $this->logger->debug('Creating site directory from {source}', ['source' => $this->source_site_id]);
                if (! $this->create_site_directory()) {
                    return false;
                }
            }

            $this->disconnect();
            // Using @ in below call to hide the php warning in cases where the
            //  below connection does not work, which is expected behavior.
            // Using try in below call to catch the mysqli exception when the
            //  below connection does not work, which is expected behavior (needed to
            //  add this try/catch clause for PHP 8.1).
            try {
                $checkUserDatabaseConnection = @$this->user_database_connection();
            } catch (\Throwable) {
                $checkUserDatabaseConnection = false;
            }
            if (! $checkUserDatabaseConnection) {
                // Re-connect to mysql via root user
                if (! $this->root_database_connection()) {
                    return false;
                }

                // Create the mysql database
                $this->logger->debug('Creating database {dbname}', ['dbname' => $this->dbname]);
                if (! $this->create_database()) {
                    return false;
                }

                // Create the mysql user
                $this->logger->debug('Creating database user {login}', ['login' => $this->login]);
                if (! $this->create_database_user()) {
                    return false;
                }

                // Grant user privileges to the mysql database
                $this->logger->debug('Granting database privileges');
                if (! $this->grant_privileges()) {
                    return false;
                }
            }

            $this->disconnect();
        }

        // Connect to mysql via created user
        $this->logger->debug('Connecting to database as {login}', ['login' => $this->login]);
        if (! $this->user_database_connection()) {
            return false;
        }

        // Build the database
        $this->logger->debug('Loading database schema (this may take a while)');
        if (! $this->load_dumpfiles()) {
            return false;
        }

        // Write the sql configuration file with $config = 0 (install
        // not yet committed). install_gacl() instantiates GaclApi,
        // whose constructor reads sqlconf.php to open its own DB
        // connection, so the file must exist before the seeding block.
        // When source_site_id is set the copied sqlconf.php from the
        // source site already has $config = 1 baked in — this call
        // overwrites that marker to 0 so a kubelet-killed restart
        // doesn't see the source's "committed" state and skip install.
        // A second call at the end of this method flips $config to 1
        // once every seeding step has committed.
        $this->logger->debug('Writing configuration file (uncommitted)');
        if (! $this->write_configuration_file(configured: false)) {
            return false;
        }

        // The application connection cannot create a user. Root can.
        // A failure here leaves the application account appending.
        if (!$this->installAuditAccount()) {
            $this->logger->warning('Unable to configure the dedicated audit database account; the application account will continue appending audit rows.');
        }

        // Load the version information, globals settings,
        // initial user, and set up gacl access controls.
        // (applicable if not cloning from another database)
        if (empty($this->clone_database)) {
            $this->logger->debug('Adding version info');
            if (! $this->add_version_info()) {
                return false;
            }

            $this->logger->debug('Inserting global settings');
            if (! $this->insert_globals()) {
                return false;
            }

            if (is_array($this->custom_globals) && ! $this->upsertCustomGlobals($this->custom_globals)) {
                return false;
            }

            $this->logger->debug('Creating initial user {iuser}', ['iuser' => $this->iuser]);
            if (! $this->add_initial_user()) {
                return false;
            }

            $this->logger->debug('Installing access controls');
            if (! $this->install_gacl()) {
                return false;
            }

            $this->logger->debug('Installing additional users');
            if (! $this->install_additional_users()) {
                return false;
            }

            $this->logger->debug('Configuring care coordination');
            if (! $this->on_care_coordination()) {
                return false;
            }
        }

        // Second phase of the config-file write: flip $config to 1 to
        // signal that install has fully committed. Every entrypoint
        // reads this marker to decide whether auto_configure.php needs
        // to run. A container killed between the uncommitted write above
        // and this commit (e.g. a Kubernetes startup-probe timeout while
        // quick_install is still executing) restarts with $config = 0;
        // the entrypoint re-runs the install cleanly, and
        // load_dumpfiles() drops+recreates every table rather than
        // compounding on a half-seeded database. Previously sqlconf.php
        // was written with $config = 1 right after load_dumpfiles(), so
        // a crash between there and install_gacl() left the file
        // advertising "configured" while gacl_groups_aro_map had no
        // admin row — manifesting as a flaky AclMain::aclCheckCore()
        // failure in Kubernetes CI.
        $this->logger->debug('Committing configuration file ($config = 1)');
        return $this->write_configuration_file(configured: true);
    }

    /**
     * Validate and escape database name.
     *
     * Ensures database name contains only safe characters.
     *
     * @param string $name Database name to validate
     * @return string Validated database name
     * @throws void Dies if invalid characters found
     */
    protected function escapeDatabaseName(string $name): string
    {
        if (preg_match('/[^A-Za-z0-9_-]/', $name)) {
            $this->die("Illegal character(s) in database name");
        }
        return $name;
    }

    /**
     * Validate and escape collation name.
     *
     * Ensures collation name contains only safe characters.
     *
     * @param string $name Collation name to validate
     * @return string Validated collation name
     * @throws void Dies if invalid characters found
     */
    protected function escapeCollateName(string $name): string
    {
        if (preg_match('/[^A-Za-z0-9_-]/', $name)) {
            $this->die("Illegal character(s) in collation name");
        }
        return $name;
    }

    /**
     * Execute SQL query with error handling.
     *
     * Executes a SQL query against the database connection,
     * with optional error reporting and logging.
     *
     * @param string $sql SQL query to execute
     * @param bool $showError Whether to log/display errors
     * @return mysqli_result|bool Query result or false on error
     */
    protected function execute_sql(string $sql, bool $showError = true): mysqli_result|bool
    {
        $this->error_message = '';
        if (! $this->dbh) {
            $this->user_database_connection();
        }

        try {
            $results = $this->mysqliQuery($this->dbh, $sql);
            if ($results) {
                return $results;
            }

            if ($showError) {
                $error_mes = $this->mysqliError($this->dbh);
                $this->error_message = "unable to execute SQL: '$sql' due to: " . $error_mes;
                $this->logger->error("ERROR IN OPENEMR INSTALL: Unable to execute SQL: {sql} due to: {error}", ['sql' => $sql, 'error' => $error_mes]);
            }
            return false;
        // this exception only occurs if MYSQLI_REPORT_STRICT is enabled (see https://www.php.net/manual/en/mysqli.query.php)
        } catch (\mysqli_sql_exception $exception) {
            if ($showError) {
                $this->error_message = "unable to execute SQL: '$sql' due to: " . $exception->getMessage();
                $this->logger->error("ERROR IN OPENEMR INSTALL: Unable to execute SQL: {sql} due to: {message}", ['sql' => $sql, 'message' => $exception->getMessage(), 'exception' => $exception]);
            }
            return false;
        }
    }

    protected function connect_to_database(string $server, string $user, string $password, int|string $port, string $dbname = ''): mysqli|false
    {
        $siteDir = __DIR__ . "/../../sites/" . $this->site;
        $ssl = DatabaseConnectionOptions::inferSslPaths($siteDir);

        $options = new DatabaseConnectionOptions(
            dbname: $dbname,
            user: $user,
            password: $password,
            host: $server,
            port: (int) $port !== 0 ? (int) $port : 3306,
            sslCaPath: $ssl['ca'] ?? null,
            sslClientCert: $ssl['clientCert'] ?? null,
        );

        try {
            return DatabaseConnectionFactory::createMysqli($options, persistent: false);
        } catch (RuntimeException $e) {
            $this->error_message = "unable to connect to sql server because of mysql error: " . $e->getMessage();
            return false;
        }
    }

    /**
     * Disable strict SQL mode for installation.
     *
     * Turns off MySQL strict mode to allow legacy SQL patterns
     * during installation.
     *
     * @return mysqli_result|bool Result of SQL execution
     */
    protected function set_sql_strict()
    {
        // Turn off STRICT SQL
        return $this->execute_sql("SET sql_mode = ''");
    }

    /**
     * Set database character encoding to UTF8MB4.
     *
     * Configures the connection to use UTF8MB4 character set
     * for proper Unicode support.
     *
     * @return mysqli_result|bool Result of SQL execution
     */
    protected function set_collation()
    {
        return $this->execute_sql("SET NAMES 'utf8mb4'");
    }

   /**
    * Initialize $this->dumpfiles, an array of the dumpfiles that will
    * be loaded into the database, including the correct translation
    * dumpfile.
    * The keys are the paths of the dumpfiles, and the values are the titles
    */
    protected function initialize_dumpfile_list(): array
    {
        if ($this->clone_database) {
            $this->dumpfiles = [ $this->get_backup_filename() => 'clone database' ];
        } else {
            $dumpfiles = [ $this->main_sql => 'Main' ];
            if (! empty($this->development_translations)) {
                // Use the online development translation set
                $dumpfiles[ $this->devel_translation_sql ] = "Online Development Language Translations (utf8)";
            } else {
                // Use the local translation set
                $dumpfiles[ $this->translation_sql ] = "Language Translation (utf8)";
            }

            if ($this->ippf_specific) {
                $dumpfiles[ $this->ippf_sql ] = "IPPF Layout";
            }

            // Load CVX codes if present
            if ($this->fileExists($this->cvx)) {
                $dumpfiles[ $this->cvx ] = "CVX Immunization Codes";
            }

            $this->dumpfiles = $dumpfiles;
        }

        return $this->dumpfiles;
    }

    /**
     * Publish only complete sites. A retry treats an existing destination as ready.
     */
    protected function recurse_copy(string $src, string $dst): bool
    {
        $staging = dirname($dst) . '/.site-copy-' . bin2hex(random_bytes(12));
        if (!@mkdir($staging)) {
            $this->error_message = "unable to create temporary directory for '$dst'";
            return false;
        }

        $published = false;
        try {
            if (!$this->copySiteContents($src, $staging)) {
                return false;
            }
            if (file_exists($dst) || !@rename($staging, $dst)) {
                $this->error_message = "unable to publish site directory: '$dst'";
                return false;
            }
            $published = true;
            return true;
        } finally {
            if (!$published) {
                try {
                    (new Filesystem())->remove($staging);
                } catch (IOExceptionInterface $e) {
                    $this->error_message .= ' ' . $e->getMessage();
                }
            }
        }
    }

    private function copySiteContents(string $src, string $dst): bool
    {
        $dir = @opendir($src);
        if ($dir === false) {
            $this->error_message = "unable to open directory: '$src'";
            return false;
        }

        try {
            while (($file = readdir($dir)) !== false) {
                if (in_array($file, ['.', '..', 'audit-db.php', 'audit-db.json'], true)) {
                    continue;
                }
                $source = $src . '/' . $file;
                $target = $dst . '/' . $file;
                if (is_dir($source)) {
                    if (!@mkdir($target)) {
                        $this->error_message = "unable to create directory: '$target'";
                        return false;
                    }
                    if (!$this->copySiteContents($source, $target)) {
                        return false;
                    }
                } elseif (!@copy($source, $target)) {
                    $this->error_message = "unable to copy file: '$source'";
                    return false;
                }
            }
        } finally {
            closedir($dir);
        }

        return true;
    }

    /**
     * Dump a site's database to a temporary file.
     *
     * @param string $source_site_id the site_id of the site to dump
     * @return string filename of the backup
     */
    protected function dumpSourceDatabase(): string
    {
        global $OE_SITES_BASE;
        $source_site_id = $this->source_site_id;

        include("$OE_SITES_BASE/$source_site_id/sqlconf.php");

        /**
         * sqlconf.php sets these.
         *
         * @var string $login
         * @var string $host
         * @var string $pass
         * @var string $dbase
         */
        if (empty($config)) {
            $this->die("Source site $source_site_id has not been set up!");
        }

        $backup_file = $this->get_backup_filename();
        $cmd = "mysqldump -u " . escapeshellarg($login) .
        " -h " . $host .
        " -p" . escapeshellarg($pass) .
        " --hex-blob --opt --skip-extended-insert --quote-names -r $backup_file " .
        escapeshellarg($dbase);

        $tmp1 = [];
        $tmp0 = exec($cmd, $tmp1, $tmp2);
        if ($tmp2) {
            $this->die("Error $tmp2 running \"$cmd\": $tmp0 " . implode(' ', $tmp1));
        }

        return $backup_file;
    }

    /**
     * @return string filename of the source backup database for cloning
     */
    protected function get_backup_filename(): string
    {
        return stristr(PHP_OS, 'WIN') ? 'C:/windows/temp/setup_dump.sql' : '/tmp/setup_dump.sql';
    }

    /**
     * Get the currently selected theme.
     *
     * @return string Current theme name from globals table
     */
    public function getCurrentTheme()
    {
        $current_theme = $this->execute_sql("SELECT gl_value FROM globals WHERE gl_name LIKE '%css_header%'");
        $current_theme = $this->mysqliFetchArray($current_theme);
        return $current_theme[0];
    }

    /**
     * Set the current theme in the database.
     *
     * Updates the globals table with the selected theme.
     * For cloned sites, uses current theme if no new theme specified.
     *
     * @return mysqli_result|bool Result of the update operation
     */
    public function setCurrentTheme()
    {
        $current_theme = $this->getCurrentTheme();
        // for cloned sites since they're not asked about a new theme
        if (!$this->new_theme) {
            $this->new_theme = $current_theme;
        }
        return $this->execute_sql("UPDATE globals SET gl_value='" . $this->escapeSql($this->new_theme) . "' WHERE gl_name LIKE '%css_header%'");
    }

    /**
     * Get list of available themes.
     *
     * Scans the themes directory and returns available theme files.
     *
     * @return array List of theme file names
     */
    public function listThemes(): array
    {
        $themes_img_dir = "public/images/stylesheets/";
        return array_values(array_filter($this->scanDir($themes_img_dir), fn(mixed $item): bool => is_string($item) && !str_starts_with($item, '.')));
    }

    protected function extractFileName(string $theme_file_name = ''): array
    {
        $under_score = strpos($theme_file_name, '_') + 1;
        $dot = strpos($theme_file_name, '.');
        $theme_value = substr($theme_file_name, $under_score, ($dot - $under_score));
        $theme_title = ucwords(str_replace("_", " ", $theme_value));
        return ['theme_value' => $theme_value, 'theme_title' => $theme_title];
    }

    /**
     * Display HTML divs for theme selection interface.
     *
     * Generates radio button interface with theme preview images
     * for the installation theme selection step.
     */
    public function displayThemesDivs(): void
    {
        $themes_number = count($this->listThemes());
        for ($i = 0; $i < $themes_number; $i++) {
            $id = $i + 1;
            $arr_theme_name = $this->listThemes();
            $theme_file_name = $arr_theme_name[$i];
            $arr_extracted_file_name = $this->extractFileName($theme_file_name);
            $theme_value = $arr_extracted_file_name['theme_value'];
            $theme_title = $arr_extracted_file_name['theme_title'];
            $img_path = "public/images/stylesheets/";
            $theme_file_path = $img_path . $theme_file_name;
            $div_start = "                      <div class='row'>";
            $div_end = "                      </div>";
            $img_div = "                <div class='col-sm-2 checkboxgroup'>
                                            <label for='my_radio_button_id" . attr($id) . "'><img height='160px' src='" . attr($theme_file_path) . "' width='100%'></label>
                                            <p class='m-0'>" . text($theme_title) . "</p><input id='my_radio_button_id" . attr($id) . "' name='stylesheet' type='radio' value='" . attr($theme_value) . "'>
                                        </div>";
            $theme_img_number = $i % 6; // to ensure that last file in array will always generate 5 and will end the row
            switch ($theme_img_number) {
                case 0: // start row
                    echo $div_start . "\r\n";
                    echo $img_div . "\r\n";
                    break;

                case 1:
                case 2:
                case 3:
                case 4:
                    echo $img_div . "\r\n";
                    break;

                case 5:// end row
                    echo $img_div . "\r\n";
                    echo $div_end . "\r\n";
                    echo "<br />" . "\r\n";
                    break;

                default:
                    echo $div_start . "\r\n";
                    echo "<h5>Sorry no stylesheet images in directory</h5>";
                    echo $div_end . "\r\n";
                    break;
            }
        }
    }

    /**
     * Display the currently selected theme information.
     *
     * Shows theme preview and details for the currently active theme.
     */
    public function displaySelectedThemeDiv(): void
    {
        $theme_file_name = $this->getCurrentTheme();
        $arr_extracted_file_name = $this->extractFileName($theme_file_name);
        $theme_value = $arr_extracted_file_name['theme_value'];
        $theme_title = $arr_extracted_file_name['theme_title'];
        $img_path = "public/images/stylesheets/";
        $theme_file_path = $img_path . "style_" . $theme_value . ".png";

        $display_selected_theme_div = <<<DSTD
                        <div class="row">
                            <div class="col-sm-12">
                                <h4>Current Theme:</h4>
                                <div class="col-sm-4 offset-sm-4 checkboxgroup">
                                    <label for="nothing"><img  id="current_theme" src="{$theme_file_path}" width="100%"></label>
                                    <p id="current_theme_title"style="margin:0">{$theme_title}</p>
                                </div>
                            </div>
                        </div>
                        <br />
DSTD;
        echo $display_selected_theme_div . "\r\n";
    }

    /**
     * Display the newly selected theme information.
     *
     * Shows preview of the theme that will be applied after installation.
     * For cloned sites, defaults to current theme if no new theme selected.
     */
    public function displayNewThemeDiv(): void
    {
        // cloned sites don't get a chance to set a new theme
        if (!$this->new_theme) {
            $this->new_theme = $this->getCurrentTheme();
        }
        $theme_file_name = $this->new_theme;
        $arr_extracted_file_name = $this->extractFileName($theme_file_name);
        $theme_value = $arr_extracted_file_name['theme_value'];
        $theme_title = $arr_extracted_file_name['theme_title'];
        $img_path = "public/images/stylesheets/";
        $theme_file_path = $img_path . "style_" . $theme_value . ".png";

        $display_selected_theme_div = <<<DSTD
                        <div class="row">
                            <div class="col-sm-12">
                                <div class="col-sm-4 offset-sm-4 checkboxgroup">
                                    <label for="nothing"><img  id="current_theme" src="{$theme_file_path}" width="75%"></label>
                                    <p id="current_theme_title"style="margin:0">{$theme_title}</p>
                                </div>
                            </div>
                        </div>
                        <br />
DSTD;
        echo $display_selected_theme_div . "\r\n";
    }

    /**
     * Display the installation help modal dialog.
     *
     * Generates HTML and JavaScript for a modal popup that shows
     * installation help documentation in an iframe.
     */
    public function setupHelpModal(): void
    {
        $setup_help_modal = <<<SETHLP
    <div class="row">
            <div class="modal fade" id="myModal" tabindex="-1" role="dialog" aria-labelledby="myModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                    <div class="modal-content  oe-modal-content" style="height:700px">
                        <div class="modal-header clearfix">
                            <button type="button" class="close" data-dismiss="modal" aria-label=Close>
                            <span aria-hidden="true" style="color:var(--black); font-size:1.5em;">×</span></button>
                        </div>
                        <div class="modal-body" style="height:80%;">
                            <iframe src="" id="targetiframe" style="height:100%; width:100%; overflow-x: hidden; border:none"
                            allowtransparency="true"></iframe>
                        </div>
                        <div class="modal-footer" style="margin-top:0px;">
                           <button class="btn btn-link btn-cancel oe-pull-away" data-dismiss="modal" type="button">Close</button>
                           <!--<button class="btn btn-secondary btn-print oe-pull-away" data-dismiss="modal" id="print-help-href" type="button">Print</button>-->
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <script>
            $(function () {
                $('#help-href').click (function(){
                    document.getElementById('targetiframe').src = "Documentation/help_files/openemr_installation_help.php";
                })
            });
            $(function () {
                $('#print-help-href').click (function(){
                    $("#targetiframe").get(0).contentWindow.print();
                })
            });
            // Jquery draggable
            $(".modal-dialog").addClass('drag-action');
            $(".modal-content").addClass('resize-action');
        </script>
SETHLP;
        echo $setup_help_modal  . "\r\n";
    }

    /**
     * Wrapper for feof to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @param resource $stream
     */
    protected function atEndOfFile($stream): bool
    {
        return feof($stream);
    }

    /**
     * Wrapper for fclose to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @param resource $stream
     */
    protected function closeFile($stream): bool
    {
        return fclose($stream);
    }

    /**
     * Create a new Totp instance.
     *
     * @codeCoverageIgnore
     *
     * @param string $secret The TOTP secret
     * @param string $user The username
     */
    protected function createTotpInstance(string $secret, string $user): Totp
    {
        return new Totp($secret, $user);
    }

    /**
     * Check if OpenEMR CryptoGen class exists.
     *
     * @codeCoverageIgnore
     */
    protected function cryptoGenClassExists(): bool
    {
        return class_exists(\OpenEMR\Common\Crypto\CryptoGen::class);
    }

    /**
     * Wrapper for die() to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function die(string $message): never
    {
        error_log($message);
        die($message);
    }

    /**
     * Close the mysqli connection.
     *
     * @codeCoverageIgnore
     */
    public function disconnect(): true
    {
        return mysqli_close($this->dbh);
    }

    /**
     * Encrypt TOTP secret using CryptoGen.
     *
     * @codeCoverageIgnore
     *
     * @param string $secret The TOTP secret to encrypt
     * @param string $hash The password hash to use for encryption
     * @return string Encrypted secret
     */
    protected function encryptTotpSecret(string $secret, string $hash): string
    {
        $passwordCrypto = new PasswordBasedCrypto(KeyVersion::CURRENT);
        return $passwordCrypto->encrypt($secret, $hash);
    }

    /**
     * Escape SQL strings to prevent injection attacks.
     *
     * @codeCoverageIgnore
     *
     * @param string $sql SQL string to escape
     * @return string Escaped SQL string
     */
    protected function escapeSql(string $sql): string
    {
        return mysqli_real_escape_string($this->dbh, $sql);
    }

    /**
     * Wrapper for file_exists to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function fileExists(string $fileName): bool
    {
        return file_exists($fileName);
    }

    /**
     * Wrapper for fgets to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @param resource $stream
     */
    protected function getLine($stream): string|false
    {
        return fgets($stream);
    }

    /**
     * Wrapper for glob to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function globPattern(string $pattern, int $flags = 0): array|false
    {
        return glob($pattern, $flags);
    }

    /**
     * Wrapper for mysqli_errno to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliErrno(mysqli $mysql): int
    {
        return mysqli_errno($mysql);
    }

    /**
     * Wrapper for mysqli_error to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliError(mysqli $mysql): string
    {
        return mysqli_error($mysql);
    }

    /**
     * Wrapper for mysqli_fetch_array to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliFetchArray(mysqli_result $result, int $mode = MYSQLI_BOTH): array|null|false
    {
        return mysqli_fetch_array($result, $mode);
    }

    /**
     * Wrapper for mysqli_connect to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliNumRows(mysqli_result $result): int
    {
        return mysqli_num_rows($result);
    }

    /**
     * Wrapper for mysqli_query to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliQuery(mysqli $mysql, string $query): mysqli_result|bool
    {
        return mysqli_query($mysql, $query);
    }

    /**
     * Wrapper for mysqli_connect to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function mysqliSelectDb(mysqli $mysql, string $dbname): bool
    {
        return mysqli_select_db($mysql, $dbname);
    }

    /**
     * Create a new instance of the GaclApi class.
     *
     * @codeCoverageIgnore
     *
     * @return GaclApi New instance of GaclApi
     */
    protected function newGaclApi(): GaclApi
    {
        return new GaclApi();
    }

    /**
     * Wrapper for fopen to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @return resource|false
     */
    protected function openFile(string $filename, string $mode)
    {
        return fopen($filename, $mode);
    }

    /**
     * Wrapper for scandir to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @return array|false
     */
    protected function scanDir(string $directory)
    {
        return scandir($directory);
    }

    /**
     * Check if Totp class exists.
     *
     * @codeCoverageIgnore
     */
    protected function totpClassExists(): bool
    {
        return class_exists(Totp::class);
    }

    /**
     * Wrapper for touch to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function touchFile(string $filename, ?int $mtime = null, ?int $atime = null): bool
    {
        return touch($filename, $mtime, $atime);
    }

    /**
     * Wrapper for unlink to facilitate unit testing.
     *
     * @codeCoverageIgnore
     */
    protected function unlinkFile(string $filename): bool
    {
        return unlink($filename);
    }

    /**
     * Wrapper for fwrite to facilitate unit testing.
     *
     * @codeCoverageIgnore
     *
     * @param resource $stream
     */
    protected function writeToFile($stream, string $data, ?int $length = null): int|false
    {
        return $length !== null ? fwrite($stream, $data, $length) : fwrite($stream, $data);
    }

    // InstallerInterface implementation

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function install(array $params): bool
    {
        $this->initializeParams($params);
        return $this->quick_install();
    }

    public function getErrorMessage(): string
    {
        return $this->error_message;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Installer::class, 'Installer');
