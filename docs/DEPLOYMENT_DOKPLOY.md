# Deployment Docker, Dokploy, PostgreSQL, dan local storage

Jalur deployment ini ditujukan untuk satu VPS berkapasitas rendah. Aplikasi memakai PostgreSQL dan direktori upload persisten di host; MinIO/S3 tidak diperlukan.

Konfigurasi Vercel/Supabase lama tetap dipertahankan sampai deployment baru, migrasi data, backup, dan restore selesai diverifikasi.

## Arsitektur

- Pull request dan push ke `main` menjalankan build serta test.
- Tag `v*` membangun image dan mendorongnya ke GitHub Container Registry (GHCR).
- Release production diserialkan agar tag berikutnya tidak menimpa `latest` saat migration/approval tertunda.
- PostgreSQL berjalan sebagai service `database` dalam Compose yang sama dan hanya dapat diakses melalui network internal.
- Data PostgreSQL disimpan pada host VPS, default `/opt/koppen/postgres`.
- Upload disimpan pada host VPS, default `/opt/koppen/uploads`, dan dipasang ke `storage/app/public` di container.
- Container dapat diganti tanpa menghapus database atau upload selama kedua direktori host dipertahankan.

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
| `POSTGRES_DATA_PATH` | Tidak | Direktori data PostgreSQL; default `/opt/koppen/postgres` |
| `POSTGRES_DB` | Tidak | Nama database; default `koppen` |
| `POSTGRES_USER` | Tidak | User database aplikasi; default `koppen` |
| `POSTGRES_PASSWORD` | Ya | Password kuat untuk PostgreSQL |

Upload memakai `UPLOAD_DISK=public` dan dibaca melalui route Laravel yang memerlukan autentikasi. `storage:link` tidak diperlukan untuk alur upload aplikasi saat ini.

Aplikasi terhubung ke hostname internal `database:5432`; port PostgreSQL tidak dipublikasikan. Compose membatasi `max_connections` menjadi 30 agar lebih sesuai untuk VPS kecil.

## Persiapan persistent storage VPS

Compose memasang `${UPLOADS_PATH}` ke aplikasi dan `${POSTGRES_DATA_PATH}` ke PostgreSQL. Entrypoint masing-masing container mengatur kebutuhan direktori internalnya.

Direktori dapat disiapkan manual:

```bash
sudo mkdir -p /opt/koppen/uploads /opt/koppen/postgres /opt/backups
sudo chmod 750 /opt/koppen/uploads /opt/koppen/postgres /opt/backups
```

Jangan menaruh database atau upload pada filesystem sementara. Kedua direktori harus masuk kebijakan backup VPS.

## Urutan instalasi pertama

1. Siapkan direktori persistent dan isi `POSTGRES_PASSWORD` pada environment Dokploy.
2. Deploy Compose dengan image immutable terbaru tanpa mengarahkan traffic publik dahulu.
3. Buka terminal container aplikasi dan jalankan:

   ```bash
   php artisan migrate --force
   php artisan migrate:status
   ```

4. Tambahkan domain HTTPS ke service `app` port `80`.
5. Periksa `/up`, login, role, upload gambar, pembacaan gambar, dan redirect HTTPS.
6. Setelah stabil, konfigurasi environment approval dan webhook GitHub.

Database migration tidak dijalankan otomatis saat container startup. Langkah di atas hanya untuk instalasi baru tanpa data lama. Deployment yang sudah memakai Supabase harus mengikuti prosedur cutover di bawah.

## Urutan release berikutnya

1. Pastikan backup PostgreSQL dan upload terbaru tersedia.
2. Jalankan migration satu kali memakai image immutable release baru.
3. Cocokkan tag/digest image dengan output workflow.
4. Approve GitHub Environment `production`.
5. Dokploy menarik `latest` dan mengganti container aplikasi.
6. Jika aplikasi gagal, ubah `IMAGE_TAG` ke versi immutable sebelumnya dan redeploy dengan compose/local volume yang sama. Gunakan forward-recovery untuk database; jangan rollback migration tanpa pemeriksaan dan backup. Jangan menganggap konfigurasi Vercel/Supabase lama dapat menjalankan revisi terbaru karena adapter S3 sudah dihapus.

## Migrasi PostgreSQL dari Supabase

Jangan menjalankan instalasi kosong bila akun, progres, atau data aplikasi lama harus dipertahankan.

1. Inventory tabel dan extension pada schema aplikasi. Jangan menyalin schema internal Supabase yang tidak dipakai aplikasi.
2. Uji dump/restore pada target staging terlebih dahulu:

   ```bash
   pg_dump "$SOURCE_DB_URL" \
     --format=custom \
     --no-owner \
     --no-acl \
     --schema=public \
     --file=application.dump
   ```

3. Salin dump ke VPS. Restore ke database target kosong melalui container PostgreSQL:

   ```bash
   cat application.dump | docker exec -i <database-container> pg_restore \
     --username=koppen \
     --dbname=koppen \
     --no-owner \
     --no-acl \
     --exit-on-error
   ```

4. Jalankan pending migration pada container aplikasi:

   ```bash
   php artisan migrate --force
   ```

5. Sebelum cutover final, aktifkan maintenance/write freeze pada aplikasi lama, ambil dump final, dan lakukan final synchronization file.
6. Bandingkan jumlah record tabel utama, foreign key, akun/role, progres siswa, serta referensi path upload.
7. Pindahkan traffic hanya setelah database dan file lolos rekonsiliasi. Pertahankan source Supabase dalam keadaan read-only sampai sign-off dan restore target terbukti.

Jika `POSTGRES_USER` atau `POSTGRES_DB` diubah, sesuaikan command. Restore ke database berisi data dapat menimpa atau menggandakan data; gunakan target kosong atau prosedur restore yang telah diuji.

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

Backup database dan upload harus diambil sebagai satu pasangan konsisten. Untuk snapshot cutover, aktifkan write freeze sebelum membuat keduanya.

Simpan backup di server atau provider berbeda dari VPS aplikasi. Contoh arsip lokal sementara:

```bash
sudo tar -czf /opt/backups/koppen-uploads-$(date +%F).tar.gz -C /opt/koppen/uploads .
```

Setelah itu salin arsip ke lokasi offsite menggunakan `rclone`, `rsync`, atau sistem backup VPS. Arsip pada VPS yang sama bukan backup yang cukup.

## Backup PostgreSQL

Cari nama container service `database` pada Dokploy/Docker, lalu jalankan dari host VPS:

```bash
docker exec <database-container> pg_dump \
  --username=koppen \
  --dbname=koppen \
  --format=custom \
  --no-owner \
  --no-acl > /opt/backups/koppen-$(date +%F).dump
```

Jika `POSTGRES_USER` atau `POSTGRES_DB` diubah, sesuaikan command. Salin dump ke lokasi offsite dan uji restore pada database sementara bersama arsip upload dari waktu yang sama. Backup dianggap belum terbukti sampai restore drill berhasil.

Mengubah `POSTGRES_PASSWORD` pada environment setelah volume database terbentuk tidak otomatis mengubah password role PostgreSQL. Rotasi memerlukan `ALTER ROLE`, lalu pembaruan environment aplikasi secara terkoordinasi.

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
