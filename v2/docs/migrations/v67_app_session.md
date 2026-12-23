# v67: app_session (daftar sesi aktif, BE-CORE-24)

Tabel untuk daftar perangkat yang sedang login dan logout satu perangkat. Tiap login membuat satu baris, dan token membawa `session_id` sebagai claim `sid`.

Jalankan di database **core** (`movira_core_{env}`), sebelum deploy.

```sql
CREATE TABLE IF NOT EXISTS app_session (
  session_id    VARCHAR(64)  NOT NULL PRIMARY KEY,
  user_id       VARCHAR(64)  NOT NULL,
  app_id        VARCHAR(64)  NOT NULL,
  token_version INT          NOT NULL DEFAULT 0,
  ip_address    VARCHAR(45)  NULL,
  user_agent    VARCHAR(500) NULL,
  created_at    DATETIME     NOT NULL,
  last_seen_at  DATETIME     NOT NULL,
  expires_at    DATETIME     NOT NULL,
  revoked_at    DATETIME     NULL,
  INDEX idx_app_session_user (user_id, app_id, revoked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

## Verifikasi setelah migrasi

1. Login password dan SSO: muncul satu baris baru di `app_session` dengan `expires_at` sekitar 10 jam ke depan.
2. `GET /api/v2/account/sessions` mengembalikan daftar, dengan `is_current: true` pada perangkat yang dipakai.
3. `DELETE /api/v2/account/sessions/{session_id}` mematikan perangkat itu. Request berikutnya dari token perangkat tersebut dijawab 401 "Session is no longer valid", sementara perangkat lain tetap berjalan.
4. Ganti password atau `POST /account/logout` membuat semua sesi lama tidak aktif (lewat `token_version`, tanpa menulis ke tabel ini).

## Catatan

- Token yang diterbitkan sebelum migrasi tidak punya `sid`. Token itu tetap berlaku sampai `exp` (dan tetap kena `token_version`), tetapi tidak muncul di daftar. Setelah 10 jam semuanya sudah berganti.
- `last_seen_at` di-update paling sering 5 menit sekali per sesi, supaya tidak menulis tiap request.
