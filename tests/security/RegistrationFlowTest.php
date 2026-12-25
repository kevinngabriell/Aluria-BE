<?php

/**
 * R2-BE-55: the account flows from the outside, over HTTP, through the real endpoint files.
 *
 *   sign up:  send-otp → register → verify-email → login (refused until an admin approves) → login
 *   pay:      subscription/webhook.php (Svix-signed payment.completed) → company and owner activated → login
 *
 * The test starts PHP's built-in server once for the class (php -S, document root v2/), with only
 * TEST_ENDPOINT_ENV in its environment (bootstrap.php), so the shell's .env is not passed on. Requests
 * go over HTTP, so php://input, headers and the status code are the same as in production.
 *
 * No SMTP, WhatsApp or HIBP call is made: the server gets OTP_DEFAULT_CODE (helpers/otp.php then sends
 * nothing) and a prepend file that turns the breach lookup off.
 *
 * Not covered here: the admin approval endpoint (hr/employee approveEmployee needs an admin JWT). Its
 * SQL is repeated in approveAsCompanyAdmin(). register-owner is not covered either: it calls SumoPod
 * to create a payment link, so the owner's paid sign-up starts from a seeded pending payment.
 */
class RegistrationFlowTest extends DbTestCase {

    private const PASSWORD   = 'Rahasia-Aluria-2026';
    private const EMAIL      = 'anna.reg@example.com';
    private const PHONE      = '081234567890';
    private const OTP        = '123456';
    private const OWNER_MAIL = 'owner.reg@example.com';

    /** @var resource|null the built-in server, shared by the tests of this class */
    private static $server = null;
    private static string $base = '';
    private static string $server_log = '';

    protected function setUp(): void {
        parent::setUp();
        if (self::$server === null) {
            $this->startServer();
        }
        $this->seedCompany('comp-reg', 'active', ['company_code' => 'TESTCO', 'company_name' => 'PT Uji Registrasi']);
        self::$db->query("INSERT INTO movira_core_test.app_role (app_role_id, role_name, app_id)
                          VALUES ('role-staff', '" . REGISTRATION_DEFAULT_ROLE_NAME . "', '" . APP_ID . "')");
    }

    // ── Sign up ─────────────────────────────────────────────────────────────────────────────

    public function testSignUpVerifyAndSignInOnceApproved(): void {
        $this->expectStatus($this->http('auth/send-otp.php', 'POST', [
            'email' => self::EMAIL, 'phone_number' => self::PHONE,
        ]), 200);

        $registered = $this->http('auth/register.php', 'POST', $this->registrationBody(self::OTP));
        $this->expectStatus($registered, 201);
        $this->assertSame('pending', $registered['data']['account_status']);
        $this->assertTrue($registered['data']['email_verification_required']);
        $user_id = $registered['data']['user_id'];

        $this->assertNull($this->userRow($user_id)['email_verified_at']);

        $verified = $this->http('auth/verify-email.php', 'POST', ['email' => self::EMAIL, 'otp_code' => self::OTP]);
        $this->expectStatus($verified, 200);
        $after_verify = $this->userRow($user_id);
        $this->assertNotNull($after_verify['email_verified_at'], 'verify-email must set email_verified_at');
        $this->assertSame('pending', $after_verify['account_status'], 'verifying the email does not approve the account');

        // Verified, but not approved yet: the sign-in is refused with the "not verified yet" code.
        $early = $this->http('auth/login.php', 'POST', $this->loginBody(self::EMAIL));
        $this->expectStatus($early, 401);
        $this->assertSame('AUTH_002', $early['error_code']);

        $this->approveAsCompanyAdmin($user_id);

        $login = $this->http('auth/login.php', 'POST', $this->loginBody(self::EMAIL));
        $this->expectStatus($login, 200);
        $this->assertSame('verified', $this->userRow($user_id)['account_status']);
    }

    public function testWrongOtpCreatesNoAccount(): void {
        $this->expectStatus($this->http('auth/send-otp.php', 'POST', [
            'email' => self::EMAIL, 'phone_number' => self::PHONE,
        ]), 200);

        $rejected = $this->http('auth/register.php', 'POST', $this->registrationBody('000000'));
        $this->expectStatus($rejected, 400);
        $this->assertSame('REG_004', $rejected['error_code']);

        $count = self::$db->query("SELECT COUNT(*) FROM movira_core_test.app_user WHERE email = '" . self::EMAIL . "'")
            ->fetch_row()[0];
        $this->assertSame(0, (int)$count);
    }

    // ── Pay ──────────────────────────────────────────────────────────────────────────────────

    public function testPaymentActivatesCompanyAndOwnerCanContinueSignIn(): void {
        $amount = 150000;
        $order  = 'ORD-E2E-0001';

        $this->seedCompany('comp-own', 'inactive', ['company_code' => 'OWNCO', 'company_name' => 'PT Pemilik']);
        self::$db->query("INSERT INTO movira_core_test.app_role (app_role_id, role_name, app_id)
                          VALUES ('role-owner', 'Business Owner', '" . APP_ID . "')");
        $this->seedUser('owner-1', 'comp-own', [
            'account_status' => 'waiting_payment',
            'app_role_id'    => 'role-owner',
            'username'       => self::OWNER_MAIL,
            'password'       => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        // The owner verified the email before paying (verify-email starts the trial in production).
        $owner_mail = self::OWNER_MAIL;
        $stmt = self::$db->prepare("UPDATE movira_core_test.app_user
                                    SET email = ?, email_normalized = ?, email_verified_at = NOW() WHERE user_id = 'owner-1'");
        $stmt->bind_param('ss', $owner_mail, $owner_mail);
        $stmt->execute();
        $stmt->close();

        $stmt = self::$db->prepare("INSERT INTO aluria_test.subscription_payment
                (id, company_id, service_id, order_id, amount, billing_cycle, status)
                VALUES ('pay-e2e-1', 'comp-own', 'svc-1', ?, ?, 'monthly', 'pending')");
        $stmt->bind_param('si', $order, $amount);
        $stmt->execute();
        $stmt->close();

        $body = json_encode(['event_type' => 'payment.completed', 'data' => [
            'order_id' => $order, 'amount' => $amount, 'fee' => 1500, 'net_amount' => 148500,
            'paid_at'  => date('c'),
        ]]);
        $svix_id = 'msg_e2e_' . bin2hex(random_bytes(4));
        $ts      = (string)time();
        $paid = $this->http('subscription/webhook.php', 'POST', null, [
            'svix-id: ' . $svix_id,
            'svix-timestamp: ' . $ts,
            'svix-signature: ' . $this->svixSignature(TEST_ENDPOINT_ENV['SUMOPOD_WEBHOOK_SECRET'], $svix_id, $ts, $body),
        ], $body);
        $this->expectStatus($paid, 200);
        $this->assertSame('Payment completed and subscription activated', $paid['status_message']);

        $this->assertSame('active', $this->scalar("SELECT status FROM movira_core_test.app_company WHERE company_id = 'comp-own'"));
        $this->assertSame('verified', $this->scalar("SELECT account_status FROM movira_core_test.app_user WHERE user_id = 'owner-1'"));
        $this->assertSame('active', $this->scalar("SELECT subscription_status FROM movira_core_test.app_subscription WHERE app_company_id = 'comp-own'"));
        $this->assertSame('completed', $this->scalar("SELECT status FROM aluria_test.subscription_payment WHERE order_id = '$order'"));

        // The owner's sign-in is no longer refused for payment. The owner role then needs the second
        // factor step, so the answer is 200 with mfa_required, not a token.
        $login = $this->http('auth/login.php', 'POST', $this->loginBody(self::OWNER_MAIL, self::PASSWORD));
        $this->expectStatus($login, 200);
        $this->assertTrue($login['data']['mfa_required'] ?? false, 'owner sign-in must reach the second-factor step');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function registrationBody(string $otp): array {
        return [
            'first_name'            => 'Anna',
            'last_name'             => 'Reg',
            'email'                 => self::EMAIL,
            'phone_number'          => self::PHONE,
            'password'              => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'company_code'          => 'testco',
            'otp_code'              => $otp,
            'language'              => 'id',
        ];
    }

    private function loginBody(string $email, string $password = self::PASSWORD): array {
        return ['email' => $email, 'password' => $password];
    }

    /**
     * The approval step of hr/employee approveEmployee(): flips a pending account to verified and records
     * who approved it. Run as SQL here because that endpoint needs an admin session.
     */
    private function approveAsCompanyAdmin(string $user_id): void {
        $stmt = self::$db->prepare("UPDATE movira_core_test.app_user
                                    SET account_status = 'verified', approved_by_user_id = NULL, approved_at = NOW()
                                    WHERE user_id = ? AND account_status = 'pending'");
        $stmt->bind_param('s', $user_id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        $this->assertSame(1, $affected, 'the account must be pending before approval');
    }

    private function userRow(string $user_id): array {
        $stmt = self::$db->prepare("SELECT account_status, email_verified_at FROM movira_core_test.app_user WHERE user_id = ?");
        $stmt->bind_param('s', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $this->assertNotNull($row, "app_user $user_id not found");
        return $row;
    }

    private function scalar(string $sql): ?string {
        $row = self::$db->query($sql)->fetch_row();
        return $row[0] ?? null;
    }

    private function svixSignature(string $secret, string $id, string $ts, string $body): string {
        $key = base64_decode(str_replace('whsec_', '', $secret), true);
        return 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$body", $key, true));
    }

    private function expectStatus(array $response, int $code): void {
        $this->assertSame($code, $response['http'],
            "expected HTTP $code, got {$response['http']}: " . $response['raw'] . "\nserver log:\n" . $this->serverLog());
    }

    /**
     * One HTTP request to the built-in server. Returns the HTTP status and the JSON body the endpoint
     * printed (status_code, status_message, error_code, data). $json is sent as JSON, $raw as is.
     */
    private function http(string $path, string $method, ?array $json = null, array $headers = [], ?string $raw = null): array {
        $ch = curl_init(self::$base . '/' . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        ]);
        if ($raw !== null || $json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ?? json_encode($json, JSON_UNESCAPED_UNICODE));
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            $this->fail("request to $path failed: $error");
        }
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $body = is_string($response) ? $response : '';
        $decoded = json_decode(trim($body), true);
        if (!is_array($decoded)) {
            return ['http' => $http, 'status_code' => null, 'status_message' => null, 'error_code' => null,
                    'data' => [], 'raw' => $body];
        }
        return [
            'http'           => $http,
            'status_code'    => $decoded['status_code'] ?? null,
            'status_message' => $decoded['status_message'] ?? null,
            'error_code'     => $decoded['error_code'] ?? null,
            'data'           => $decoded['data'] ?? [],
            'raw'            => $body,
        ];
    }

    /**
     * Starts php -S once for this process on a free port. Its environment is TEST_ENDPOINT_ENV plus
     * the OTP shortcut, so the shell's .env (real SMTP, WhatsApp, S3 credentials) never reaches it.
     */
    private function startServer(): void {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            $this->fail("no free port for the test server: $errstr");
        }
        $port = (int)substr(stream_socket_get_name($probe, false), strrpos(stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);

        self::$server_log = tempnam(sys_get_temp_dir(), 'be-test-server-');
        $command = [
            PHP_BINARY,
            '-d', 'variables_order=EGPCS',   // config.php reads $_ENV
            '-d', 'auto_prepend_file=' . __DIR__ . '/fixtures/endpoint_prepend.php',
            '-d', 'display_errors=stderr',
            '-S', "127.0.0.1:$port",
            '-t', TEST_BE_ROOT . '/v2',
        ];
        $env = array_merge(
            ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => sys_get_temp_dir()],
            TEST_ENDPOINT_ENV,
            ['OTP_DEFAULT_CODE' => self::OTP]
        );
        $pipes = [];
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', self::$server_log, 'a'], 2 => ['file', self::$server_log, 'a']],
            $pipes, TEST_BE_ROOT, $env);
        if (!is_resource($proc)) {
            $this->fail('could not start the test server');
        }
        fclose($pipes[0]);
        self::$server = $proc;
        self::$base = "http://127.0.0.1:$port";

        // Wait until it accepts connections (a few hundred ms at most).
        for ($i = 0; $i < 50; $i++) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($sock !== false) {
                fclose($sock);
                break;
            }
            usleep(100000);
        }

        register_shutdown_function(static function (): void {
            if (is_resource(self::$server)) {
                proc_terminate(self::$server);
                proc_close(self::$server);
                self::$server = null;
            }
            @unlink(self::$server_log);
        });
    }

    private function serverLog(): string {
        return is_file(self::$server_log) ? (string)file_get_contents(self::$server_log) : '';
    }
}
