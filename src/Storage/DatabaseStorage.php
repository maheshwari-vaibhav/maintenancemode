<?php

namespace Daycry\Maintenance\Storage;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Daycry\Maintenance\Config\Maintenance as MaintenanceConfig;
use Daycry\Maintenance\DTO\MaintenanceData;
use JsonException;
use Throwable;

/**
 * Database-backed storage. Shares the maintenance state across every node
 * that talks to the same database, without needing a shared cache server.
 *
 * The table holds at most one row (id = 1) whose `payload` column is the
 * JSON-encoded {@see MaintenanceData}. Create it with:
 *
 *     php spark migrate -n "Daycry\Maintenance"
 */
final class DatabaseStorage implements StorageInterface
{
    private const ROW_ID = 1;

    private ?BaseConnection $db;

    public function __construct(private readonly MaintenanceConfig $config, ?BaseConnection $db = null)
    {
        $this->db = $db;
    }

    public function isActive(): bool
    {
        return $this->readPayload() !== null;
    }

    public function getData(): ?MaintenanceData
    {
        $payload = $this->readPayload();
        if ($payload === null || $payload === '') {
            return null;
        }

        try {
            return MaintenanceData::fromJson($payload);
        } catch (JsonException $e) {
            $this->log('error', 'Maintenance database payload is not valid JSON: ' . $e->getMessage());

            return null;
        }
    }

    public function save(MaintenanceData $data): bool
    {
        try {
            $payload = json_encode($data->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            $this->log('error', 'Failed to encode maintenance data: ' . $e->getMessage());

            return false;
        }

        try {
            $row = [
                'id'         => self::ROW_ID,
                'payload'    => $payload,
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            // Single-row upsert; CI4 implements replace() for every bundled
            // driver (MySQL, SQLite, Postgres, SQLSRV, OCI8).
            $builder = $this->db()->table($this->config->dbTable);
            $success = (bool) $builder->replace($row);
        } catch (Throwable $e) {
            $this->log('error', 'Failed to save maintenance data to database: ' . $e->getMessage());

            return false;
        }

        $this->log($success ? 'info' : 'error', $success
            ? 'Maintenance data saved to database'
            : 'Failed to save maintenance data to database');

        return $success;
    }

    public function remove(): bool
    {
        try {
            $this->db()->table($this->config->dbTable)->where('id', self::ROW_ID)->delete();
        } catch (Throwable $e) {
            $this->log('error', 'Failed to remove maintenance data from database: ' . $e->getMessage());

            return false;
        }

        $this->log('info', 'Maintenance data removed from database');

        return true;
    }

    public function clearAll(): bool
    {
        try {
            $this->db()->table($this->config->dbTable)->emptyTable();
        } catch (Throwable $e) {
            $this->log('error', 'Failed to clear maintenance table: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    private function readPayload(): ?string
    {
        try {
            $row = $this->db()
                ->table($this->config->dbTable)
                ->select('payload')
                ->where('id', self::ROW_ID)
                ->get()
                ->getRowArray();
        } catch (Throwable $e) {
            // Missing table / DB down: fail open (site stays reachable).
            $this->log('error', 'Failed to read maintenance data from database: ' . $e->getMessage());

            return null;
        }

        if (! is_array($row) || ! isset($row['payload'])) {
            return null;
        }

        return (string) $row['payload'];
    }

    private function db(): BaseConnection
    {
        if (! $this->db instanceof BaseConnection) {
            $this->db = Database::connect($this->config->dbGroup);
        }

        return $this->db;
    }

    private function log(string $level, string $message): void
    {
        if ($this->config->enableLogging) {
            log_message($level, $message);
        }
    }
}
