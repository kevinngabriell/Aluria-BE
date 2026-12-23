<?php
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need MySQL. Loads fixtures/schema.sql once per class, truncates the
 * tables before every test, and connects with the same time zone as v2/connection/db.php
 * (the OTP expiry check compares against NOW()).
 *
 * If no MySQL server is reachable the test is skipped locally. In CI, set REQUIRE_DB_TESTS=1 so
 * an unreachable database fails the run instead of silently passing.
 */
abstract class DbTestCase extends TestCase {
    protected static ?mysqli $db = null;

    private const TABLES = [
        'movira_core_test.app_company',
        'movira_core_test.app_user',
        'movira_core_test.app_permission',
        'movira_core_test.app_role_permission',
        'movira_core_test.otp_codes',
        'movira_core_test.app_subscription',
        'movira_core_test.log',
        'movira_core_test.app_session',
        'aluria_test.finance_transaction',
        'aluria_test.subscription_payment',
        'aluria_test.payment_webhook_event',
        'aluria_test.audit_log',
    ];

    protected function setUp(): void {
        parent::setUp();

        if (self::$db === null) {
            self::$db = $this->connectOrSkip();
            $this->loadSchema();
        }

        foreach (self::TABLES as $table) {
            self::$db->query("TRUNCATE TABLE $table");
        }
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

    private function loadSchema(): void {
        $sql = file_get_contents(__DIR__ . '/fixtures/schema.sql');
        self::$db->multi_query($sql);
        // Drain every result set so the connection is ready for normal queries.
        do {
            $result = self::$db->store_result();
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        } while (self::$db->more_results() && self::$db->next_result());
    }

    protected function seedCompany(string $companyId, string $status = 'active'): void {
        $stmt = self::$db->prepare("INSERT INTO movira_core_test.app_company (company_id, status) VALUES (?, ?)");
        $stmt->bind_param('ss', $companyId, $status);
        $stmt->execute();
        $stmt->close();
    }

    protected function seedUser(string $userId, string $companyId, array $overrides = []): void {
        $row = array_merge([
            'app_id'         => APP_ID,
            'account_status' => 'verified',
            'app_role_id'    => null,
            'position_id'    => null,
            'token_version'  => 0,
        ], $overrides);

        $stmt = self::$db->prepare(
            "INSERT INTO movira_core_test.app_user
                (user_id, app_id, account_status, app_role_id, company_id, position_id, token_version)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('ssssssi', $userId, $row['app_id'], $row['account_status'], $row['app_role_id'],
            $companyId, $row['position_id'], $row['token_version']);
        $stmt->execute();
        $stmt->close();
    }

    protected function seedPermissionGrant(string $roleId, string $permissionKey): void {
        $permissionId = 'perm_' . md5($permissionKey);
        $stmt = self::$db->prepare("INSERT IGNORE INTO movira_core_test.app_permission (permission_id, permission_key) VALUES (?, ?)");
        $stmt->bind_param('ss', $permissionId, $permissionKey);
        $stmt->execute();
        $stmt->close();

        $stmt = self::$db->prepare("INSERT INTO movira_core_test.app_role_permission (app_role_id, permission_id) VALUES (?, ?)");
        $stmt->bind_param('ss', $roleId, $permissionId);
        $stmt->execute();
        $stmt->close();
    }
}
