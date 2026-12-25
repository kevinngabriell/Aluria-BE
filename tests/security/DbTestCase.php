<?php
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need MySQL. Loads fixtures/schema.sql once per process (it is built from
 * the dev structure, see fixtures/build_schema.py), empties every table that has rows before each
 * test, and connects with the same time zone as v2/connection/db.php (the OTP expiry check compares
 * against NOW()).
 *
 * If no MySQL server is reachable the test is skipped locally. In CI, set REQUIRE_DB_TESTS=1 so
 * an unreachable database fails the run instead of silently passing.
 */
abstract class DbTestCase extends TestCase {
    protected static ?mysqli $db = null;

    /** Every base table of the two test schemas. Read once per process. */
    private static ?array $allTables = null;

    protected function setUp(): void {
        parent::setUp();

        if (self::$db === null) {
            self::$db = $this->connectOrSkip();
            $this->loadSchema();
        }

        $this->emptyTables();
    }

    private function connectOrSkip(): mysqli {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $conn = new mysqli(TEST_DB_HOST, TEST_DB_USER, TEST_DB_PASS, '', TEST_DB_PORT);
        } catch (mysqli_sql_exception $e) {
            $message = 'Test MySQL server unavailable at ' . TEST_DB_HOST . ':' . TEST_DB_PORT . ' (' . $e->getMessage() . ')';
            if (getenv('REQUIRE_DB_TESTS') === '1') {
                $this->fail($message);
            }
            $this->markTestSkipped($message);
        }
        $conn->set_charset('utf8mb4');
        $conn->query("SET time_zone = '+07:00'");
        return $conn;
    }

    /**
     * Runs the fixture one statement at a time. A trigger body contains ";", so multi_query() cannot
     * split the file; generate-schema marks every statement with a "-- @statement" line instead.
     */
    private function loadSchema(): void {
        $content = file_get_contents(__DIR__ . '/fixtures/schema.sql');
        $statements = explode("\n-- @statement\n", $content);
        array_shift($statements); // header comment before the first marker
        foreach ($statements as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }
            if (self::$db->query($sql) !== true) {
                throw new RuntimeException('Fixture statement failed: ' . self::$db->error . "\n" . substr($sql, 0, 200));
            }
        }
    }

    /**
     * Empties only the tables that hold rows. One probe query finds them, so a test does not run
     * a TRUNCATE for each of the ~170 tables. Foreign keys are already absent from the fixture; the
     * check is switched off anyway so the order of the TRUNCATEs does not matter.
     */
    private function emptyTables(): void {
        if (self::$allTables === null) {
            self::$allTables = [];
            $res = self::$db->query(
                "SELECT table_schema, table_name FROM information_schema.tables
                 WHERE table_schema IN ('" . TEST_CORE_SCHEMA . "', '" . TEST_APP_SCHEMA . "')
                   AND table_type = 'BASE TABLE'"
            );
            while ($row = $res->fetch_row()) {
                self::$allTables[] = $row[0] . '.' . $row[1];
            }
            $res->free();
        }

        $probes = [];
        foreach (self::$allTables as $table) {
            $probes[] = "(SELECT '$table' FROM $table LIMIT 1)";  // parentheses: LIMIT inside UNION ALL needs them
        }
        $res = self::$db->query(implode(' UNION ALL ', $probes));
        $non_empty = [];
        while ($row = $res->fetch_row()) {
            $non_empty[] = $row[0];
        }
        $res->free();

        if ($non_empty === []) {
            return;
        }
        self::$db->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($non_empty as $table) {
            self::$db->query("TRUNCATE TABLE $table");
        }
        self::$db->query('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function seedCompany(string $companyId, string $status = 'active', array $overrides = []): void {
        $row = array_merge([
            'app_id'       => APP_ID,
            'company_code' => null,
            'company_name' => null,
        ], $overrides);

        $stmt = self::$db->prepare(
            "INSERT INTO movira_core_test.app_company (company_id, app_id, company_code, company_name, status)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('sssss', $companyId, $row['app_id'], $row['company_code'], $row['company_name'], $status);
        $stmt->execute();
        $stmt->close();
    }

    protected function seedUser(string $userId, string $companyId, array $overrides = []): void {
        $row = array_merge([
            'app_id'         => APP_ID,
            'username'       => $userId . '@test.local',
            'password'       => '$2y$04$placeholderplaceholderplaceholderplaceholderplaceho',
            'account_status' => 'verified',
            'app_role_id'    => null,
            'position_id'    => null,
            'token_version'  => 0,
        ], $overrides);

        $stmt = self::$db->prepare(
            "INSERT INTO movira_core_test.app_user
                (user_id, app_id, username, password, account_status, app_role_id, company_id, position_id, token_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('ssssssssi', $userId, $row['app_id'], $row['username'], $row['password'],
            $row['account_status'], $row['app_role_id'], $companyId, $row['position_id'], $row['token_version']);
        $stmt->execute();
        $stmt->close();
    }

    protected function seedPermissionGrant(string $roleId, string $permissionKey): void {
        $permissionId = 'perm_' . md5($permissionKey);
        $appId = APP_ID;
        $stmt = self::$db->prepare(
            "INSERT IGNORE INTO movira_core_test.app_permission (permission_id, app_id, permission_key, module, label)
             VALUES (?, ?, ?, 'test', ?)"
        );
        $stmt->bind_param('ssss', $permissionId, $appId, $permissionKey, $permissionKey);
        $stmt->execute();
        $stmt->close();

        $stmt = self::$db->prepare("INSERT INTO movira_core_test.app_role_permission (app_role_id, permission_id) VALUES (?, ?)");
        $stmt->bind_param('ss', $roleId, $permissionId);
        $stmt->execute();
        $stmt->close();
    }
}
