# Aluria Schema Addendum — v79: `notification_outbox` (antrean WhatsApp)

**Tujuan.** Menutup BE-NTF-02 di `CODE_REVIEW_2026-12-22.md`. Sebelumnya, `notify()` memanggil WAHA (timeout 10 detik per penerima) setelah response dikirim. Sekarang request hanya menulis baris ke tabel ini. Worker CLI (`v2/notification/outbox-worker.php`) yang mengirim.

- Baris `notification_delivery` untuk WhatsApp tetap dibuat saat notifikasi dibuat, dengan status `queued`. Worker memperbarui statusnya menjadi `sent`, `failed`, atau tetap `queued` selama masih ada percobaan ulang.
- `payload` menyimpan isi pesan dan konteks yang dibutuhkan worker. Token approval dibuat saat worker mengirim, bukan saat request.
- Percobaan ulang: maksimal 5 kali dengan jeda 1, 5, 15, 60 menit.
- Baris yang macet di `processing` lebih dari 10 menit dikembalikan ke `pending` oleh worker.

**Deploy migrasi ini sebelum kode.** Tanpa tabel ini, insert outbox gagal dan pesan WhatsApp tidak terkirim (error dicatat di log).

## DDL (APP_SCHEMA)

```sql
CREATE TABLE IF NOT EXISTS <APP_SCHEMA>.notification_outbox (
  id                 VARCHAR(50)  NOT NULL,
  company_id         VARCHAR(50)  NOT NULL,
  notification_id    VARCHAR(50)  NOT NULL,
  delivery_id        VARCHAR(50)  NOT NULL,
  channel            ENUM('whatsapp') NOT NULL DEFAULT 'whatsapp',
  recipient_user_id  VARCHAR(50)  NOT NULL,
  recipient_phone    VARCHAR(20)  NOT NULL,
  payload            JSON         NOT NULL,
  status             ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
  attempts           INT          NOT NULL DEFAULT 0,
  next_attempt_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at          DATETIME     NULL,
  last_error         TEXT         NULL,
  sent_at            DATETIME     NULL,
  created_by         VARCHAR(50)  NOT NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_outbox_due (status, next_attempt_at),
  KEY idx_outbox_delivery (delivery_id),
  KEY idx_outbox_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

**Verifikasi:**

```sql
SELECT status, COUNT(*) FROM <APP_SCHEMA>.notification_outbox GROUP BY status;
```
