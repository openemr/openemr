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

    protected static function createInstance(): static
    {
        $bag = OEGlobalsBag::getInstance();

        $site = $bag->getString('OE_SITE_DIR');
        $opts = DatabaseConnectionOptions::forSite($site);
        // IMPORTANT: this connection must be separate from the main application
        // connection. See notes in LogTablesSink and BreakglassChecker.
        $auditConn = DatabaseConnectionFactory::createDbal($opts, false);

        $sinks = [];
        $sinks[] = new Audit\LogTablesSink(conn: $auditConn);

        $atnaFromEnv = self::envFlag('ATNA_ENABLED');
        $enableAtna = $bag->getBoolean('enable_atna_audit') || $atnaFromEnv;
        if ($enableAtna) {
            $writer = new Audit\Atna\TcpWriter(
                host: $atnaFromEnv ? self::envString('ATNA_AUDIT_HOST') : $bag->getString('atna_audit_host'),
                port: $atnaFromEnv ? self::envInt('ATNA_AUDIT_PORT', 6514) : $bag->getInt('atna_audit_port'),
                localCert: $atnaFromEnv ? self::envString('ATNA_AUDIT_LOCALCERT') : $bag->getString('atna_audit_localcert'),
                caCert: $atnaFromEnv ? self::envString('ATNA_AUDIT_CACERT') : $bag->getString('atna_audit_cacert'),
            );
            $atnaSink = new Audit\AtnaSink(
                clock: ServiceContainer::getClock(),
                writer: $writer,
                host: $atnaFromEnv ? self::envString('ATNA_AUDIT_HOST') : $bag->getString('atna_audit_host'),
                serverName: $_SERVER['SERVER_NAME'] ?? '',
                serverAddress: $_SERVER['SERVER_ADDR'] ?? '',
            );

            $sinks[] = $atnaSink;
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
            sink: new Audit\MultiSink($sinks),
            session: SessionWrapperFactory::getInstance()->getActiveSession(),
            config: $auditConfig,
            breakglassChecker: new BreakglassChecker($auditConn),
            clock: ServiceContainer::getClock(),
            failureLogger: ServiceContainer::getLogger(),
        );
    }


    private SelectRequestSummary $pendingSelects;

    private bool $queryFlushArmed = false;

    private bool $writingSummary = false;

    public function __construct(
        private readonly Audit\SinkInterface $sink,
        private readonly SessionInterface $session,
        private readonly AuditConfig $config,
        private readonly BreakglassCheckerInterface $breakglassChecker,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $failureLogger = null,
    ) {
        $this->pendingSelects = new SelectRequestSummary();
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
        // A later patient in the same request must not inherit the summary
        // already collected for the previous one.
        if (!$this->pendingSelects->isEmpty()) {
            $this->flushPendingQuerySummary();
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
     * A change that is already committed. A failed audit write is logged
     * with the event and does not fail the save.
     */
    public function newCommittedEvent(
        string $event,
        string $user,
        string $groupname,
        int $success,
        string $comments = '',
    ): void {
        try {
            $this->recordLogItem(
                $success,
                $event,
                $user,
                $groupname,
                $comments,
                null,
                $event,
                'open-emr',
                null,
                null,
                '',
                null,
                true,
            );
        } catch (DbalException $exception) {
            $this->failureLogger?->error('Committed audit write failed', [
                'event' => $event,
                'user' => $user,
                'group' => $groupname,
                'success' => $success,
                'comments' => $comments,
                'exception' => $exception,
            ]);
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

        /* Determine the query type (select, update, insert, delete). */
        $classified = self::sqlFromOuterVerb($statement);
        $querytype = "select";
        $knownVerb = false;
        $querytypes = ["select", "update", "insert", "delete", "replace", "alter"];
        foreach ($querytypes as $qtype) {
            if (stripos($classified, $qtype) === 0) {
                $querytype = $qtype;
                $knownVerb = true;
                break;
            }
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
        $truncated_sql = str_replace("\n", " ", $classified);
        if ($querytype === "select") {
            $startwhere = stripos($truncated_sql, " where ");
            if ($startwhere > 0) {
                $truncated_sql = substr($truncated_sql, 0, $startwhere);
            }
        } else {
            $startparen = stripos($truncated_sql, "(");
            $startset = stripos($truncated_sql, " set ");
            $startvalues = stripos($truncated_sql, " values ");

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

        $writeTarget = $querytype === 'select' ? '' : self::mutationTarget($classified);
        // The substring search above flattens newlines. The table scan
        // keeps them, so a line comment ends before the next JOIN.
        $cteSources = self::cteSources($statement);
        $primaryTable = $writeTarget !== ''
            ? $writeTarget
            : self::outerFromTable($classified);
        $resolvedPrimary = self::cteTables($primaryTable, $cteSources);
        if ($writeTarget === '') {
            $expanded = [];
            foreach (self::outerReadTables($classified) as $table) {
                foreach (self::cteTables($table, $cteSources) as $resolved) {
                    if (!in_array($resolved, $expanded, true)) {
                        $expanded[] = $resolved;
                    }
                }
            }
            if ($expanded !== []) {
                $resolvedPrimary = $expanded;
            }
        }
        if ($resolvedPrimary !== [] && $resolvedPrimary !== [strtolower($primaryTable)]) {
            $primaryTable = self::clinicalResolvedTable($resolvedPrimary);
        }
        // The table after FROM is the read. A joined users row must not
        // replace an unknown form table, and a known table named there
        // wins over a table that only appears later in the statement.
        // On a read, a security table is the exception: a joined chart,
        // order, or lab table is the read, so turning security auditing
        // off does not drop that patient. A write keeps its own target.
        if ($primaryTable !== '' && array_key_exists($primaryTable, self::LOG_TABLES)) {
            $matchedTable = $primaryTable;
            $eventCategory = self::LOG_TABLES[$primaryTable];
            if ($querytype === 'select' && $eventCategory === EventCategory::SecurityAdministration) {
                $joined = $this->joinedClinicalTable($classified) ?? self::clinicalTableInAnyBranch($statement);
                if ($joined !== null) {
                    $matchedTable = $joined;
                    $eventCategory = self::LOG_TABLES[$joined] ?? EventCategory::PatientRecord;
                }
            }
            $category = $this->eventCategoryFinder($comments, $eventCategory->value, $matchedTable);
        } elseif ($primaryTable !== '' && str_starts_with($primaryTable, 'form_')) {
            $matchedTable = $primaryTable;
            $eventCategory = EventCategory::PatientRecord;
            $category = $this->eventCategoryFinder($comments, $eventCategory->value, $matchedTable);
        } elseif ($querytype !== 'select' && $writeTarget !== '') {
            // A write keeps the target it assigns. A joined table is not that target.
        } else {
            // An unaudited outer table must not hide a chart read in a subquery.
            // A write keeps its own target, so a subquery there is not the delete.
            $nested = $querytype === 'select' ? self::clinicalTableInAnyBranch($statement) : null;
            if ($nested !== null) {
                $matchedTable = $nested;
                $eventCategory = self::LOG_TABLES[$nested] ?? EventCategory::PatientRecord;
                $category = $this->eventCategoryFinder($comments, $eventCategory->value, $matchedTable);
            }
            if ($matchedTable === '') {
                foreach (self::LOG_TABLES as $table => $eventCategoryMatch) {
                    if (str_contains($truncated_sql, $table)) {
                        $eventCategory = $eventCategoryMatch;
                        $category = $this->eventCategoryFinder($comments, $eventCategory->value, $table);
                        $matchedTable = $table;
                        break;
                    }
                }
                // A form table counts only when the statement names no known table.
                if ($matchedTable === '' && Preg::match('/\b(form_[a-z0-9_]+)/i', $truncated_sql, $formMatch) === 1) {
                    $formTable = $formMatch[1] ?? null;
                    if (!is_string($formTable)) {
                        $formTable = '';
                    }
                    $matchedTable = strtolower($formTable);
                    $eventCategory = EventCategory::PatientRecord;
                    $category = $this->eventCategoryFinder($comments, $eventCategory->value, $matchedTable);
                }
            }
        }

        // Now that we know _what_ to log, check _if_ it should be logged
        $user = (string) ($this->session->get('authUser') ?? '');
        if (!$this->shouldLogSqlEvent($user, $querytype, $eventCategory)) {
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
        if (
            $knownVerb
            && $querytype === 'select'
            && $this->config->queryDetail === AuditQueryDetail::Request
            && !$breakglass
        ) {
            $patientId = $pid > 0 ? $pid : null;
            $groupForSelect = $this->session->get('authProvider');
            $groupName = is_string($groupForSelect) ? $groupForSelect : '';
            if (!$this->pendingSelects->isEmpty()) {
                $pendingPatient = $this->pendingSelects->patientId();
                $patientChanged = $pendingPatient !== null
                    && $patientId !== null
                    && $pendingPatient !== $patientId;
                if ($patientChanged || $this->pendingSelects->user() !== $user) {
                    $this->flushPendingQuerySummary();
                    // A failed write is already in the failure log. Keeping it
                    // would attach the next patient to that summary.
                    if (!$this->pendingSelects->isEmpty()) {
                        $this->pendingSelects->discard();
                    }
                }
            }
            $this->pendingSelects->add(
                $matchedTable,
                $eventCategory->value,
                $outcome !== false,
                $patientId,
                $category,
                $user,
                $groupName,
            );
            foreach (self::outerReadTables($classified, true) as $readTable) {
                foreach (self::cteTables($readTable, $cteSources) as $realTable) {
                    if ($realTable !== $matchedTable) {
                        $this->pendingSelects->addReadTable($realTable);
                    }
                }
            }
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
     * The first chart, order, lab, or form table joined to this statement.
     *
     * A JOIN and a comma both count. The search starts after FROM, so a
     * name in the select list is not a join. Security tables are skipped.
     * The caller uses this only when the table after FROM is itself a
     * security table.
     */
    /**
     * The table a write changes. A joined UPDATE uses the table its
     * SET clause assigns, so the first joined table is not the target.
     */
    private static function mutationTarget(string $sql): string
    {
        $sql = ltrim($sql);
        if (Preg::match('/^delete\b/i', $sql) === 1) {
            $fromAt = self::keywordIndex($sql, 'from');
            $usingAt = $fromAt === null ? null : self::deleteUsingAt($sql, $fromAt);
            if ($fromAt !== null && $usingAt !== null && $usingAt > $fromAt) {
                $header = substr($sql, $fromAt, $usingAt - $fromAt);
            } else {
                $header = $fromAt === null ? $sql : substr($sql, 0, $fromAt);
            }
            $aliasSql = '';
            if ($fromAt !== null) {
                $aliasFrom = ($usingAt !== null && $usingAt > $fromAt) ? $usingAt + 5 : $fromAt + 4;
                $aliasSql = substr($sql, $aliasFrom);
                $whereAt = self::keywordIndex($aliasSql, 'where');
                if ($whereAt !== null) {
                    $aliasSql = substr($aliasSql, 0, $whereAt);
                }
            }
            // The name before FROM may be an alias of a joined form.
            $aliases = $aliasSql === '' ? [] : self::updateAliases('UPDATE ' . $aliasSql);
            $security = '';
            foreach (self::wordsAtDepthZero($header) as $word) {
                if ($word === 'delete' || $word === 'from' || $word === 'using' || $word === ',' || $word === '.') {
                    continue;
                }
                $table = $aliases[$word] ?? $word;
                $category = self::LOG_TABLES[$table] ?? null;
                if ($category === EventCategory::SecurityAdministration) {
                    if ($security === '') {
                        $security = $table;
                    }
                    continue;
                }
                if ($category !== null || str_starts_with($table, 'form_')) {
                    return $table;
                }
            }
            if ($security !== '') {
                return $security;
            }
        }
        if (Preg::match('/^update\b/i', $sql) === 1) {
            $security = '';
            foreach (self::assignedUpdateTables($sql) as $table) {
                $category = self::LOG_TABLES[$table] ?? null;
                if ($category === EventCategory::SecurityAdministration) {
                    if ($security === '') {
                        $security = $table;
                    }
                    continue;
                }
                // An unaudited helper is not the write. The form assigned beside it is.
                if ($category !== null || str_starts_with($table, 'form_')) {
                    return $table;
                }
            }
            if ($security !== '') {
                return $security;
            }
        }
        if (Preg::match(
            '/^(?:update|insert|replace|delete|alter)(?:\s+(?:low_priority|delayed|ignore|quick))*\s+(?:into\s+|from\s+|table\s+)?(?:`?[A-Za-z0-9_]+`?\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i',
            ltrim($sql),
            $match,
        ) !== 1) {
            return '';
        }
        $target = $match[1] ?? null;
        if (!is_string($target)) {
            return '';
        }

        return strtolower($target);
    }


    /**
     * Tables named by a joined UPDATE's assignments, in SET order.
     * An unqualified column belongs to the first table.
     *
     * @return list<string>
     */
    private static function assignedUpdateTables(string $sql): array
    {
        $setAt = self::keywordIndex($sql, 'set');
        if ($setAt === null) {
            return [];
        }
        $aliases = self::updateAliases(substr($sql, 0, $setAt));
        $first = $aliases[''] ?? '';
        if ($first === '') {
            return [];
        }
        $body = substr($sql, $setAt + 3);
        $whereAt = self::keywordIndex($body, 'where');
        if ($whereAt !== null) {
            $body = substr($body, 0, $whereAt);
        }

        $tables = [];
        $length = strlen($body);
        $i = 0;
        while ($i < $length) {
            $skipped = self::skipSqlNoise($body, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            $ident = self::readIdent($body, $i);
            if ($ident === null) {
                $i++;
                continue;
            }
            [$name, $i] = $ident;
            $j = $i;
            while ($j < $length && ctype_space($body[$j])) {
                $j++;
            }
            if ($j < $length && $body[$j] === '.') {
                $j++;
                while ($j < $length && ctype_space($body[$j])) {
                    $j++;
                }
                $column = self::readIdent($body, $j);
                if ($column === null) {
                    $i = $j;
                    continue;
                }
                $i = $column[1];
                $key = strtolower($name);
                $after = $i;
                while ($after < $length && ctype_space($body[$after])) {
                    $after++;
                }
                // schema.table.column: the middle name is the table.
                if ($after < $length && $body[$after] === '.') {
                    $after++;
                    while ($after < $length && ctype_space($body[$after])) {
                        $after++;
                    }
                    $field = self::readIdent($body, $after);
                    if ($field !== null) {
                        $i = $field[1];
                        $key = strtolower($column[0]);
                    }
                }
                $tables[] = $aliases[$key] ?? $key;
            } else {
                $tables[] = $first;
            }
            $i = self::skipAssignmentValue($body, $i);
        }

        return $tables;
    }

    /**
     * Alias map for an UPDATE header. The empty key is the first table.
     *
     * @return array<string, string>
     */
    private static function updateAliases(string $header): array
    {
        $words = self::wordsAtDepthZero($header);
        $aliases = [];
        $first = '';
        $expectTable = false;
        $count = count($words);
        $i = 0;
        $joinWords = ['join', 'inner', 'left', 'right', 'cross', 'outer', 'straight_join'];
        $modifiers = ['low_priority', 'delayed', 'ignore', 'quick'];
        $stop = ['set', 'where', 'on', 'using'];
        while ($i < $count) {
            $word = $words[$i];
            if ($word === 'update' || in_array($word, $joinWords, true)) {
                $expectTable = true;
                $i++;
                continue;
            }
            if (in_array($word, $modifiers, true)) {
                $i++;
                continue;
            }
            if ($word === ',') {
                $expectTable = true;
                $i++;
                continue;
            }
            if ($word === '.' || !$expectTable || in_array($word, $stop, true)) {
                $i++;
                continue;
            }
            $table = $word;
            $i++;
            if ($i < $count && $words[$i] === '.') {
                $i++;
                if ($i < $count) {
                    $table = $words[$i];
                    $i++;
                }
            }
            if ($first === '') {
                $first = $table;
                $aliases[''] = $table;
            }
            $aliases[$table] = $table;
            $expectTable = false;
            if ($i < $count && $words[$i] === 'as') {
                $i++;
            }
            if (
                $i < $count
                && $words[$i] !== '.'
                && $words[$i] !== ','
                && !in_array($words[$i], array_merge($stop, $joinWords), true)
            ) {
                $aliases[$words[$i]] = $table;
                $i++;
            }
        }

        return $aliases;
    }

    /**
     * Words and dots outside parentheses, strings, and comments.
     *
     * @return list<string>
     */
    private static function wordsAtDepthZero(string $sql): array
    {
        $words = [];
        $length = strlen($sql);
        $i = 0;
        $depth = 0;
        $joinListAt = [];
        $before = '';
        // update: a delete's table list is read as "UPDATE ( ... )".
        $joinWords = ['update', 'join', 'straight_join', 'inner', 'left', 'right', 'cross', 'outer', ','];
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            $ch = $sql[$i];
            if ($ch === '(') {
                $inner = $i + 1;
                while ($inner < $length && ctype_space($sql[$inner])) {
                    $inner++;
                }
                $peek = self::readIdent($sql, $inner);
                $peekWord = $peek === null ? '' : strtolower($peek[0]);
                $depth++;
                $parentOpen = true;
                for ($level = 1; $level < $depth; $level++) {
                    if (!($joinListAt[$level] ?? false)) {
                        $parentOpen = false;
                        break;
                    }
                }
                // JOIN (table JOIN table) is still the header. A SELECT is not.
                $joinListAt[$depth] = $parentOpen
                    && in_array($before, $joinWords, true)
                    && !in_array($peekWord, ['select', 'with'], true);
                $i++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    unset($joinListAt[$depth]);
                    $depth--;
                }
                $i++;
                continue;
            }
            $visible = true;
            for ($level = 1; $level <= $depth; $level++) {
                if (!($joinListAt[$level] ?? false)) {
                    $visible = false;
                    break;
                }
            }
            if ($ch === '.' || $ch === ',') {
                if ($visible) {
                    $words[] = $ch;
                    $before = $ch;
                }
                $i++;
                continue;
            }
            $ident = self::readIdent($sql, $i);
            if ($ident === null) {
                $i++;
                continue;
            }
            if ($visible) {
                $word = strtolower($ident[0]);
                $words[] = $word;
                $before = $word;
            }
            $i = $ident[1];
        }

        return $words;
    }

    /**
     * Index of the DELETE ... USING clause.
     * JOIN ... USING (columns) names the join columns. It is not that clause.
     */
    private static function deleteUsingAt(string $sql, int $fromAt): ?int
    {
        $cursor = $fromAt;
        $length = strlen($sql);
        while ($cursor < $length) {
            $usingAt = self::keywordIndex($sql, 'using', $cursor);
            if ($usingAt === null) {
                return null;
            }
            if (!self::followedByOpenParen($sql, $usingAt + 5) || !self::usingIsJoinCondition($sql, $usingAt)) {
                return $usingAt;
            }
            $cursor = $usingAt + 5;
        }

        return null;
    }

    /**
     * True when the next character outside a comment or a string is '('.
     */
    /**
     * JOIN ... USING (columns) is a column list.
     * DELETE ... USING (table JOIN table) is the delete clause.
     */
    private static function usingIsJoinCondition(string $sql, int $usingAt): bool
    {
        $joinWords = ['join', 'straight_join', 'inner', 'left', 'right', 'cross', 'outer'];
        $last = '';
        $i = 0;
        $depth = 0;
        while ($i < $usingAt) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            $ch = $sql[$i];
            if ($ch === '(') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $i++;
                continue;
            }
            if ($depth !== 0) {
                $i++;
                continue;
            }
            if ($ch === ',') {
                $last = ',';
                $i++;
                continue;
            }
            $ident = self::readIdent($sql, $i);
            if ($ident === null) {
                $i++;
                continue;
            }
            $word = strtolower($ident[0]);
            if (in_array($word, $joinWords, true) || $word === 'from' || $word === 'using') {
                $last = $word;
            }
            $i = $ident[1];
        }

        return in_array($last, $joinWords, true);
    }

    private static function followedByOpenParen(string $sql, int $i): bool
    {
        $length = strlen($sql);
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            if (ctype_space($sql[$i])) {
                $i++;
                continue;
            }

            return $sql[$i] === '(';
        }

        return false;
    }

    /**
     * Index of a whole word at parenthesis depth zero.
     */
    private static function keywordIndex(string $sql, string $keyword, int $from = 0): ?int
    {
        $length = strlen($sql);
        $i = $from;
        $depth = 0;
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            $ch = $sql[$i];
            if ($ch === '(') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $i++;
                continue;
            }
            $ident = self::readIdent($sql, $i);
            if ($ident === null) {
                $i++;
                continue;
            }
            if ($depth === 0 && strtolower($ident[0]) === $keyword) {
                return $i;
            }
            $i = $ident[1];
        }

        return null;
    }

    /**
     * Move past a quoted string or a comment.
     * A backtick name stays put so it can be read as an identifier.
     * The index is unchanged when none of those starts here.
     */
    private static function skipSqlNoise(string $sql, int $i): int
    {
        $length = strlen($sql);
        if ($i >= $length) {
            return $i;
        }
        $ch = $sql[$i];
        if ($ch === "'" || $ch === '"') {
            $i++;
            while ($i < $length) {
                $inner = $sql[$i];
                if ($inner === '\\' && ($i + 1) < $length) {
                    $i += 2;
                    continue;
                }
                $i++;
                if ($inner === $ch) {
                    break;
                }
            }
            return $i;
        }
        if ($ch === '/' && ($i + 1) < $length && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            return $end === false ? $length : $end + 2;
        }
        if (
            $ch === '#'
            || ($ch === '-' && ($i + 1) < $length && $sql[$i + 1] === '-'
                && (($i + 2) >= $length || ctype_space($sql[$i + 2])))
        ) {
            $end = strpos($sql, "\n", $i);
            return $end === false ? $length : $end + 1;
        }

        return $i;
    }

    /**
     * An identifier at this index, and the index after it.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function readIdent(string $sql, int $i): ?array
    {
        $length = strlen($sql);
        if ($i >= $length) {
            return null;
        }
        if ($sql[$i] === '`') {
            $end = strpos($sql, '`', $i + 1);
            if ($end === false) {
                return [substr($sql, $i + 1), $length];
            }
            return [substr($sql, $i + 1, $end - $i - 1), $end + 1];
        }
        if (!(ctype_alpha($sql[$i]) || $sql[$i] === '_')) {
            return null;
        }
        $start = $i;
        $i++;
        while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_')) {
            $i++;
        }

        return [substr($sql, $start, $i - $start), $i];
    }

    /**
     * The index of the next assignment, after this assignment's value.
     */
    private static function skipAssignmentValue(string $sql, int $i): int
    {
        $length = strlen($sql);
        $depth = 0;
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            $ch = $sql[$i];
            if ($ch === '(') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $i++;
                continue;
            }
            if ($ch === ',' && $depth === 0) {
                return $i + 1;
            }
            $i++;
        }

        return $i;
    }

    /**
     * The same logger, writing through a different sink. The copy keeps this
     * request's session and settings and starts its own select summary.
     */
    public function withSink(Audit\SinkInterface $sink): self
    {
        return new self(
            sink: $sink,
            session: $this->session,
            config: $this->config,
            breakglassChecker: $this->breakglassChecker,
            clock: $this->clock,
            failureLogger: $this->failureLogger,
        );
    }

    private static function envFlag(string $name): bool
    {
        $value = getenv($name);
        if (!is_string($value)) {
            return false;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    private static function envString(string $name): string
    {
        $value = getenv($name);
        return is_string($value) ? $value : '';
    }

    private static function envInt(string $name, int $default): int
    {
        $value = getenv($name);
        if (!is_string($value) || !ctype_digit($value)) {
            return $default;
        }
        return (int) $value;
    }

    /**
     * Depth-zero common-table names and the tables each body reads.
     *
     * @return array<string, list<string>>
     */
    private static function cteSources(string $sql): array
    {
        $i = self::skipSpace($sql, 0);
        $intro = self::readIdent($sql, $i);
        if ($intro === null || strtolower($intro[0]) !== 'with') {
            return [];
        }
        $i = self::skipSpace($sql, $intro[1]);
        $recursive = self::readIdent($sql, $i);
        if ($recursive !== null && strtolower($recursive[0]) === 'recursive') {
            $i = self::skipSpace($sql, $recursive[1]);
        }
        $sources = [];
        $length = strlen($sql);
        while ($i < $length) {
            $name = self::readIdent($sql, $i);
            if ($name === null) {
                break;
            }
            $lower = strtolower($name[0]);
            if (in_array($lower, ['select', 'update', 'insert', 'delete', 'replace', 'alter'], true)) {
                break;
            }
            $i = self::skipSpace($sql, $name[1]);
            if ($i < $length && $sql[$i] === '(') {
                $i = self::skipSpace($sql, self::balancedEnd($sql, $i));
            }
            $as = self::readIdent($sql, $i);
            if ($as === null || strtolower($as[0]) !== 'as') {
                break;
            }
            $i = self::skipSpace($sql, $as[1]);
            if ($i >= $length || $sql[$i] !== '(') {
                break;
            }
            $bodyEnd = self::balancedEnd($sql, $i);
            $body = substr($sql, $i + 1, max(0, $bodyEnd - $i - 2));
            $sources[$lower] = self::outerReadTables($body, true);
            $i = self::skipSpace($sql, $bodyEnd);
            if ($i < $length && $sql[$i] === ',') {
                $i = self::skipSpace($sql, $i + 1);
                continue;
            }
            break;
        }

        return $sources;
    }

    /**
     * @param array<string, list<string>> $sources
     * @param array<string, true> $seen
     * @return list<string>
     */
    /**
     * A queue or scratch table must not hide the chart table it was joined to.
     *
     * @param non-empty-list<string> $tables
     */
    private static function clinicalResolvedTable(array $tables): string
    {
        foreach ($tables as $table) {
            if (str_starts_with($table, 'form_')) {
                return $table;
            }
            $category = self::LOG_TABLES[$table] ?? null;
            if ($category !== null && $category !== EventCategory::SecurityAdministration) {
                return $table;
            }
        }

        return $tables[0];
    }

    private static function cteTables(string $name, array $sources, array $seen = []): array
    {
        $key = strtolower($name);
        if ($key === '' || !array_key_exists($key, $sources)) {
            return $key === '' ? [] : [$key];
        }
        if (isset($seen[$key])) {
            return [];
        }
        $seen[$key] = true;
        $tables = [];
        foreach ($sources[$key] as $source) {
            foreach (self::cteTables($source, $sources, $seen) as $table) {
                if (!in_array($table, $tables, true)) {
                    $tables[] = $table;
                }
            }
        }

        return $tables;
    }

    private static function skipSpace(string $sql, int $i): int
    {
        $length = strlen($sql);
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            if (!ctype_space($sql[$i])) {
                break;
            }
            $i++;
        }

        return $i;
    }

    private static function balancedEnd(string $sql, int $open): int
    {
        $length = strlen($sql);
        $depth = 0;
        $i = $open;
        while ($i < $length) {
            $skipped = self::skipSqlNoise($sql, $i);
            if ($skipped !== $i) {
                $i = $skipped;
                continue;
            }
            if ($sql[$i] === '(') {
                $depth++;
            } elseif ($sql[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
            $i++;
        }

        return $length;
    }

    /**
     * The statement from its outer verb. A leading comment or a WITH
     * clause is not the verb, so a following write is not labeled a read.
     */
    private static function sqlFromOuterVerb(string $sql): string
    {
        $length = strlen($sql);
        $i = 0;
        $depth = 0;
        $afterWith = false;
        $wrapped = true;
        $beforeParen = '';
        while ($i < $length) {
            $ch = $sql[$i];
            if (ctype_space($ch)) {
                $i++;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    $inner = $sql[$i];
                    if ($inner === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    if ($inner === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '/' && ($i + 1) < $length && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }
            if (
                $ch === '#'
                || ($ch === '-' && ($i + 1) < $length && $sql[$i + 1] === '-'
                    && (($i + 2) >= $length || ctype_space($sql[$i + 2])))
            ) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($ch === '(') {
                // WITH cte AS (...) (SELECT ...) wraps the statement.
                // The parenthesis after AS is the common-table body.
                if ($depth === 0 && $afterWith && $beforeParen !== 'as') {
                    $wrapped = true;
                }
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                if ($depth === 0) {
                    $beforeParen = '';
                }
                $i++;
                continue;
            }
            $identStart = ctype_alpha($ch) || $ch === '_';
            if (!$identStart || $depth > 1 || ($depth === 1 && !$wrapped)) {
                $i++;
                continue;
            }
            $start = $i;
            $i++;
            while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_')) {
                $i++;
            }
            $word = strtolower(substr($sql, $start, $i - $start));
            if ($depth === 0) {
                $wrapped = false;
                $beforeParen = $word;
            }
            if (!$afterWith && $word === 'with') {
                $afterWith = true;
                continue;
            }
            if (in_array($word, ['select', 'update', 'insert', 'delete', 'replace', 'alter'], true)) {
                return substr($sql, $start);
            }
            // CREATE TEMPORARY ... AS SELECT is the create, not the inner read.
            if ($depth === 0 && !$afterWith) {
                return ltrim($sql);
            }
        }

        return ltrim($sql);
    }

    /**
     * The next character, after spaces, is a qualifier dot.
     */
    private static function indexAfterQualifierDot(string $sql, int $i, int $length): ?int
    {
        $j = $i;
        while ($j < $length && ctype_space($sql[$j])) {
            $j++;
        }
        if ($j < $length && $sql[$j] === '.') {
            return $j + 1;
        }

        return null;
    }

    /**
     * The table after the outer FROM, ignoring a FROM inside a subquery.
     */
    private static function outerFromTable(string $sql): string
    {
        $tables = self::outerReadTables($sql);
        return $tables[0] ?? '';
    }

    /**
     * Tables named by the outer FROM and its joins. A FROM inside parentheses is not one of them.
     *
     * @return list<string>
     */
    /**
     * A parenthesis hides its tables unless every open one is a join list.
     * A join list is part of the outer statement. A subquery is not.
     *
     * @param array<int, bool> $joinListAt
     * @param array<int, bool> $branchAt
     */
    private static function insideHiddenParen(int $depth, array $joinListAt, array $branchAt): bool
    {
        for ($level = 1; $level <= $depth; $level++) {
            if (!($joinListAt[$level] ?? false) && !($branchAt[$level] ?? false)) {
                return true;
            }
        }

        return false;
    }

    private static function outerReadTables(string $sql, bool $anyDepth = false): array
    {
        $length = strlen($sql);
        $i = 0;
        $depth = 0;
        $fromOpen = [];
        $expectTable = false;
        $tables = [];
        // FROM inside a function call is not a table. FROM inside a nested SELECT is.
        $inQuery = [true];
        $joinListAt = [];
        $branchAt = [];
        $beforeWord = '';
        while ($i < $length) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    $inner = $sql[$i];
                    if ($inner === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    if ($inner === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                $ident = $end === false ? substr($sql, $i + 1) : substr($sql, $i + 1, $end - $i - 1);
                $i = $end === false ? $length : $end + 1;
                if (($anyDepth || !self::insideHiddenParen($depth, $joinListAt, $branchAt)) && $expectTable && $ident !== '') {
                    $afterDot = self::indexAfterQualifierDot($sql, $i, $length);
                    if ($afterDot !== null) {
                        $i = $afterDot;
                        continue;
                    }
                    $tables[] = strtolower($ident);
                    $expectTable = false;
                }
                continue;
            }
            if ($ch === '/' && ($i + 1) < $length && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }
            if (
                $ch === '#'
                || ($ch === '-' && ($i + 1) < $length && $sql[$i + 1] === '-'
                    && (($i + 2) >= $length || ctype_space($sql[$i + 2])))
            ) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($ch === '(') {
                $inner = self::skipSpace($sql, $i + 1);
                $peek = self::readIdent($sql, $inner);
                $innerVerb = $peek === null ? '' : strtolower($peek[0]);
                $opensQuery = in_array($innerVerb, ['select', 'with'], true);
                $joinList = $expectTable && !$opensQuery;
                $unionArm = $opensQuery && in_array($beforeWord, ['union', 'except', 'intersect', 'all'], true);
                $depth++;
                $joinListAt[$depth] = $joinList;
                $branchAt[$depth] = $unionArm;
                if ($joinList) {
                    $fromOpen[$depth] = true;
                }
                // JOIN (table JOIN table) is still the join. A leading
                // SELECT or WITH is a subquery, and its FROM is the table.
                $inQuery[$depth] = $opensQuery || ($joinList && ($inQuery[$depth - 1] ?? false));
                $i++;
                $expectTable = $joinList;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    unset($inQuery[$depth], $joinListAt[$depth], $branchAt[$depth], $fromOpen[$depth]);
                    $depth--;
                }
                $i++;
                continue;
            }
            if (!$anyDepth && self::insideHiddenParen($depth, $joinListAt, $branchAt)) {
                $i++;
                continue;
            }
            if ($ch === ',') {
                // A comma in a select list, or inside a function, is not another table.
                if ($fromOpen[$depth] ?? false) {
                    $expectTable = true;
                }
                $i++;
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                $i++;
                while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_')) {
                    $i++;
                }
                $word = strtolower(substr($sql, $start, $i - $start));
                $beforeWord = $word;
                if ($word === 'from' && ($inQuery[$depth] ?? false)) {
                    $fromOpen[$depth] = true;
                    $expectTable = true;
                    continue;
                }
                if (($word === 'join' || $word === 'straight_join') && ($inQuery[$depth] ?? false)) {
                    $expectTable = true;
                    continue;
                }
                if (in_array($word, ['where', 'group', 'order', 'having', 'limit', 'union', 'window'], true)) {
                    $fromOpen[$depth] = false;
                    $expectTable = false;
                    continue;
                }
                if ($expectTable) {
                    $afterDot = self::indexAfterQualifierDot($sql, $i, $length);
                    if ($afterDot !== null) {
                        $i = $afterDot;
                        continue;
                    }
                    $tables[] = $word;
                    $expectTable = false;
                }
                continue;
            }
            $i++;
        }

        return $tables;
    }

    private function joinedClinicalTable(string $sql): ?string
    {
        $tables = self::outerReadTables($sql);
        foreach (array_slice($tables, 1) as $table) {
            if (array_key_exists($table, self::LOG_TABLES)) {
                if (self::LOG_TABLES[$table] === EventCategory::SecurityAdministration) {
                    continue;
                }
                return $table;
            }
            if (str_starts_with($table, 'form_')) {
                return $table;
            }
        }

        return null;
    }

    /**
     * A clinical table named by any branch, including a UNION or a subquery.
     * Used when the outer table is a security table, so that read is not dropped.
     */
    private static function clinicalTableInAnyBranch(string $sql): ?string
    {
        foreach (self::outerReadTables($sql, true) as $table) {
            if (array_key_exists($table, self::LOG_TABLES)) {
                if (self::LOG_TABLES[$table] === EventCategory::SecurityAdministration) {
                    continue;
                }

                return $table;
            }
            if (str_starts_with($table, 'form_')) {
                return $table;
            }
        }

        return null;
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
        if ($this->writingSummary || $this->pendingSelects->isEmpty()) {
            return;
        }

        $summary = $this->pendingSelects->snapshot(AuditRequestLabel::fromServer()->label);
        $this->writingSummary = true;
        try {
            $this->recordLogItem(
                $summary->success,
                $summary->event,
                $summary->user,
                $summary->group,
                $summary->comments,
                $summary->patientId,
                $summary->category,
            );
            $this->pendingSelects->discard();
        } catch (DbalException $exception) {
            $this->failureLogger?->error('The query summary could not be written', [
                'event' => $summary->event,
                'user' => $summary->user,
                'group' => $summary->group,
                'comments' => $summary->comments,
                'patientId' => $summary->patientId,
                'exception' => $exception,
            ]);
        } finally {
            $this->writingSummary = false;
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
        bool $committedWrite = false,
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

        $current_datetime = $this->clock->now()->format('Y-m-d H:i:s');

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
            $committedWrite,
        );

        $this->sink->record($auditEvent);
        $this->armQueryFlush();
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
