<?php

/**
 * Creates the ADODB, mysqli and DBAL connections OpenEMR opens.
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\BC;

use ADODB_mysqli_log;
use Doctrine\DBAL\{
    Connection,
    DriverManager,
};
use mysqli;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use RuntimeException;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * @deprecated New code should use existing DB tooling and not directly create new connections.
 */
class DatabaseConnectionFactory
{
    /**
     * Session setup for the ADODB and mysqli connections: turn off strict SQL,
     * and turn off MariaDB's innodb_snapshot_isolation in the same statement.
     * The executable comment runs only on MariaDB 11.6.2 and later; see
     * DatabaseConnectionOptions::SNAPSHOT_ISOLATION_OFF_SQL for why. DBAL
     * connections get the snapshot isolation setting from the init command in
     * DatabaseConnectionOptions::toDbalParams().
     */
    private const LEGACY_SESSION_SQL = "SET sql_mode = '' /*M!110602 , innodb_snapshot_isolation = OFF */";

    /**
     * @throws RuntimeException if a connection could not be established
     */
    public static function createAdodb(
        DatabaseConnectionOptions $config,
        bool $persistent = false,
    ): ADODB_mysqli_log {
        self::loadAdodbClasses();
        $conn = ADONewConnection('mysqli_log');
        if (!$conn instanceof ADODB_mysqli_log) {
            throw new RuntimeException('ADONewConnection did not return an ADODB_mysqli_log');
        }

        // These were settings applied throughout the app. Not 100% clear if
        // they're still required.
        $conn->setConnectionParameter(MYSQLI_READ_DEFAULT_GROUP, 0);
        $conn->setConnectionParameter(MYSQLI_OPT_LOCAL_INFILE, 1);

        if ($config->sslCaPath !== null) {
            $conn->clientFlags = MYSQLI_CLIENT_SSL;
            $conn->ssl_ca = $config->sslCaPath;
            $conn->ssl_cert = $config->sslClientCert['cert'] ?? null;
            $conn->ssl_key = $config->sslClientCert['key'] ?? null;
        }

        // Sockets? It's supported on paper but unclear now to configure.
        if ($config->host === null) {
            throw new RuntimeException('ADODB driver does not yet support unix socket connections; configure host/port');
        }

        $conn->port = $config->port;
        if ($persistent) {
            $conn->PConnect(
                argHostname: $config->host,
                argUsername: $config->user,
                argPassword: $config->password,
                argDatabaseName: $config->dbname,
            );
        } else {
            $conn->Connect(
                argHostname: $config->host,
                argUsername: $config->user,
                argPassword: $config->password,
                argDatabaseName: $config->dbname,
            );

        if (!$connected) {
            throw new RuntimeException(
                sprintf('Could not connect to the database (%s)', $conn->ErrorMsg()),
                $conn->ErrorNo(),
            );
        if ($connected !== true) {
            $driverError = $conn->ErrorMsg();
            $detail = $driverError !== ''
                ? $driverError
                : 'The database connection failed.';
            throw new RuntimeException($detail);
        }

        $conn->ExecuteNoLog("SET NAMES '$config->charset'");
        $conn->ExecuteNoLog(self::LEGACY_SESSION_SQL);

        // Other paths may end up customizing this further.

        return $conn;
    }

    public static function createDbal(
        DatabaseConnectionOptions $config,
        bool $persistent,
    ): Connection {
        $params = $config->toDbalParams();
        if ($persistent) {
            $params['persistent'] = true;
        }
        return DriverManager::getConnection($params);
    }

    /**
     * @throws RuntimeException if a connection could not be established
     */
    public static function createMysqli(
        DatabaseConnectionOptions $config,
        bool $persistent,
    ): mysqli {
        $mysqli = new mysqli();
        $mysqli->options(MYSQLI_READ_DEFAULT_GROUP, 0);
        $mysqli->options(MYSQLI_OPT_LOCAL_INFILE, 1);

        $flags = 0;
        if ($config->sslCaPath !== null) {
            $flags = MYSQLI_CLIENT_SSL;
            $mysqli->ssl_set(
                key: $config->sslClientCert['key'] ?? null,
                certificate: $config->sslClientCert['cert'] ?? null,
                ca_certificate: $config->sslCaPath,
                ca_path: null,
                cipher_algos: null,
            );
        }

        // TODO: Sockets support (do all paths at once)

        $host = $persistent ? sprintf('p:%s', $config->host) : $config->host;

        $success = $mysqli->real_connect(
            hostname: $host,
            username: $config->user,
            password: $config->password,
            database: $config->dbname,
            port: $config->port,
            flags: $flags,
        );

        if (!$success) {
            throw new RuntimeException(
                sprintf('Could not connect to the database (%s)', $mysqli->connect_error),
                $mysqli->connect_errno,
            );
        }

        // This is preferred over SET NAMES since it also influences escaping
        $mysqli->set_charset($config->charset);
        $mysqli->query(self::LEGACY_SESSION_SQL);
        return $mysqli;
    }

    public static function detectConnectionPersistence(
        ParameterBag $globals,
        SessionInterface $session,
    ): bool {
        if (!self::persistenceAllowedForSapi(PHP_SAPI)) {
            return false;
        }
        if ($globals->getBoolean('connection_pooling_off')) {
            return false;
        }
        if ($globals->getBoolean('enable_database_connection_pooling')) {
            return true;
        }
        return $session->get('enable_database_connection_pooling') === true;
    }

    /**
     * @deprecated Relies on global state; prefer explicit configuration
     */
    public static function detectConnectionPersistenceFromGlobalState(): bool
    {
        if (!self::persistenceAllowedForSapi(PHP_SAPI)) {
            return false;
        }
        // If connection pooling is explicitly disabled, return false
        if (!empty(OEGlobalsBag::getInstance()->get('connection_pooling_off'))) {
            return false;
        }

        // Check if pooling is enabled via globals or session
        if (OEGlobalsBag::getInstance()->getBoolean('enable_database_connection_pooling')) {
            return true;
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return $session->get('enable_database_connection_pooling') === true;
    }

    /**
     * A web worker lives across requests. A persistent database connection
     * then stays open until that worker exits. Idle workers do not release
     * it, and the worker pool can grow past the database connection limit.
     */
    public static function persistenceAllowedForSapi(string $sapi): bool
    {
        return !in_array($sapi, ['fpm-fcgi', 'apache2handler', 'cgi-fcgi', 'litespeed'], true);
    }

    private static function loadAdodbClasses(): void
    {
        $root = dirname(__DIR__, 2);
        $adoDir = $root . '/vendor/adodb/adodb-php';
        // adodb.inc.php is in composer autoload_files path
        require_once $adoDir . '/drivers/adodb-mysqli.inc.php';
        // adodb-pager.inc.php was included but seems never used
        require_once $root . '/library/ADODB_mysqli_log.php';
    }
}
