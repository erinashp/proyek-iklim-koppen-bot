# Deployment Docker, Dokploy, PostgreSQL, dan local storage

Jalur deployment ini ditujukan untuk satu VPS berkapasitas rendah. Aplikasi memakai PostgreSQL dan direktori upload persisten di host; MinIO/S3 tidak diperlukan.

Konfigurasi Vercel/Supabase lama tetap dipertahankan sampai deployment baru, migrasi data, backup, dan restore selesai diverifikasi.

## Arsitektur

- Pull request dan push ke `main` menjalankan build serta test.
- Tag `v*` membangun image dan mendorongnya ke GitHub Container Registry (GHCR).
- Release production diserialkan agar tag berikutnya tidak menimpa `latest` saat migration/approval tertunda.
- PostgreSQL berjalan sebagai service Dokploy terpisah.
- Upload disimpan pada host VPS, default `/opt/koppen/uploads`, dan dipasang ke `storage/app/public` di container.
- Container aplikasi tidak menyimpan data penting selain melalui mount tersebut.

## GitHub configuration

Workflow memakai `GITHUB_TOKEN` untuk GHCR. Buat GitHub Environment `production`, aktifkan required reviewer, lalu tambahkan environment secret:

- `DOKPLOY_WEBHOOK_URL`: redeploy webhook aplikasi dari Dokploy.

Reviewer hanya menyetujui deployment setelah migration image immutable berhasil dan backup terkonfirmasi.

## Dokploy configuration

Gunakan `docker-compose.dokploy.yml` dan isi environment tanpa menyimpan secret di Git.

### Image

| Variable | Keterangan |
| --- | --- |
| `IMAGE_NAME` | Contoh: `ghcr.io/owner/repository` |
| `IMAGE_TAG` | Gunakan tag immutable untuk instalasi/rollback; gunakan `latest` setelah automatic deployment siap |

Jika package GHCR private, tambahkan registry credential dengan token `read:packages`.

### Application

| Variable | Wajib | Keterangan |
| --- | --- | --- |
| `APP_KEY` | Ya | Hasil `php artisan key:generate --show` |
| `APP_URL` | Ya | URL HTTPS publik |
| `TRUSTED_PROXIES` | Tidak | Default `*`; batasi ke proxy IP/CIDR jika topologi memungkinkan |
| `LOG_LEVEL` | Tidak | Default `warning` |
| `UPLOADS_PATH` | Tidak | Direktori host; default `/opt/koppen/uploads` |

Upload memakai `UPLOAD_DISK=public` dan dibaca melalui route Laravel yang memerlukan autentikasi. `storage:link` tidak diperlukan untuk alur upload aplikasi saat ini.

### PostgreSQL

| Variable | Wajib | Keterangan |
| --- | --- | --- |
| `DB_URL` | Ya | PostgreSQL connection URL aplikasi |
| `DB_SSLMODE` | Tidak | `prefer` untuk jaringan internal; `require` bila endpoint menyediakan TLS |

Gunakan user database khusus aplikasi, bukan superuser PostgreSQL.

## Persiapan storage VPS

Compose memasang `${UPLOADS_PATH}` ke `/var/www/html/storage/app/public`. Entrypoint container membuat direktori dan memperbaiki ownership saat startup.

Direktori dapat disiapkan manual:

```bash
sudo mkdir -p /opt/koppen/uploads
sudo chmod 750 /opt/koppen/uploads
```

Jangan memasang direktori upload dari filesystem sementara.

## Urutan instalasi pertama

1. Buat PostgreSQL dan direktori upload.
2. Deploy image immutable, misalnya `v0.1.1`, tanpa mengarahkan traffic publik dahulu.
3. Buka terminal container aplikasi dan jalankan:

   ```bash
   php artisan migrate --force
   php artisan migrate:status
   ```

4. Tambahkan domain HTTPS ke service `app` port `80`.
5. Periksa `/up`, login, role, upload gambar, pembacaan gambar, dan redirect HTTPS.
6. Setelah stabil, konfigurasi environment approval dan webhook GitHub.

Database migration tidak dijalankan otomatis saat container startup.

## Urutan release berikutnya

1. Pastikan backup PostgreSQL dan upload terbaru tersedia.
2. Jalankan migration satu kali memakai image immutable release baru.
3. Cocokkan tag/digest image dengan output workflow.
4. Approve GitHub Environment `production`.
5. Dokploy menarik `latest` dan mengganti container aplikasi.
6. Jika aplikasi gagal, ubah `IMAGE_TAG` ke versi immutable sebelumnya dan redeploy dengan compose/local volume yang sama. Gunakan forward-recovery untuk database; jangan rollback migration tanpa pemeriksaan dan backup. Jangan menganggap konfigurasi Vercel/Supabase lama dapat menjalankan revisi terbaru karena adapter S3 sudah dihapus.

## Migrasi file dari Supabase Storage

Pertahankan struktur object relatif, terutama:

- `profiles/...`
- `challenge/...`

Prosedur aman:

1. Lakukan initial copy dari bucket Supabase ke `/opt/koppen/uploads`.
2. Aktifkan maintenance/write freeze pada aplikasi lama.
3. Jalankan final synchronization.
4. Bandingkan jumlah file, total ukuran, dan sample hash.
5. Pastikan pemilik container dapat membaca file, lalu uji route `/uploads/...` melalui akun yang sudah login.
6. Jangan hapus source Supabase sebelum rekonsiliasi dan backup target selesai.

## Backup upload

Simpan backup di server atau provider berbeda dari VPS aplikasi. Contoh arsip lokal sementara:

```bash
sudo tar -czf /opt/backups/koppen-uploads-$(date +%F).tar.gz -C /opt/koppen/uploads .
```

Setelah itu salin arsip ke lokasi offsite menggunakan `rclone`, `rsync`, atau sistem backup VPS. Arsip pada VPS yang sama bukan backup yang cukup.

## Backup PostgreSQL

```bash
pg_dump "$DB_URL" --format=custom --no-owner --no-acl --file=koppen-$(date +%F).dump
```

Uji restore pada database sementara. Backup dianggap belum terbukti sampai restore drill berhasil.

## Smoke check

```bash
curl --fail --silent https://example.com/up
curl --head https://example.com/login/
```

Periksa juga:

- login dan isolasi role siswa/guru/admin;
- data tersimpan pada PostgreSQL target;
- upload tetap tersedia setelah container diredeploy;
- redirect, URL, dan cookie menggunakan HTTPS;
- log tidak memuat password atau connection URL;
- kapasitas disk dan umur backup dipantau.
