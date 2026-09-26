<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Database;
use App\Core\Env;
use App\Services\AttendanceService;
use App\Services\EmployeeService;
use App\Services\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a disposable MySQL/MariaDB database configured with
 * TEST_DB_* environment variables. Every test starts from a fresh schema.
 * NEVER point this at a real database: all tables are dropped.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    protected function setUp(): void
    {
        $name = (string) (getenv('TEST_DB_DATABASE') ?: '');
        if ($name === '') {
            $this->markTestSkipped('Set TEST_DB_DATABASE (and TEST_DB_USERNAME / TEST_DB_PASSWORD) to run integration tests.');
        }
        App::reset();
        $_SESSION = [];
        $this->db = Database::connect([
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
            'database' => $name,
            'username' => getenv('TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('TEST_DB_PASSWORD') ?: '',
        ]);
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $pdo->exec("DROP TABLE `$table`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        App::set('db', $this->db);
        Env::set('STORAGE_PATH', sys_get_temp_dir() . '/crew-hr-test-storage');
        @mkdir(storage_path('payslips'), 0777, true);
        @mkdir(storage_path('cache'), 0777, true);
        @mkdir(storage_path('logs'), 0777, true);
        (new Migrator($this->db, BASE_PATH . '/database/migrations'))->migrate();
        (require BASE_PATH . '/database/seeds/DefaultSeeder.php')();
        // deterministic settings for tests
        App::settings()->set('weekend_days', '7');
        App::settings()->set('mail_driver', 'log');
        App::settings()->set('mail_from_address', 'hr@example.com');
    }

    protected function createAdmin(): int
    {
        $role = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'");
        $id = $this->db->insert('users', ['role_id' => $role, 'name' => 'Admin', 'email' => 'admin@example.com', 'password_hash' => password_hash('Admin12345', PASSWORD_DEFAULT)]);
        App::auth()->actingAs($id);
        return $id;
    }

    protected function createEmployee(string $name, string $basic = '40000', string $joining = '2025-01-01', array $extra = []): int
    {
        return App::get(EmployeeService::class)->create($extra + [
            'full_name' => $name, 'employee_code' => null, 'joining_date' => $joining, 'employment_type' => 'full_time', 'status' => 'active',
            'payment_method' => 'bank_transfer', 'attendance_provider' => 'manual', 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.com',
        ], ['basic_salary' => $basic, 'effective_from' => $joining], null);
    }

    /** Marks every working day of the month present. */
    protected function allPresent(array $employeeIds, string $period): void
    {
        $p = \App\Support\Period::fromString($period);
        App::get(AttendanceService::class)->bulkMark($employeeIds, $p->dates(), 'present', null, false, null);
    }

    protected function attendance(): AttendanceService
    {
        return App::get(AttendanceService::class);
    }
}
