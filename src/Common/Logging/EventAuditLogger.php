<?php

/**
 * Class to log audited events - must be high performance
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Kyle Wiering <kyle@softwareadvice.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Kyle Wiering <kyle@softwareadvice.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Logging;

use Composer\Pcre\Preg;
use OpenEMR\BC\{
    DatabaseConnectionFactory,
    DatabaseConnectionOptions,
    ServiceContainer,
};
use OpenEMR\Common\Auth\AuthEvent;
use OpenEMR\Common\Logging\Audit\AuditRequestLabel;
use OpenEMR\Common\Logging\Audit\SelectRequestSummary;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\Traits\SingletonTrait;
use Doctrine\DBAL\Exception as DbalException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * @phpstan-import-type ApiData from Audit\Event
 */
class EventAuditLogger implements AuditLoggerInterface
{
    use SingletonTrait;

    /**
     * Resolve the site directory for the audit connection, falling back to
     * OPENEMR_SITE / default when OE_SITE_DIR is unset (e.g. CLI).
     */
    public static function resolveSiteDir(
        OEGlobalsBag $bag,
        ?string $envSite = null,
    ): string {
        $siteDir = $bag->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            return $siteDir;
        }

        $sitesRoot = dirname(__DIR__, 3) . '/sites/';
        $candidate = $envSite;
        if ($candidate === null) {
            $fromEnv = array_key_exists('OPENEMR_SITE', $_ENV)
                ? $_ENV['OPENEMR_SITE']
                : getenv('OPENEMR_SITE');
            $candidate = is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : null;
        } elseif ($candidate === '') {
            $candidate = null;
        }

        $siteId = 'default';
        if (!in_array($candidate, [null, '.', '..'], true)) {
            if (!Preg::isMatch('/[^A-Za-z0-9_.-]/', $candidate)) {
                $siteId = $candidate;
            }
        }

        return $sitesRoot . $siteId;
    }


    /**
     * Load audit settings for a CLI entry point that did not load site globals.
     * Missing rows use the same defaults as library/globals.inc.php.
     * SELECT logging stays off unless the site enabled it.
     */
    private static function loadAuditGlobalsFromSite(OEGlobalsBag $bag, \Doctrine\DBAL\Connection $auditConn): void
    {
        $defaults = [
            'enable_auditlog' => '1',
            'audit_events_patient-record' => '1',
            'audit_events_scheduling' => '1',
            'audit_events_order' => '1',
            'audit_events_lab-order' => '0',
            'audit_events_lab-results' => '1',
            'audit_events_security-administration' => '1',
            'audit_events_other' => '1',
            'audit_events_query' => '0',
            'audit_events_query_mode' => 'request',
            'audit_events_http-request' => '1',
            'gbl_force_log_breakglass' => '1',
            'enable_atna_audit' => '0',
            'atna_audit_host' => '',
            'atna_audit_port' => '6514',
            'atna_audit_localcert' => '',
            'atna_audit_cacert' => '',
        ];
        $stored = [];
        try {
            $rows = $auditConn->fetchAllAssociative(
                'SELECT gl_name, gl_value FROM globals WHERE gl_index = 0 AND gl_name IN ('
                . implode(',', array_fill(0, count($defaults), '?'))
                . ')',
                array_keys($defaults),
            );
            foreach ($rows as $row) {
                $name = $row['gl_name'] ?? null;
                $value = $row['gl_value'] ?? null;
                if (is_string($name) && ($value === null || is_string($value))) {
                    $stored[$name] = $value ?? '';
                }
            }
        } catch (DbalException $e) {
            // A failed read must not cache auditing as disabled for this process.
            ServiceContainer::getLogger()->error('Unable to load site audit settings for the CLI logger', [
                'exception' => $e,
            ]);
            throw $e;
        }
        foreach ($defaults as $name => $default) {
            if (!$bag->has($name)) {
                $bag->set($name, $stored[$name] ?? $default);
            }
        }
    }

    protected static function createInstance(): static
    {
        $bag = OEGlobalsBag::getInstance();

        $site = self::resolveSiteDir($bag);
        $opts = DatabaseConnectionOptions::forSite($site);
        // IMPORTANT: this connection must be separate from the main application
        // connection. See notes in LogTablesSink and BreakglassChecker.
        $auditConn = DatabaseConnectionFactory::createDbal($opts, false);

        // The experimental CLI container does not load site globals. Read the
        // selected site's audit settings before the singleton captures them.
        if (!$bag->has('enable_auditlog')) {
            self::loadAuditGlobalsFromSite($bag, $auditConn);
        }

        $sinks = [];
        $logTablesSink = new Audit\LogTablesSink(conn: $auditConn);

        $forwarder = null;
        $enableAtna = $bag->getBoolean('enable_atna_audit');
        if ($enableAtna) {
            $writer = new Audit\Atna\TcpWriter(
                host: $bag->getString('atna_audit_host'),
                port: $bag->getInt('atna_audit_port'),
                localCert: $bag->getString('atna_audit_localcert'),
                caCert: $bag->getString('atna_audit_cacert'),
            );
            $forwarder = new Audit\AtnaSink(
                clock: ServiceContainer::getClock(),
                writer: $writer,
                host: $bag->getString('atna_audit_host'),
                serverName: $_SERVER['SERVER_NAME'] ?? '',
                serverAddress: $_SERVER['SERVER_ADDR'] ?? '',
            );
        }

        $enabledEventCategories = array_filter([
            $bag->getBoolean('audit_events_patient-record') ? EventCategory::PatientRecord : null,
            $bag->getBoolean('audit_events_scheduling') ? EventCategory::Scheduling : null,
            $bag->getBoolean('audit_events_order') ? EventCategory::Order : null,
            $bag->getBoolean('audit_events_lab-order') ? EventCategory::LabOrder : null,
            $bag->getBoolean('audit_events_lab-results') ? EventCategory::LabResult : null,
            $bag->getBoolean('audit_events_security-administration') ? EventCategory::SecurityAdministration : null,
            $bag->getBoolean('audit_events_other') ? EventCategory::Other : null,
        ]);
        $auditConfig = new AuditConfig(
            enabled: $bag->getBoolean('enable_auditlog'),
            forceBreakglass: $bag->getBoolean('gbl_force_log_breakglass'),
            queryEvents: $bag->getBoolean('audit_events_query'),
            httpRequestEvents: $bag->getBoolean('audit_events_http-request'),
            enabledEventTypes: array_values($enabledEventCategories),
            queryDetail: AuditQueryDetail::fromGlobal($bag->getString('audit_events_query_mode', 'request')),
        );

        return new self(
            sink: $logTablesSink,
            session: SessionWrapperFactory::getInstance()->getActiveSession(),
            config: $auditConfig,
            breakglassChecker: new BreakglassChecker($auditConn),
            clock: ServiceContainer::getClock(),
            failureLogger: ServiceContainer::getLogger(),
            forwarder: $forwarder,
        );
    }


    /** @var array<string, SelectRequestSummary> Keyed by 'p:' . $patientId or 'none', in first-read order */
    private array $pendingSelects = [];

    private bool $queryFlushArmed = false;

    private bool $writingSummary = false;

    /** @var list<Audit\Event> */
    private array $unforwarded = [];

    private bool $forwarding = false;

    public function __construct(
        private readonly Audit\SinkInterface $sink,
        private readonly SessionInterface $session,
        private readonly AuditConfig $config,
        private readonly BreakglassCheckerInterface $breakglassChecker,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $failureLogger = null,
        private readonly ?Audit\SinkInterface $forwarder = null,
    ) {
    }

    /** @var ?positive-int */
    private ?int $requestPatientId = null;

    /**
     * Attribute this request's patient-record SQL events to $pid instead of
     * the session's open chart. Entry points that act on a patient other than
     * the open chart call this once they have authorized that patient. Writing
     * the pid into the session instead would switch the user's open chart.
     * Null falls back to the session.
     *
     * @throws \InvalidArgumentException when $pid is not positive
     */
    public function setRequestPatientId(?int $pid): void
    {
        if ($pid !== null && $pid < 1) {
            throw new \InvalidArgumentException('Patient id must be positive');
        }
        if ($pid === $this->requestPatientId) {
            return;
        }
        $this->requestPatientId = $pid;
    }

    /**
     * Determines whether a SQL event should be logged based on config settings
     * and breakglass overrides.
     */
    private function shouldLogSqlEvent(string $user, string $querytype, EventCategory $category): bool
    {
        // Selects from uncategorized tables are never logged
        if ($querytype === 'select' && $category === EventCategory::Other) {
            return false;
        }

        // Breakglass override: log everything for emergency access users,
        // except uncategorized reads above (this has been preserved across
        // refactors, not entirely clear if this was the originally intended
        // behavior)
        if ($this->config->forceBreakglass && $this->breakglassChecker->isBreakglassUser($user)) {
            return true;
        }

        // Normal path: all config flags must be satisfied
        return $this->config->enabled
            && ($querytype !== 'select' || $this->config->queryEvents)
            && $this->config->isEventCategoryEnabled($category);
    }

    /**
     * Matches transaction control statements, which are never auditable: they
     * name no table, touch no patient data, and carry no bound parameters.
     *
     * Both database layers route these through auditSQLEvent(). ADODB's
     * BeginTrans()/CommitTrans()/RollbackTrans() run BEGIN/COMMIT/ROLLBACK
     * through the audited ADODB_mysqli_log::Execute() wrapper, and the DBAL
     * logging middleware synthesizes START TRANSACTION/COMMIT/ROLLBACK for the
     * driver-level calls plus SAVEPOINT statements for nested transactions.
     */
    private const TRANSACTION_CONTROL_PATTERN = '/^(?:'
        . 'BEGIN\b'
        . '|START\s+TRANSACTION\b'
        . '|COMMIT\b'
        . '|ROLLBACK\b'
        . '|SAVEPOINT\b'
        . '|RELEASE\s+SAVEPOINT\b'
        . '|SET\s+AUTOCOMMIT\s*='
        . ')/i';

    /**
     * @var array<string, EventCategory>
     */
    private const LOG_TABLES = [
        "billing" => EventCategory::PatientRecord,
        "claims" => EventCategory::PatientRecord,
        "employer_data" => EventCategory::PatientRecord,
        "forms" => EventCategory::PatientRecord,
        "form_encounter" => EventCategory::PatientRecord,
        "form_dictation" => EventCategory::PatientRecord,
        "form_misc_billing_options" => EventCategory::PatientRecord,
        "form_reviewofs" => EventCategory::PatientRecord,
        "form_ros" => EventCategory::PatientRecord,
        "form_soap" => EventCategory::PatientRecord,
        "form_vitals" => EventCategory::PatientRecord,
        "history_data" => EventCategory::PatientRecord,
        "immunizations" => EventCategory::PatientRecord,
        "insurance_data" => EventCategory::PatientRecord,
        "issue_encounter" => EventCategory::PatientRecord,
        "lists" => EventCategory::PatientRecord,
        "patient_data" => EventCategory::PatientRecord,
        "payments" => EventCategory::PatientRecord,
        "pnotes" => EventCategory::PatientRecord,
        "onotes" => EventCategory::PatientRecord,
        "prescriptions" => EventCategory::Order,
        "transactions" => EventCategory::PatientRecord,
        "amendments" => EventCategory::PatientRecord,
        "amendments_history" => EventCategory::PatientRecord,
        "facility" => EventCategory::SecurityAdministration,
        "pharmacies" => EventCategory::SecurityAdministration,
        "addresses" => EventCategory::SecurityAdministration,
        "phone_numbers" => EventCategory::SecurityAdministration,
        "x12_partners" => EventCategory::SecurityAdministration,
        "insurance_companies" => EventCategory::SecurityAdministration,
        "codes" => EventCategory::SecurityAdministration,
        "registry" => EventCategory::SecurityAdministration,
        "users" => EventCategory::SecurityAdministration,
        "groups" => EventCategory::SecurityAdministration,
        "openemr_postcalendar_events" => EventCategory::Scheduling,
        "openemr_postcalendar_categories" => EventCategory::SecurityAdministration,
        "openemr_postcalendar_limits" => EventCategory::SecurityAdministration,
        "openemr_postcalendar_topics" => EventCategory::SecurityAdministration,
        "gacl_acl" => EventCategory::SecurityAdministration,
        "gacl_acl_sections" => EventCategory::SecurityAdministration,
        "gacl_acl_seq" => EventCategory::SecurityAdministration,
        "gacl_aco" => EventCategory::SecurityAdministration,
        "gacl_aco_map" => EventCategory::SecurityAdministration,
        "gacl_aco_sections" => EventCategory::SecurityAdministration,
        "gacl_aco_sections_seq" => EventCategory::SecurityAdministration,
        "gacl_aco_seq" => EventCategory::SecurityAdministration,
        "gacl_aro" => EventCategory::SecurityAdministration,
        "gacl_aro_groups" => EventCategory::SecurityAdministration,
        "gacl_aro_groups_id_seq" => EventCategory::SecurityAdministration,
        "gacl_aro_groups_map" => EventCategory::SecurityAdministration,
        "gacl_aro_map" => EventCategory::SecurityAdministration,
        "gacl_aro_sections" => EventCategory::SecurityAdministration,
        "gacl_aro_sections_seq" => EventCategory::SecurityAdministration,
        "gacl_aro_seq" => EventCategory::SecurityAdministration,
        "gacl_axo" => EventCategory::SecurityAdministration,
        "gacl_axo_groups" => EventCategory::SecurityAdministration,
        "gacl_axo_groups_map" => EventCategory::SecurityAdministration,
        "gacl_axo_map" => EventCategory::SecurityAdministration,
        "gacl_axo_sections" => EventCategory::SecurityAdministration,
        "gacl_groups_aro_map" => EventCategory::SecurityAdministration,
        "gacl_groups_axo_map" => EventCategory::SecurityAdministration,
        "gacl_phpgacl" => EventCategory::SecurityAdministration,
        "procedure_order" => EventCategory::LabOrder,
        "procedure_order_code" => EventCategory::LabOrder,
        "procedure_report" => EventCategory::LabResult,
        "procedure_result" => EventCategory::LabResult,
    ];

    /**
     * @param string $comments
     * @param ?int $patient_id
     * @param string $log_from
     * @param string $menu_item
     * @param int    $ccda_doc_id
     */
    public function newEvent(
        $event,
        $user,
        $groupname,
        $success,
        $comments = "",
        $patient_id = null,
        $log_from = 'open-emr',
        $menu_item = 'dashboard',
        $ccda_doc_id = 0
    ) {
        $category = $event;
        // Special case delete for lists table
        if ($event == 'delete') {
            $category = $this->eventCategoryFinder($comments, $event, '');
        }

        if ($log_from == 'patient-portal') {
            $sqlMenuItems = "SELECT * FROM patient_portal_menu";

            $resMenuItems = sqlStatement($sqlMenuItems);
            $menuItems = [];
            for ($iter = 0; $rowMenuItem = sqlFetchArray($resMenuItems); $iter++) {
                $menuItems[$rowMenuItem['patient_portal_menu_id']] = $rowMenuItem['menu_name'];
            }

            $menuItemId = array_search($menu_item, $menuItems, true);

            $this->recordLogItem($success, $event, $user, $groupname, $comments, $patient_id, 'Patient Portal', $log_from, $menuItemId, $ccda_doc_id);
        } else {
            $this->recordLogItem($success, $event, $user, $groupname, $comments, $patient_id, $category);
        }
    }

    /**
     * Log a failed authentication event.
     *
     * Collects the client IP internally so callers do not need to repeat the
     * collectIpAddresses() + comment-formatting boilerplate.
     *
     * @param AuthEvent                      $event      The auth event type (e.g. AuthEvent::mfa())
     * @param string|null                    $username   Username, or null when not yet resolved
     * @param string                         $authGroup  Auth group name, or '' when not resolved
     * @param non-empty-string               $reason     Human-readable failure reason
     * @param int|null                       $patientId  Patient ID for portal auth paths; null otherwise
     */
    public function logAuthFailure(
        AuthEvent $event,
        ?string $username,
        string $authGroup,
        string $reason,
        ?int $patientId = null,
    ): void {
        $ip = collectIpAddresses();
        $comments = "failure: " . $ip['ip_string'] . ". " . $reason;
        $this->newEvent($event->value, $username ?? '', $authGroup, 0, $comments, $patientId);
    }

    /******************
     * Get records from the LOG and Extended_Log table
     * using the optional parameters:
     *   date : a specific date  (defaults to today)
     *   user : a specific user  (defaults to none)
     *   cols : gather specific columns  (defaults to date,event,user,groupname,comments)
     *   sortby : sort the results by  (defaults to none)
     * RETURNS:
     *   array of results
     ******************/
    public function getEvents($params)
    {
        // parse the parameters
        $cols = "DISTINCT l.`date`, l.`event`, l.`category`, l.`user`, l.`groupname`, l.`patient_id`, l.`success`, l.`comments`, l.`user_notes`, l.`crt_user`, l.`log_from`, l.`menu_item_id`, l.`ccda_doc_id`, l.`id`,
                 el.`encrypt`, el.`checksum`, el.`checksum_api`, el.`version`, el.`log_id` as `log_id_hash`,
                 al.`log_id` as log_id_api, al.`user_id`, al.`client_id`, oc.`client_name`, al.`patient_id` as patient_id_api, al.`ip_address`, al.`method`, al.`request`, al.`request_url`, al.`request_body`, al.`response`, al.`created_time` ";
        if (isset($params['cols']) && $params['cols'] != "") {
            $cols = $params['cols'];
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $date1 = $params['sdate'] ?? $now;
        if ($date1 === '') {
            $date1 = $now;
        }

        $date2 = $params['edate'] ?? $now;
        if ($date2 === '') {
            $date2 = $now;
        }

        $user = "";
        if (isset($params['user']) && $params['user'] != "") {
            $user = $params['user'];
        }

        // VicarePlus :: For Generating log with patient id.
        $patient = "";
        if (isset($params['patient']) && $params['patient'] != "") {
            $patient = $params['patient'];
        }

        $sortby = "";
        if (isset($params['sortby']) && $params['sortby'] != "") {
            $sortby = $params['sortby'];
        }

        $levent = "";
        if (isset($params['levent']) && $params['levent'] != "") {
            $levent = $params['levent'];
        }

        $tevent = "";
        if (isset($params['tevent']) && $params['tevent'] != "") {
            $tevent = $params['tevent'];
        }

        $direction = 'asc';
        if (isset($params['direction']) && $params['direction'] != "") {
            $direction = $params['direction'];
        }

        $event = "";
        if (isset($params['event']) && $params['event'] != "") {
            $event = $params['event'];
        }

        $apiClientId = "";
        if (is_array($params) && isset($params['client_id']) && is_string($params['client_id'])) {
            $apiClientId = $params['client_id'];
        }

        if ($event != "") {
            if ($sortby == "comments") {
                $sortby = "description";
            }

            if ($sortby == "groupname") {
                $sortby = ""; // VicarePlus :: since there is no groupname in extended_log
            }

            if ($sortby == "success") {
                $sortby = "";   // VicarePlus :: since there is no success field in extended_log
            }

            if ($sortby == "category") {
                $sortby = "";  // VicarePlus :: since there is no category field in extended_log
            }

            $sqlBindArray = [];
            $columns = "DISTINCT date, event, user, recipient,patient_id,description";
            $sql = "SELECT $columns FROM extended_log WHERE date >= ? AND date <= ?";
            array_push($sqlBindArray, $date1, $date2);

            if ($user != "") {
                $sql .= " AND user LIKE ?";
                $sqlBindArray[] = $user;
            }

            if ($patient != "") {
                $sql .= " AND patient_id LIKE ?";
                $sqlBindArray[] = $patient;
            }

            if ($levent != "") {
                $sql .= " AND event LIKE ?";
                $sqlBindArray[] = $levent . "%";
            }

            if ($sortby != "") {
                $sql .= " ORDER BY " . escape_sql_column_name($sortby, ['extended_log']) . " DESC"; // descending order
            }

            $sql .= " LIMIT 5000";
        } else {
            // do the query
            $sqlBindArray = [];
            $sql = "SELECT $cols FROM `log_comment_encrypt` as el " .
                "LEFT OUTER JOIN `log` as l ON el.`log_id` = l.`id` " .
                "LEFT OUTER JOIN `api_log` as al ON el.`log_id` = al.`log_id` " .
                "LEFT OUTER JOIN `oauth_clients` as oc ON al.`client_id` = oc.`client_id` " .
                "WHERE (l.`date` IS NULL OR (l.`date` >= ? AND l.`date` <= ?))";
            array_push($sqlBindArray, $date1, $date2);

            if ($user != "") {
                $sql .= " AND l.`user` LIKE ?";
                $sqlBindArray[] = $user;
            }

            if ($patient != "") {
                $sql .= " AND l.`patient_id` LIKE ?";
                $sqlBindArray[] = $patient;
            }

            if ($levent != "") {
                $sql .= " AND l.`event` LIKE ?";
                $sqlBindArray[] = $levent . "%";
            }

            if ($tevent != "") {
                $sql .= " AND l.`event` LIKE ?";
                $sqlBindArray[] = "%" . $tevent;
            }

            if ($apiClientId != "") {
                // equality, not LIKE: client ids are opaque identifiers selected
                // from the registered-clients dropdown. Also intentionally turns
                // the api_log LEFT JOIN into a match requirement, restricting
                // results to API events from this client.
                $sql .= " AND al.`client_id` = ?";
                $sqlBindArray[] = $apiClientId;
            }

            if ($sortby != "") {
                $sql .= " ORDER BY " . escape_sql_column_name($sortby, ['log']) . "  " . escape_sort_order($direction); // descending order
            } else {
                $sql .= " ORDER BY el.`log_id` DESC";
            }

            $sql .= " LIMIT 5000";
        }

        return sqlStatement($sql, $sqlBindArray);
    }

    /**
     * Add an entry into the audit log table, indicating that an
     * SQL query was performed. $outcome is true if the statement
     * successfully completed.  Determine the event type based on
     * the tables present in the SQL query.
     *
     * @param ?array $binds
     */
    public function auditSQLEvent($statement, $outcome, $binds = null): void
    {
        // Honor the $skipAuditLog opt-out on every path (ADOdb and DBAL).
        // Read through OEGlobalsBag: get() reads $GLOBALS where callers set
        // the flag, and no `global` keyword is needed. See #15422.
        if (OEGlobalsBag::getInstance()->get('skipAuditLog')) {
            return;
        }

        $statement = trim((string) $statement);

        if (preg_match(self::TRANSACTION_CONTROL_PATTERN, $statement) === 1) {
            return;
        }

        if (
            (stripos($statement, "insert into log") !== false)      // avoid infinite loop
            || (stripos($statement, "insert into `log`") !== false) // avoid infinite loop
            || (stripos($statement, "FROM log ") !== false)         // avoid infinite loop
            || (stripos($statement, "FROM `log` ") !== false)       // avoid infinite loop
            || (str_contains($statement, "sequences"))          // Don't log sequences - to avoid the affect due to GenID calls
            || (stripos($statement, "SELECT count(") === 0)         // Skip SELECT count() statements.
        ) {
            return;
        }

        /* Determine the query type (select, update, insert, delete) */
        $querytype = "select";
        $querytypes = ["select", "update", "insert", "delete","replace"];
        foreach ($querytypes as $qtype) {
            if (stripos($statement, $qtype) === 0) {
                $querytype = $qtype;
                break;
            }
        }

        // A write behind a leading comment or a WITH clause matched no verb above.
        $prefixedWrite = $querytype === 'select' && stripos($statement, 'select') !== 0
            ? Audit\PrefixedSqlWrite::find($statement)
            : null;
        if ($prefixedWrite !== null) {
            $querytype = $prefixedWrite->verb;
        }

        $comments = $statement;

        if (is_array($binds) && $binds !== []) {
            // Include the bound variable elements in the logging
            $quoted = array_map(self::quoteBind(...), $binds);
            $comments .= " (" . implode(",", $quoted) . ")";
        }

        /* Determine the audit event based on the database tables */
        $eventCategory = EventCategory::Other;
        $category = "other";
        $matchedTable = '';

        /* When searching for table names, truncate the SQL statement,
         * removing any WHERE, SET, or VALUE clauses.
         */
        $truncated_sql = $prefixedWrite->statement ?? $statement;
        // Only writes this branch newly classifies skip comments when finding clause boundaries.
        // Statements that already start with a verb keep the previous truncation.
        $category_sql = $comments;
        $boundary_sql = $truncated_sql;
        if ($prefixedWrite !== null) {
            $masked_sql = self::maskOrdinaryComments($statement);
            $boundary_sql = substr($masked_sql, -strlen($truncated_sql));
            // Bound values follow the statement and stay as they are.
            $prefix = substr($masked_sql, 0, strlen($masked_sql) - strlen($prefixedWrite->statement));
            $category_sql = substr($masked_sql, -strlen($prefixedWrite->statement))
                . self::bindSuffixFromVerb(substr($comments, strlen($statement)), self::countPlaceholders($prefix), $binds);
        }
        $truncated_sql = str_replace("\n", " ", $truncated_sql);
        $boundary_sql = $prefixedWrite !== null
            // Any whitespace outside quotes can separate a clause keyword, as in SET followed by CRLF.
            // Same-length spaces keep every offset valid for $truncated_sql.
            ? self::normalizeUnquotedWhitespace($boundary_sql)
            : str_replace("\n", " ", $boundary_sql);
        if ($prefixedWrite !== null && $querytype === "delete") {
            $startwhere = self::findTopLevelKeyword($boundary_sql, 'where');
            if ($startwhere !== false && $startwhere > 0) {
                $truncated_sql = substr($truncated_sql, 0, $startwhere);
            }
        } elseif ($querytype === "select") {
            $startwhere = stripos($boundary_sql, " where ");
            if ($startwhere > 0) {
                $truncated_sql = substr($truncated_sql, 0, $startwhere);
            }
        } else {
            $isPrefixedInsertOrReplace = $prefixedWrite !== null && ($querytype === 'insert' || $querytype === 'replace');
            $startparen = $isPrefixedInsertOrReplace
                ? self::findUnquotedOpenParen($boundary_sql)
                : stripos($boundary_sql, "(");
            $startset = $isPrefixedInsertOrReplace
                ? self::findTopLevelKeyword($boundary_sql, 'set')
                : stripos($boundary_sql, " set ");
            $startvalues = $isPrefixedInsertOrReplace
                ? self::findTopLevelKeyword($boundary_sql, 'values')
                : stripos($boundary_sql, " values ");

            if ($prefixedWrite !== null && $querytype === 'update') {
                // A prefixed UPDATE can group any target table in parentheses (e.g. JOIN (patient_data)SET ...).
                // End the table section at the top-level SET keyword outside quotes and parentheses.
                $topLevelSet = self::findTopLevelKeyword($boundary_sql, 'set');
                if ($topLevelSet !== false && $topLevelSet > 0) {
                    $truncated_sql = substr($truncated_sql, 0, $topLevelSet);
                }
            } else {
                if ($isPrefixedInsertOrReplace) {
                    // The target table of a prefixed INSERT or REPLACE comes before its row source.
                    // Tables named in a SELECT, WITH or TABLE source must not choose the category.
                    $source = self::findTopLevelRowSource($boundary_sql);
                    if ($source !== false && $source > 0) {
                        $truncated_sql = substr($truncated_sql, 0, $source);
                    }
                }
                if ($startparen > 0) {
                    $truncated_sql = substr($truncated_sql, 0, $startparen);
                }

                if ($startvalues > 0) {
                    $truncated_sql = substr($truncated_sql, 0, $startvalues);
                }

                if ($startset > 0) {
                    $truncated_sql = substr($truncated_sql, 0, $startset);
                }
            }
        }

        $match_sql = $truncated_sql;
        if ($prefixedWrite !== null) {
            $match_sql = substr($boundary_sql, 0, strlen($truncated_sql));
        }
        foreach (self::LOG_TABLES as $table => $eventCategoryMatch) {
            if (str_contains($match_sql, $table)) {
                $eventCategory = $eventCategoryMatch;
                $category = $this->eventCategoryFinder($category_sql, $eventCategory->value, $table);
                $matchedTable = $table;
                break;
            } elseif (str_contains($match_sql, "form_")) {
                $eventCategory = EventCategory::PatientRecord;
                $category = $this->eventCategoryFinder($category_sql, $eventCategory->value, $table);
                $matchedTable = '';
                break;
            }
        }

        // Flush any buffered read summary before evaluating a write, even when
        // the write's own category is disabled, so reads before and after a write
        // are never merged or reordered.
        if (Preg::match('/^\s*select\b/i', $statement) !== 1 && $this->pendingSelects !== []) {
            $this->flushPendingQuerySummary();
        }

        // Now that we know _what_ to log, check _if_ it should be logged
        $user = (string) ($this->session->get('authUser') ?? '');
        if (!$this->shouldLogSqlEvent($user, $querytype, $eventCategory)) {
            $this->forwardUnforwarded();
            return;
        }

        /* A patient-record read belongs to the open chart. A schedule, order,
         * or lab read does not: one page can name many patients, and charging
         * them all to the open chart hides the patients that were actually read.
         * A write keeps the open chart only for the patient record itself.
         */
        $pid = 0;
        $attributesSessionPatient = $querytype === 'select'
            ? $this->selectHasSessionPatient($eventCategory)
            : $eventCategory === EventCategory::PatientRecord;
        if ($attributesSessionPatient) {
            $pid = $this->patientRecordPatientId();
        }

        $breakglass = $this->config->forceBreakglass
            && $this->breakglassChecker->isBreakglassUser($user);
        // A request summary is only a statement whose first word is SELECT.
        // Anything else this logger records is its own row.
        if (
            Preg::match('/^\s*select\b/i', $statement) === 1
            && $this->config->queryDetail === AuditQueryDetail::Request
            && !$breakglass
        ) {
            $patientId = $pid > 0 ? $pid : null;
            $groupForSelect = $this->session->get('authProvider');
            $groupName = is_string($groupForSelect) ? $groupForSelect : '';
            if ($this->pendingSelects !== []) {
                $firstPending = reset($this->pendingSelects);
                if (
                    $firstPending->user() !== $user
                    || $firstPending->group() !== $groupName
                ) {
                    $this->flushPendingQuerySummary();
                    // A failed write is already in the failure log. Keeping it
                    // would attach the next user or group to that summary.
                    if ($this->pendingSelects !== []) {
                        $this->pendingSelects = [];
                    }
                }
            }
            $summaryKey = $patientId === null ? 'none' : 'p:' . $patientId;
            $pendingSummary = $this->pendingSelects[$summaryKey] ??= new SelectRequestSummary();
            $pendingSummary->add(
                $matchedTable,
                $eventCategory->value,
                $outcome !== false,
                $patientId,
                $category,
                $user,
                $groupName,
                $this->clock->now()->format('Y-m-d H:i:s'),
            );
            $this->addRequestSummaryTables($pendingSummary, $statement, $matchedTable);
            $this->armQueryFlush();
            return;
        }

        $this->flushPendingQuerySummary();

        $event = $eventCategory->value . "-" . $querytype;

        $group = $this->session->get('authProvider') ?? "";
        $success = (int)($outcome !== false);
        $this->recordLogItem($success, $event, $user, $group, $comments, $pid, $category);
    }

    /**
     * Count ? placeholders outside quotes. Used only to drop bound values
     * that belong to a leading WITH clause or comment before the write verb.
     */
    private static function countPlaceholders(string $sql): int
    {
        $count = 0;
        $length = strlen($sql);
        $offset = 0;
        while ($offset < $length) {
            $offset += strcspn($sql, "'?\"`", $offset);
            if ($offset >= $length) {
                break;
            }
            $char = $sql[$offset];
            if ($char === '?') {
                $count++;
                $offset++;
                continue;
            }
            $quote = $char;
            $offset++;
            while ($offset < $length) {
                if ($sql[$offset] === '\\' && $quote !== '`') {
                    $offset += 2;
                    continue;
                }
                if ($sql[$offset] === $quote) {
                    if (($sql[$offset + 1] ?? '') === $quote) {
                        $offset += 2;
                        continue;
                    }
                    $offset++;
                    break;
                }
                $offset++;
            }
        }

        return $count;
    }

    /**
     * Drop the leading bound values that belong to the text before the write verb.
     * Named binds are left unchanged, because their order is not the placeholder order.
     */
    private static function bindSuffixFromVerb(string $suffix, int $skip, mixed $binds): string
    {
        if ($skip <= 0 || !is_array($binds) || $binds === []) {
            return $suffix;
        }
        $keys = array_keys($binds);
        $positional = array_is_list($binds) || $keys === range(1, count($binds));
        if (!$positional) {
            return $suffix;
        }
        $kept = array_slice(array_values($binds), $skip);
        if ($kept === []) {
            return '';
        }
        $quoted = array_map(self::quoteBind(...), $kept);

        return " (" . implode(",", $quoted) . ")";
    }

    /**
     * Replaces SQL comments with spaces so clause-boundary searches ignore
     * parentheses and keywords inside those comments. Quoted text is left
     * unchanged, and so is the SQL inside executable comments. The result
     * has the same length.
     */

    /**
     * Normalize ASCII control whitespace to spaces only outside quoted literals
     * and quoted identifiers, preserving exact byte offsets.
     */
    private static function normalizeUnquotedWhitespace(string $sql): string
    {
        $len = strlen($sql);
        $out = $sql;
        $quote = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                if ($quote !== '`' && $ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $quote = '';
                }
                continue;
            }
            if (in_array($ch, ["'", '"', '`'], true)) {
                $quote = $ch;
                continue;
            }
            if (in_array($ch, ["\n", "\r", "\t", "\f", "\v"], true)) {
                $out[$i] = ' ';
            }
        }

        return $out;
    }

    /**
     * Find the byte offset of the first top-level SELECT, WITH or TABLE keyword
     * outside quotes and parentheses. It starts the row source of an INSERT or
     * REPLACE. A keyword counts only when no identifier character comes right
     * before or after it, and no '.' comes before it.
     */
    private static function findTopLevelRowSource(string $sql): int|false
    {
        $len = strlen($sql);
        $quote = '';
        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                if ($quote !== '`' && $ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $quote = '';
                }
                continue;
            }
            if (in_array($ch, ["'", '"', '`'], true)) {
                $quote = $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            $prev = $i > 0 ? $sql[$i - 1] : ' ';
            if ($prev === '.' || $prev === '@' || self::isIdentifierByte($prev)) {
                continue;
            }
            foreach (['select', 'with', 'table'] as $keyword) {
                $kwLen = strlen($keyword);
                if (strncasecmp(substr($sql, $i, $kwLen), $keyword, $kwLen) !== 0) {
                    continue;
                }
                $next = $sql[$i + $kwLen] ?? ' ';
                if (!self::isIdentifierByte($next)) {
                    return $i;
                }
            }
        }

        return false;
    }

    /**
     * Whether a byte can be part of an unquoted identifier: ASCII letters,
     * digits, '_', '$', or any byte of a multibyte character.
     */
    private static function isIdentifierByte(string $byte): bool
    {
        return ctype_alnum($byte) || $byte === '_' || $byte === '$' || ord($byte) >= 0x80;
    }

    /**
     * Find the byte offset of a top-level SQL keyword outside quotes and
     * parentheses, requiring non-identifier boundaries (and not preceded by '.').
     */
    /**
     * Find the byte offset of the first '(' outside single, double, and backtick quotes.
     */
    private static function findUnquotedOpenParen(string $sql): int|false
    {
        $len = strlen($sql);
        $quote = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                if ($quote !== '`' && $ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $quote = '';
                }
                continue;
            }
            if (in_array($ch, ["'", '"', '`'], true)) {
                $quote = $ch;
                continue;
            }
            if ($ch === '(') {
                return $i;
            }
        }

        return false;
    }

    private static function findTopLevelKeyword(string $sql, string $keyword): int|false
    {
        $len = strlen($sql);
        $kwLen = strlen($keyword);
        $firstLower = strtolower($keyword[0]);
        $firstUpper = strtoupper($keyword[0]);
        $quote = '';
        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                if ($quote !== '`' && $ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                        continue;
                    }
                    $quote = '';
                }
                continue;
            }
            if (in_array($ch, ["'", '"', '`'], true)) {
                $quote = $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            if (($ch === $firstLower || $ch === $firstUpper) && $i + $kwLen <= $len && strncasecmp(substr($sql, $i, $kwLen), $keyword, $kwLen) === 0) {
                $prev = $i > 0 ? $sql[$i - 1] : ' ';
                $next = $i + $kwLen < $len ? $sql[$i + $kwLen] : ' ';
                // A table name, a user variable or a named placeholder such as :set is not the keyword.
                if (!self::isIdentifierByte($prev) && $prev !== '.' && $prev !== '@' && $prev !== ':' && !self::isIdentifierByte($next)) {
                    return $i;
                }
            }
        }

        return false;
    }

    private static function maskOrdinaryComments(string $sql): string
    {
        $length = strlen($sql);
        $offset = 0;
        $kept = 0;
        $parts = [];
        while ($offset < $length) {
            $offset += strcspn($sql, "'\"`#-/", $offset);
            if ($offset >= $length) {
                break;
            }
            $char = $sql[$offset];
            if (in_array($char, ["'", '"', '`'], true)) {
                $quote = $char;
                $offset++;
                while ($offset < $length) {
                    if ($sql[$offset] === '\\' && $quote !== '`') {
                        $offset += 2;
                        continue;
                    }
                    if ($sql[$offset] === $quote) {
                        if (($sql[$offset + 1] ?? '') === $quote) {
                            $offset += 2;
                            continue;
                        }
                        $offset++;
                        break;
                    }
                    $offset++;
                }
                continue;
            }

            $pair = substr($sql, $offset, 2);
            $commentEnd = null;
            if ($char === '#') {
                $newline = strpos($sql, "\n", $offset);
                $commentEnd = $newline === false ? $length : $newline;
            } elseif ($pair === '--') {
                $next = $sql[$offset + 2] ?? ' ';
                if (ord($next) <= 0x20 || $next === "\x7f") {
                    $newline = strpos($sql, "\n", $offset);
                    $commentEnd = $newline === false ? $length : $newline;
                }
            } elseif ($pair === '/*') {
                $end = strpos($sql, '*/', $offset + 2);
                $executable = ($sql[$offset + 2] ?? '') === '!' || substr($sql, $offset + 2, 2) === 'M!';
                if ($executable && self::serverExecutesComment($sql, $offset)) {
                    $offset = $end === false ? $length : $end + 2;
                    continue;
                }
                $commentEnd = $end === false ? $length : $end + 2;
            }

            if ($commentEnd !== null) {
                $parts[] = substr($sql, $kept, $offset - $kept);
                $parts[] = str_repeat(' ', $commentEnd - $offset);
                $offset = $commentEnd;
                $kept = $commentEnd;
                continue;
            }
            $offset++;
        }
        $parts[] = substr($sql, $kept);
        return implode('', $parts);
    }


    /**
     * Whether the connected server runs the SQL inside this executable comment.
     * See Audit\ExecutableComment for the MySQL and MariaDB rules.
     */
    private static function serverExecutesComment(string $sql, int $offset): bool
    {
        $server = self::connectedServer();
        if ($server === null) {
            return true;
        }
        [$flavor, $version] = $server;

        return Audit\ExecutableComment::runsOn($flavor, $version, $sql, $offset);
    }

    /**
     * @return array{'mariadb'|'mysql', int}|null flavor and version id, or null when unknown
     */
    private static function connectedServer(): ?array
    {
        $dbh = OEGlobalsBag::getInstance()->get('dbh');
        if (!$dbh instanceof \mysqli) {
            return null;
        }
        // Reading server_info throws \Error when the mysqli handle is closed
        // or not fully initialized. print_r() lists the debug properties
        // without throwing, and omits server_info in those states.
        $dump = print_r($dbh, true);
        $marker = '[server_info] => ';
        $start = strpos($dump, $marker);
        if ($start === false) {
            return null;
        }
        $start += strlen($marker);
        $end = strpos($dump, chr(10), $start);
        $info = trim($end === false ? substr($dump, $start) : substr($dump, $start, $end - $start));
        if ($info === '') {
            return null;
        }
        $flavor = stripos($info, 'mariadb') !== false ? 'mariadb' : 'mysql';
        $versionText = $info;
        if ($flavor === 'mariadb' && str_starts_with($info, '5.5.5-')) {
            $versionText = substr($info, strlen('5.5.5-'));
        }
        $numbers = [];
        foreach (explode('.', $versionText) as $piece) {
            $digits = '';
            $length = strlen($piece);
            for ($i = 0; $i < $length; $i++) {
                if (!ctype_digit($piece[$i])) {
                    break;
                }
                $digits .= $piece[$i];
            }
            if ($digits === '') {
                break;
            }
            $numbers[] = (int) $digits;
            if (count($numbers) === 3) {
                break;
            }
        }
        if (count($numbers) < 3) {
            return null;
        }
        $parts = $numbers;
        return [$flavor, $parts[0] * 10000 + $parts[1] * 100 + $parts[2]];
    }

    /**
     * The patient set for this request, else the session's open chart, else 0.
     */
    private function patientRecordPatientId(): int
    {
        if ($this->requestPatientId !== null) {
            return $this->requestPatientId;
        }
        $sessionPid = $this->session->get('pid');
        if (is_int($sessionPid) && $sessionPid > 0) {
            return $sessionPid;
        }
        if (is_string($sessionPid) && ctype_digit($sessionPid)) {
            return (int) $sessionPid;
        }
        return 0;
    }

    /**
     * Write the SELECT summary for this user action, if one is waiting.
     *
     * Registered for request shutdown. A later change in the same action
     * flushes the summary first so the read is recorded before the write.
     */
    public function flushPendingQuerySummary(): void
    {
        if ($this->writingSummary || $this->pendingSelects === []) {
            return;
        }

        $label = AuditRequestLabel::fromServer()->label;
        $summaries = [];
        foreach ($this->pendingSelects as $pending) {
            if (!$pending->isEmpty()) {
                $summaries[] = $pending->snapshot($label);
            }
        }
        $this->pendingSelects = [];
        if ($summaries === []) {
            return;
        }

        $this->writingSummary = true;
        try {
            foreach ($summaries as $summary) {
                try {
                    $this->recordLogItem(
                        $summary->success,
                        $summary->event,
                        $summary->user,
                        $summary->group,
                        $summary->comments,
                        $summary->patientId,
                        $summary->category,
                        recordedAt: $summary->recordedAt,
                    );
                } catch (DbalException $exception) {
                    $this->failureLogger?->error('The query summary could not be written', [
                        'event' => $summary->event,
                        'user' => $summary->user,
                        'group' => $summary->group,
                        'comments' => $summary->comments,
                        'patientId' => $summary->patientId,
                        'exception' => $exception,
                    ]);
                }
            }
        } finally {
            $this->writingSummary = false;
        }
    }


    /**
     * Tables named in a SELECT, including a nested read.
     *
     * The event above still uses the first table master would match.
     * The summary lists every audited table the statement names.
     */
    private function addRequestSummaryTables(
        SelectRequestSummary $summary,
        string $statement,
        string $matchedTable,
    ): void {
        foreach (array_keys(self::LOG_TABLES) as $table) {
            if ($table === $matchedTable) {
                continue;
            }
            if (Preg::match('/\b' . $table . '\b/i', $statement) === 1) {
                $summary->addReadTable($table);
            }
        }
        if (Preg::matchAll('/\b(?:from|join|into|update|table)\s+(?:\x60?[a-z0-9_]+\x60?\.)?\x60?(form_[a-z0-9_]+)\x60?\b/i', $statement, $forms) < 1) {
            return;
        }
        foreach ($forms[1] as $formTable) {
            $name = strtolower($formTable);
            if ($name !== $matchedTable) {
                $summary->addReadTable($name);
            }
        }
    }

    private function armQueryFlush(): void
    {
        if ($this->queryFlushArmed) {
            return;
        }
        $this->queryFlushArmed = true;
        register_shutdown_function($this->flushAuditWrites(...));
    }

    /**
     * Writes the SELECT summary for this request.
     *
     * A worker killed before shutdown loses that summary. Writes already
     * sent to the sink are not held here.
     */
    public function flushAuditWrites(): void
    {
        $this->flushPendingQuerySummary();
        $this->forwardUnforwarded();
    }

    private function forwardUnforwarded(): void
    {
        if ($this->forwarder === null || $this->forwarding || $this->unforwarded === []) {
            return;
        }

        $this->forwarding = true;
        try {
            while ($this->unforwarded !== []) {
                $event = array_shift($this->unforwarded);
                $this->forwarder->record($event);
            }
        } finally {
            $this->forwarding = false;
        }
    }

    /**
     * Whether this read is about the patient already open in the session.
     */
    private function selectHasSessionPatient(EventCategory $category): bool
    {
        return $category === EventCategory::PatientRecord;
    }


    /**
     * May-29-2014: Ensoftek: For Auditable events and tamper-resistance (MU2)
     * Insert Audit Logging Status into the LOG table.
     */
    public function auditSQLAuditTamper($setting, $enable)
    {
        $user = $this->session->get('authUser') ?? "";
        $group = $this->session->get('authProvider') ?? "";
        $pid = 0;
        $success = 1;
        $event = "security-administration" . "-" . "insert";

        if ($setting == 'enable_auditlog') {
            $comments = "Audit Logging";
        } elseif ($setting == 'gbl_force_log_breakglass') {
            $comments = "Force Breakglass Logging";
        } else {
            $comments = $setting;
        }

        if ($enable == "1") {
            $comments .= " Enabled.";
        } else {
            $comments .= " Disabled.";
        }

        $this->recordLogItem($success, $event, $user, $group, $comments, $pid);
    }

    /**
     * Record the patient disclosures.
     *
     * @param $dates   - The date when the disclosures are sent to the third party.
     * @param $event   - The type of the disclosure.
     * @param $pid     - The id of the patient for whom the disclosures are recorded.
     * @param $comment - The recipient name and description of the disclosure.
     * @uname - The username who is recording the disclosure.
     */
    public function recordDisclosure($dates, $event, $pid, $recipient, $description, $user)
    {
        $sql = <<<'SQL'
        INSERT INTO extended_log (date, event, user, recipient, patient_id, description)
        VALUES (?, ?, ?, ?, ?, ?)
        SQL;
        $values = [
            $dates,
            $event,
            $user,
            $recipient,
            $pid,
            $description,
        ];
        sqlInsertClean_audit($sql, $values);
    }

    /**
     * Edit the disclosure record that is stored in the audit log.
     *
     * @param $dates - The date when the disclosures are sent to the third party.
     * @param $event - The type of the disclosure.
     *               param $comment - The
     *               recipient and the description
     *               of the disclosure are
     *               appended. $logeventid    -
     *               The id of the record which is
     *               to be edited.
     */
    public function updateRecordedDisclosure($dates, $event, $recipient, $description, $disclosure_id)
    {
        $sql = <<<'SQL'
        UPDATE extended_log
        SET
            event = ?,
            date = ?,
            recipient = ?,
            description = ?
        WHERE id = ?
        SQL;
        $values = [
            $event,
            $dates,
            $recipient,
            $description,
            $disclosure_id,
        ];
        sqlInsertClean_audit($sql, $values);
    }

    /**
     * Delete the disclosures that is recorded.
     *
     * @param $deletelid - The id of the record which is to be deleted.
     */
    public function deleteDisclosure($deletelid)
    {
        $sql = "delete from extended_log where id='" . add_escape_custom($deletelid) . "'";
        sqlInsertClean_audit($sql);
    }

    /**
     * @param int $success (yes this SHOULD be a boolean)
     * @param string $event
     * @param ?string $user
     * @param ?string $group
     * @param string $comments
     * @param string $user_notes
     * @param ?int $patientId
     * @param ?string $category
     * @param string $logFrom,
     * @param ?int $menuItemId
     * @param ?int $ccdaDocId
     * @param ?ApiData $api
     */
    public function recordLogItem(
        $success,
        $event,
        $user,
        $group,
        $comments,
        $patientId = null,
        $category = null,
        $logFrom = 'open-emr',
        $menuItemId = null,
        $ccdaDocId = null,
        $user_notes = '',
        $api = null,
        ?string $recordedAt = null,
    ) {
        // Reads buffered earlier in this request are written first.
        // The summary consume empties that buffer before it records, so this does not loop.
        $this->flushPendingQuerySummary();
        if ($patientId == "NULL") {
            $patientId = null;
        }

        // Note: this used to have an encryption path; it was removed as part
        // of #12118+12120.

        // Since storing binary elements (uuid), need to base64 to not jarble them and to ensure the auditing hashing works
        $comments = base64_encode($comments);

        $current_datetime = $recordedAt ?? $this->clock->now()->format('Y-m-d H:i:s');

        // Note that no longer using checksum field in log table in OpenEMR 6.0 and onward since using the checksum in log_comment_encrypt table.
        //  Need to keep to maintain backward compatibility since the checksum is used when calculating checksum stored in log_comment_encrypt table
        //   in pre 6.0.
        // Note also need to use lower case for 'insert into' to prevent a endless loop
        // Steps:
        //  1. insert entry into log table
        //  2. insert associated entry into log_comment_encrypt
        //  3. if api log entry, then insert insert associated entry into api_log
        //  4. if atna server is on, then send entry to atna server
        //
        $auditEvent = new Audit\Event(
            $current_datetime,
            $event,
            $category,
            $user,
            $group,
            $comments,
            $user_notes,
            $patientId,
            $success,
            $logFrom,
            $menuItemId,
            $ccdaDocId,
            $api,
        );

        $this->sink->record($auditEvent);
        if ($this->forwarder !== null) {
            $this->unforwarded[] = $auditEvent;
            if (!$this->writingSummary) {
                $this->forwardUnforwarded();
            }
        }
    }

    /**
     * Log HTTP request details
     */
    public function logHttpRequest()
    {
        // Skip if audit logging or http request logging is disabled
        if (!$this->config->enabled || !$this->config->httpRequestEvents) {
            return;
        }

        // Map HTTP methods to event action types
        $methodMap = [
            'GET' => 'select',
            'POST' => 'update',
            'PUT' => 'update',
            'DELETE' => 'delete',
            'PATCH' => 'update',
        ];

        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $event = $methodMap[$method] ?? 'select';

        // Build the comment with path and query params
        $comment = $_SERVER['SCRIPT_NAME'];
        if (!empty($_SERVER['QUERY_STRING'])) {
            $comment .= '?' . $_SERVER['QUERY_STRING'];
        }

        // Record the log entry
        $this->newEvent(
            "http-request-$event",  // event
            $this->session->get('authUser'), // user
            $this->session->get('authProvider'), // groupname
            1, // success
            $comment, // comments
            $this->session->get('pid') // patient_id
        );
    }

    /**
     * Function used to determine category of the event
     *
     * @return string
     */
    protected function eventCategoryFinder($sql, $event, $table)
    {
        if ($event == 'delete') {
            if (str_starts_with((string) $sql, "lists:")) {
                $fieldValues    = explode("'", (string) $sql);
                if (in_array('medical_problem', $fieldValues)) {
                    return 'Problem List';
                }
                if (in_array('medication', $fieldValues)) {
                    return 'Medication';
                }
                if (in_array('allergy', $fieldValues)) {
                    return 'Allergy';
                }
            }
        }

        if ($table == 'lists' || $table == 'lists_touch') {
            $trimSQL        = stristr((string) $sql, (string) $table);
            $fieldValues    = explode("'", $trimSQL);
            if (in_array('medical_problem', $fieldValues)) {
                return 'Problem List';
            }
            if (in_array('medication', $fieldValues)) {
                return 'Medication';
            }
            if (in_array('allergy', $fieldValues)) {
                return 'Allergy';
            }
        } elseif ($table == 'immunizations') {
            return "Immunization";
        } elseif ($table == 'form_vitals') {
            return "Vitals";
        } elseif ($table == 'history_data') {
            return "Social and Family History";
        } elseif ($table == 'forms' || $table == 'form_encounter' || str_starts_with((string) $table, 'form_')) {
            return "Encounter Form";
        } elseif ($table == 'insurance_data') {
            return "Patient Insurance";
        } elseif ($table == 'patient_data' || $table == 'employer_data') {
            return "Patient Demographics";
        } elseif (in_array($table, ['payments', "billing", "claims"])) {
            return "Billing";
        } elseif ($table == 'pnotes') {
            return "Clinical Mail";
        } elseif ($table == 'prescriptions') {
            return "Medication";
        } elseif ($table == 'transactions') {
            $trimSQL        = stristr((string) $sql, "transactions");
            $fieldValues    = explode("'", $trimSQL);
            if (in_array("LBTref", $fieldValues)) {
                return "Referral";
            }

            return $event;
        } elseif ($table == 'amendments' || $table == 'amendments_history') {
            return "Amendments";
        } elseif ($table == 'openemr_postcalendar_events') {
            return "Scheduling";
        } elseif ($table == 'procedure_order' || $table == 'procedure_order_code') {
            return "Lab Order";
        } elseif ($table == 'procedure_report' || $table == 'procedure_result') {
            return "Lab Result";
        } elseif ($event == 'security-administration') {
            return "Security";
        }

        return $event;
    }

    /**
     * Quote a bound value for the audit comment. A value with no string form shows its type.
     */
    private static function quoteBind(mixed $value): string
    {
        $bindText = is_scalar($value) || $value === null || $value instanceof \Stringable
            ? (string) $value
            : get_debug_type($value);
        return "'" . $bindText . "'";
    }
}
