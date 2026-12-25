<?php

// Notification WebSocket daemon — CLI-only, not part of the HTTP router.
// Run with: php v2/notification/ws-server.php start
//
// New category of artifact for this repo: every other file here is a
// stateless per-request PHP-FPM dispatch target. This is a long-running
// process instead, meant to be kept alive by a systemd unit
// (Restart=always) — see v2/docs/migrations/v23_notification_schema.md's
// post-migration checklist for the unit + Nginx wss:// proxy setup, neither
// of which exists yet and isn't installed by this script.
//
// websocket://127.0.0.1:{WS_PORT} is the one and only Workerman Worker here —
// client-facing, requires the same JWT issued by v2/helpers/jwt.php as its
// first message. count=1, so exactly one process holds every live
// connection in the in-memory ConnectionRegistry below.
//
// The internal publish listener (127.0.0.1:{WS_PUBLISH_PORT}, used by
// v2/helpers/notification.php's pushWebSocketEvent() from ordinary PHP-FPM
// requests; every line carries WS_PUBLISH_SECRET, checked with hash_equals) is
// deliberately NOT a second Worker instance — Workerman forks a
// separate child process per Worker object even at count=1, and a second
// process cannot see this process's static ConnectionRegistry. Instead the
// publish socket is a plain stream_socket_server() bound manually inside
// onWorkerStart and driven by Worker::$globalEvent, so it runs as a second
// listener inside this same single process/memory space.

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/auth_state.php';
require_once __DIR__ . '/../helpers/session.php';

use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo json_encode(['status_code' => 403, 'status_message' => 'ws-server.php is a CLI-only daemon, not an HTTP endpoint', 'data' => []]);
    exit;
}

const WS_AUTH_TIMEOUT_SECONDS = 15;       // socket without a valid auth message is closed after this (BE-NTF-04)
const WS_PENDING_MAX          = 500;      // cap on unauthenticated sockets held at once
const WS_PUBLISH_MAX_BYTES    = 1048576;  // largest publish payload accepted on the internal socket

class ConnectionRegistry {
    /** @var array<string, array<int, TcpConnection>> user_id => [connection_id => TcpConnection] */
    public static array $byUser = [];

    /** @var array<int, TcpConnection> connection_id => TcpConnection, connected but not yet authenticated */
    public static array $pending = [];

    public static function add(string $userId, TcpConnection $connection): void {
        unset(self::$pending[$connection->id]);
        if (isset(self::$byUser[$userId]) && count(self::$byUser[$userId]) >= 5) {
            $connection->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Too many concurrent connections']]));
            $connection->close();
            return;
        }
        self::$byUser[$userId][$connection->id] = $connection;
    }

    public static function remove(TcpConnection $connection): void {
        unset(self::$pending[$connection->id]);
        self::detach($connection);
    }

    // BE-NIT-11: melepas koneksi dari user yang sekarang tercatat di koneksi itu. Dipanggil sebelum auth
    // ulang, supaya notifikasi user lama tidak sampai ke koneksi yang sudah dipakai user lain.
    public static function detach(TcpConnection $connection): void {
        $previous = $connection->authUserId ?? null;
        if ($previous !== null) {
            unset(self::$byUser[$previous][$connection->id]);
            if (empty(self::$byUser[$previous])) {
                unset(self::$byUser[$previous]);
            }
        }
        $connection->authUserId = null;
    }

    public static function send(string $userId, array $frame): void {
        foreach (self::$byUser[$userId] ?? [] as $connection) {
            $connection->send(json_encode($frame));
        }
    }
}

// Reads the account state from the daemon's MySQL handle. That handle lives as long as the process, so
// after MySQL's wait_timeout every query fails with "server has gone away". Retry once on a new handle;
// if that also fails the caller treats the auth service as unavailable (BE-NTF-04).
function wsAuthState(string $userId): ?array {
    try {
        return fetchAuthState(getConn(), $userId);
    } catch (Exception $e) {
        return fetchAuthState(getConn(true), $userId);
    }
}

// The device session behind the socket's token (app_session), with the same rules as requireAuth().
// Without it, a logged-out or single-device-revoked user kept receiving notifications until the socket closed (R2-BE-54).
function wsSessionAllowed(array $claims, int $token_version): bool {
    try {
        return sessionAllowsRequest(getConn(), $claims, $token_version);
    } catch (Exception $e) {
        return sessionAllowsRequest(getConn(true), $claims, $token_version);
    }
}

// pid/log files must live outside the repo — the repo dir's owner flips
// between deploys (`chown -R www-data`) and `git clean -fd` on every deploy
// would delete them anyway.
Worker::$pidFile = '/var/run/erp-notification-ws/ws-server.pid';
Worker::$logFile = '/var/log/erp-notification-ws/ws-server.log';

$wsWorker        = new Worker('websocket://127.0.0.1:' . WS_PORT);
$wsWorker->count = 1;
$wsWorker->name  = 'notification-ws';

$wsWorker->onConnect = function (TcpConnection $connection) {
    if (count(ConnectionRegistry::$pending) >= WS_PENDING_MAX) {
        $connection->close();
        return;
    }
    $connection->connectedAt = time();
    ConnectionRegistry::$pending[$connection->id] = $connection;
};

$wsWorker->onMessage = function (TcpConnection $connection, $data) {
    $message = json_decode($data, true);

    if (!is_array($message)) {
        $connection->send(json_encode(['event' => 'error', 'payload' => ['message' => 'Malformed message']]));
        return;
    }

    if (($message['type'] ?? '') === 'pong') {
        $connection->lastPing = time();
        return;
    }

    if (($message['type'] ?? '') === 'auth') {
        ConnectionRegistry::detach($connection); // BE-NIT-11: auth ulang tidak meninggalkan entri user lama
        try {
            $claims = JWT::decode((string)($message['token'] ?? ''));
        } catch (Exception $e) {
            $connection->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => $e->getMessage()]]));
            $connection->close();
            return;
        }

        $userId = $claims['user_id'] ?? null;
        if (!$userId) {
            $connection->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Token missing user_id']]));
            $connection->close();
            return;
        }

        // Same session rules as requireAuth(): account status, company status, token_version.
        try {
            $state = wsAuthState((string)$userId);
        } catch (Exception $e) {
            $connection->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Authentication service unavailable']]));
            $connection->close();
            return;
        }
        if (!isAuthStateValid($state, $claims) || !wsSessionAllowed($claims, (int)$state['token_version'])) {
            $connection->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Session is no longer valid. Please log in again.']]));
            $connection->close();
            return;
        }

        $connection->authUserId = $userId;
        $connection->tokenExp   = $claims['exp'] ?? null;
        $connection->tokenTv    = (int)($claims['tv'] ?? 0);
        $connection->tokenSid   = isset($claims['sid']) ? (string)$claims['sid'] : null;
        $connection->lastPing   = time();
        ConnectionRegistry::add($userId, $connection);
        $connection->send(json_encode(['event' => 'auth:ok', 'payload' => ['user_id' => $userId]]));
        return;
    }

    $connection->send(json_encode(['event' => 'error', 'payload' => ['message' => 'Unknown message type — send {"type":"auth","token":"..."} first']]));
};

$wsWorker->onClose = function (TcpConnection $connection) {
    ConnectionRegistry::remove($connection);
};

$wsWorker->onWorkerStart = function () {
    // Sockets that never authenticated are closed after WS_AUTH_TIMEOUT_SECONDS (checked every 5s).
    Timer::add(5, function () {
        $now = time();
        foreach (ConnectionRegistry::$pending as $conn) {
            if ($now - $conn->connectedAt >= WS_AUTH_TIMEOUT_SECONDS) {
                $conn->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Authentication timeout']]));
                $conn->close();
            }
        }
    });

    // Authenticated sockets: account re-check, token expiry, heartbeat (every 30s).
    Timer::add(30, function () {
        $now = time();
        foreach (ConnectionRegistry::$byUser as $user_id => $connections) {
            // One DB read per user per tick, not one per socket. A DB error keeps the sockets; the next tick retries.
            $state   = null;
            $dbOk    = true;
            try {
                $state = wsAuthState((string)$user_id);
            } catch (Exception $e) {
                $dbOk = false;
            }

            foreach ($connections as $conn) {
                // Suspended user, inactive company or revoked token: drop the socket (BE-NTF-04).
                try {
                    $session_ok = $dbOk && isAuthStateValid($state, ['tv' => $conn->tokenTv ?? 0])
                        && wsSessionAllowed(['sid' => $conn->tokenSid ?? null, 'user_id' => (string)$user_id], (int)$state['token_version']);
                } catch (Exception $e) {
                    $session_ok = true; // DB error: keep the socket, the next tick checks again (same rule as above)
                }
                if ($dbOk && !$session_ok) {
                    $conn->send(json_encode(['event' => 'auth:error', 'payload' => ['message' => 'Session is no longer valid. Please log in again.']]));
                    $conn->close();
                    continue;
                }
                if (isset($conn->tokenExp) && $now > $conn->tokenExp) {
                    $conn->close();
                    continue;
                }
                if (!isset($conn->lastPing) || $now - $conn->lastPing > 90) {
                    $conn->close();
                    continue;
                }
                $conn->send(json_encode(['event' => 'ping']));
            }
        }
    });

    // Without a secret nothing could be authenticated, so the publish socket stays closed (BE-NIT-14).
    if (WS_PUBLISH_SECRET === '') {
        Worker::log('WS_PUBLISH_SECRET is not set: publish socket not started, pushes will be skipped');
        return;
    }

    $publishSocket = stream_socket_server('tcp://127.0.0.1:' . WS_PUBLISH_PORT, $errno, $errstr);
    if (!$publishSocket) {
        Worker::log("Failed to bind publish socket on " . WS_PUBLISH_PORT . ": $errstr");
        return;
    }
    stream_set_blocking($publishSocket, false);

    Worker::$globalEvent->onReadable($publishSocket, function ($publishSocket) {
        $client = @stream_socket_accept($publishSocket, 0);
        if (!$client) return;
        stream_set_blocking($client, false);

        // The publisher (pushWebSocketEvent) writes newline-terminated JSON lines and closes. Collect bytes
        // until EOF so a payload longer than one read is not cut off (BE-NTF-04).
        $buffer = '';
        Worker::$globalEvent->onReadable($client, function ($client) use (&$buffer) {
            if ($buffer === null) return; // already handled and closed
            $chunk = @fread($client, 8192);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
            }
            if (!feof($client) && strlen($buffer) <= WS_PUBLISH_MAX_BYTES) {
                return; // wait for more bytes or EOF
            }

            if (strlen($buffer) > WS_PUBLISH_MAX_BYTES) {
                Worker::log('Publish payload over ' . WS_PUBLISH_MAX_BYTES . ' bytes dropped');
            } else {
                foreach (explode("\n", trim($buffer)) as $line) {
                    if ($line === '') continue;
                    $message = json_decode($line, true);
                    // Every line must carry the shared secret; anything else is dropped without being forwarded (BE-NIT-14).
                    if (!is_array($message) || !isset($message['secret']) || !is_string($message['secret'])
                        || !hash_equals(WS_PUBLISH_SECRET, $message['secret'])) {
                        Worker::log('Publish line rejected: missing or invalid secret');
                        continue;
                    }
                    if (isset($message['user_id'], $message['event'])) {
                        ConnectionRegistry::send((string)$message['user_id'], [
                            'event'   => $message['event'],
                            'payload' => $message['payload'] ?? null,
                        ]);
                    }
                }
            }

            $buffer = null;
            Worker::$globalEvent->offReadable($client);
            @fclose($client);
        });
    });
};

Worker::runAll();
