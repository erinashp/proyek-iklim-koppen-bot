# Deployment Docker, Dokploy, PostgreSQL, dan object storage

Dokumen ini adalah jalur deployment baru. Konfigurasi Vercel/Supabase lama tetap dipertahankan sampai deployment baru dan migrasi data selesai diverifikasi.

## Arsitektur

- GitHub Actions menguji aplikasi pada pull request dan push ke `main`.
- Tag `v*` membangun image dan mendorongnya ke GitHub Container Registry (GHCR).
- Release production diserialkan; tag berikutnya menunggu sampai release aktif selesai agar tidak menimpa `latest` saat approval tertunda.
- Job production menunggu approval pada GitHub Environment, lalu webhook `DOKPLOY_WEBHOOK_URL` memicu Dokploy.
- PostgreSQL dan object storage S3-compatible, seperti MinIO, dikelola sebagai service terpisah di Dokploy.
- Container aplikasi tidak menyimpan data persisten.

## GitHub configuration

Workflow memakai `GITHUB_TOKEN` bawaan untuk GHCR. Buat GitHub Environment bernama `production`, aktifkan required reviewer, lalu tambahkan secret berikut pada environment tersebut:

- `DOKPLOY_WEBHOOK_URL`: webhook deployment aplikasi dari Dokploy.

Reviewer hanya menyetujui job production setelah migration image immutable pada workflow tersebut berhasil dan backup terkonfirmasi. Cocokkan tag serta digest pada output job build/deploy. Tanpa environment protection, tag dapat langsung memicu webhook dan gate release tidak aman.

Buat release dengan tag, misalnya:

```bash
git tag v1.0.0
git push origin v1.0.0
```

Push tag adalah tindakan remote dan harus dilakukan manual oleh pemilik repository.

## Dokploy configuration

Gunakan `docker-compose.dokploy.yml`. Isi environment tanpa menyimpan nilainya di Git.

### Image

| Variable | Keterangan |
| --- | --- |
| `IMAGE_NAME` | Contoh: `ghcr.io/owner/repository` |
| `IMAGE_TAG` | Gunakan `latest` bila webhook harus otomatis menarik release terbaru; workflow tetap menerbitkan tag immutable seperti `1.0.0` untuk rollback |

Jika package GHCR private, konfigurasi registry credential pada Dokploy. Untuk rollback, ubah `IMAGE_TAG` ke versi immutable sebelumnya lalu redeploy.

### Application

| Variable | Wajib | Keterangan |
| --- | --- | --- |
| `APP_KEY` | Ya | Hasil `php artisan key:generate --show` |
| `APP_URL` | Ya | URL HTTPS publik |
| `TRUSTED_PROXIES` | Tidak | Default `*` di compose; batasi ke proxy IP/CIDR bila topologi memungkinkan |
| `LOG_LEVEL` | Tidak | Default `warning` |

### PostgreSQL

| Variable | Wajib | Keterangan |
| --- | --- | --- |
| `DB_URL` | Ya | PostgreSQL connection URL untuk aplikasi |
| `DB_SSLMODE` | Tidak | `prefer` untuk jaringan internal; gunakan `require` bila koneksi memang menyediakan TLS |

Gunakan user database khusus aplikasi dengan hak minimum pada database aplikasi. Jangan gunakan superuser PostgreSQL untuk runtime.

### Object storage

| Variable | Wajib | Keterangan |
| --- | --- | --- |
| `AWS_ACCESS_KEY_ID` | Ya | Access key khusus aplikasi |
| `AWS_SECRET_ACCESS_KEY` | Ya | Secret key khusus aplikasi |
| `AWS_DEFAULT_REGION` | Tidak | Default `us-east-1` |
| `AWS_BUCKET` | Ya | Bucket upload aplikasi |
| `AWS_ENDPOINT` | Ya | Endpoint internal S3-compatible |
| `AWS_URL` | Tidak | Base URL publik bila object disajikan langsung; kosong aman untuk route Laravel |
| `AWS_USE_PATH_STYLE_ENDPOINT` | Tidak | Default `true`, biasanya diperlukan MinIO |

Credential object storage hanya boleh memiliki akses ke bucket aplikasi. Bucket tidak perlu public karena file dibaca melalui route Laravel yang memerlukan autentikasi.

## Urutan release

Database migration tidak dijalankan otomatis saat setiap container mulai.

1. Pastikan backup database terbaru tersedia.
2. Tarik image immutable baru di staging.
3. Jalankan satu migrator menggunakan image dan environment production yang sama:

   ```bash
   php artisan migrate --force
   ```

4. Cocokkan tag/digest image yang dimigrasikan dengan output workflow. Jika migration berhasil, approve GitHub Environment `production`. Workflow kemudian memanggil webhook Dokploy dan service dengan `IMAGE_TAG=latest` menarik release yang sama. Concurrency workflow mencegah release berikutnya menimpa `latest` selama approval tertunda.
5. Periksa `/up`, login, role utama, upload/read gambar, dan redirect HTTPS.
6. Jika aplikasi gagal, ubah `IMAGE_TAG` ke versi immutable sebelumnya dan redeploy. Schema database menggunakan forward-recovery; jangan menjalankan `migrate:rollback` di production tanpa pemeriksaan migration dan backup.

Hindari menjalankan lebih dari satu migrator bersamaan. Approval environment adalah gate operasional; GitHub Actions tidak memiliki akses database dan tidak dapat membuktikan migration dari workflow ini.

## Migrasi dari Supabase

Jangan menonaktifkan atau menghapus source sebelum rekonsiliasi selesai.

### PostgreSQL

1. Inventory schema, extension, dan tabel yang benar-benar dipakai aplikasi. Jangan mengasumsikan seluruh schema/extension internal Supabase tersedia pada PostgreSQL target.
2. Uji export/restore schema aplikasi pada database staging kosong menggunakan client PostgreSQL yang kompatibel. Contoh berikut harus diberi opsi `--schema` atau `--table` sesuai hasil inventory:

   ```bash
   pg_dump "$SOURCE_DB_URL" --format=custom --no-owner --no-acl --schema=public --file=application.dump
   pg_restore --dbname="$TARGET_DB_URL" --no-owner --no-acl --exit-on-error application.dump
   ```

3. Sebelum cutover final, aktifkan maintenance/write freeze pada aplikasi source.
4. Ambil dump final setelah write freeze dan restore ke target kosong/terkontrol.
5. Jalankan `php artisan migrate:status` menggunakan target database.
6. Bandingkan jumlah record tabel utama, foreign key, dan sample login/role sebelum memindahkan traffic.

### Object storage

Gunakan tool yang mendukung S3, misalnya MinIO Client (`mc`), dengan alias source dan target yang dikonfigurasi di luar repository:

```bash
mc mirror --overwrite source/uploads target/uploads
```

Lakukan initial mirror sebelum maintenance window. Setelah write freeze source aktif, jalankan final mirror, lalu bandingkan jumlah object, total ukuran, dan hash/sample file sebelum memindahkan traffic. Jalankan ulang untuk memastikan proses idempotent. Jangan menyalin access key ke script atau log CI.

## Backup dan restore

Minimum operasional:

- PostgreSQL: backup otomatis harian, retention yang disepakati, salinan di lokasi berbeda dari volume database.
- Object storage: versioning atau replication/backup bucket, serta monitoring kapasitas disk.
- Restore drill: restore PostgreSQL ke database sementara dan object storage ke bucket sementara, lalu jalankan smoke test aplikasi.

Backup dianggap belum terbukti sampai restore drill berhasil. Catat waktu backup, hasil restore, dan pemilik operasionalnya di sistem operasi/deployment, bukan dalam secret repository.

## Smoke check

Setelah staging atau production deploy:

```bash
curl --fail --silent https://example.com/up
curl --head https://example.com/login/
```

Lanjutkan pemeriksaan manual:

- registrasi/login sesuai kebijakan environment;
- akun siswa, guru, dan admin tetap terisolasi;
- query database tersimpan di PostgreSQL target;
- upload dan pembacaan gambar memakai bucket target;
- redirect dari URL trailing slash tetap memakai HTTPS;
- URL dan cookie menggunakan HTTPS;
- log tidak memuat credential atau connection URL.
