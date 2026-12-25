<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Connectors;

use Exception;
use Hyperf\Database\Connectors\Connector;
use Hyperf\Database\Connectors\ConnectorInterface;
use PDO;

class OracleConnector extends Connector implements ConnectorInterface
{
    /**
     * The default PDO options for Oracle.
     *
     * @var array
     */
    protected $options = [
        PDO::ATTR_CASE => PDO::CASE_LOWER,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_AUTOCOMMIT => true,
    ];

    /**
     * Establish a database connection.
     */
    public function connect(array $config): PDO
    {
        $options = $this->resolveAutoCommitOption($this->getOptions($config), $config);

        // create connection and verify lost connection.
        $connection = $this->createConnection(
            $this->getTNS($config),
            $config,
            $options
        );

        // configure timezone in session connection.
        $this->configureTimezone($connection, $config);

        // configure date format in session connection.
        $this->configureDateFormat($connection, $config['date_format'] ?? 'YYYY-MM-DD HH24:MI:SS');

        return $connection;
    }

    /**
     * Create a new PDO connection.
     *
     * @param string $dsn
     * @return PDO
     * @throws Exception
     */
    public function createConnection($dsn, array $config, array $options)
    {
        [$username, $password] = [
            $config['username'] ?? null,
            $config['password'] ?? null,
        ];

        try {
            return $this->createPdoConnection(
                $dsn,
                $username,
                $password,
                $options
            );
        } catch (Exception $e) {
            return $this->tryAgainIfCausedByLostConnection(
                $e,
                $dsn,
                $username,
                $password,
                $options
            );
        }
    }

    /**
     * Configure oracle session date format.
     */
    public function configureDateFormat(PDO $connection, ?string $format = 'YYYY-MM-DD HH24:MI:SS'): void
    {
        if (empty($format)) {
            return;
        }

        $nlsFormat = [
            'NLS_DATE_FORMAT' => $format,
            'NLS_TIMESTAMP_FORMAT' => $format,
        ];

        foreach ($nlsFormat as $key => $value) {
            $connection->prepare("ALTER SESSION SET {$key} = '{$value}'")->execute();
        }
    }

    /**
     * Get encoding connection oracle.
     */
    protected function getEncoding(array $config): string
    {
        if (! empty($config['charset'])) {
            return "charset={$config['charset']}";
        }

        return '';
    }

    /**
     * Configure the timezone on the connection.
     */
    protected function configureTimezone(PDO $connection, array $config): void
    {
        if (! empty($config['timezone'])) {
            $connection->prepare("ALTER SESSION SET TIME_ZONE = '{$config['timezone']}'")->execute();
        }
    }

    /**
     * Get a TNS string connection oracle.
     */
    protected function getTNS(array $config): string
    {
        $encoding = $this->getEncoding($config);

        if (! empty($config['tns'])) {
            $tns = (string) $config['tns'];
            $dsn = str_starts_with($tns, 'oci:') ? $tns : 'oci:dbname=' . $tns;

            return $encoding !== '' ? rtrim($dsn, ';') . ';' . $encoding : $dsn;
        }

        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? 1521);
        $serviceName = $config['service_name'] ?? null;
        $sid = $config['sid'] ?? null;

        if (($serviceName === null || $serviceName === '') && ($sid === null || $sid === '') && ! empty($config['database'])) {
            $serviceName = $config['database'];
        }

        $connectData = ['(SERVER = DEDICATED)'];
        if ($serviceName !== null && $serviceName !== '') {
            $connectData[] = "(SERVICE_NAME = {$serviceName})";
        }
        if ($sid !== null && $sid !== '') {
            $connectData[] = "(SID = {$sid})";
        }

        $connectDataStr = implode(' ', $connectData);
        $dsn = "oci:dbname=(DESCRIPTION = (ADDRESS = (PROTOCOL = TCP)(HOST = {$host})(PORT = {$port})) (CONNECT_DATA = {$connectDataStr}))";

        return $encoding !== '' ? $dsn . ';' . $encoding : $dsn;
    }

    /**
     * Resolve auto commit option without mutating shared connector state.
     */
    protected function resolveAutoCommitOption(array $options, array $config): array
    {
        if (! isset($config['auto_commit'])) {
            return $options;
        }

        if (! array_key_exists(PDO::ATTR_AUTOCOMMIT, $config['options'] ?? [])) {
            $options[PDO::ATTR_AUTOCOMMIT] = (bool) $config['auto_commit'];
        }

        return $options;
    }
}
