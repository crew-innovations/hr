<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Applies database/migrations/*.sql in order, once each (tracked in the
 * `migrations` table). Used by the web installer and `php bin/console migrate`.
 */
final class Migrator
{
    public function __construct(private Database $db, private string $path)
    {
    }

    /** @return list<string> applied migration names */
    public function migrate(): array
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS migrations (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(190) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_migrations_migration (migration)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $done = array_flip($this->db->fetchColumn('SELECT migration FROM migrations'));
        // Schema imported manually (phpMyAdmin) records itself; also detect a pre-existing schema.
        if (!isset($done['0001_initial_schema']) && $this->db->fetchValue("SHOW TABLES LIKE 'payroll_runs'")) {
            $this->db->query("INSERT IGNORE INTO migrations (migration) VALUES ('0001_initial_schema')");
            $done['0001_initial_schema'] = true;
        }
        $files = glob(rtrim($this->path, '/') . '/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file, '.sql');
            if (isset($done[$name])) {
                continue;
            }
            foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                $this->db->pdo()->exec($statement);
            }
            $this->db->query('INSERT IGNORE INTO migrations (migration) VALUES (:m)', ['m' => $name]);
            $applied[] = $name;
        }
        return $applied;
    }

    /** @return list<string> */
    public static function splitStatements(string $sql): array
    {
        // strip line comments, keep statements separated by ";" at line end
        $lines = array_filter(explode("\n", str_replace("\r", '', $sql)), fn ($l) => !preg_match('/^\s*--/', $l));
        $statements = preg_split('/;\s*$/m', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $statements), fn ($s) => $s !== ''));
    }
}
