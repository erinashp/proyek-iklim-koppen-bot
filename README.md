# Proyek Iklim Köppen Bot

Aplikasi pembelajaran klasifikasi iklim Köppen berbasis Laravel, Inertia, dan React. Aplikasi menyediakan alur siswa, guru, dan admin, termasuk materi pembelajaran, tantangan, progres modul, profil, dan upload gambar.

## Kebutuhan lokal

- PHP 8.3 atau lebih baru
- Composer 2
- Node.js 22
- PostgreSQL
- Ekstensi PHP yang dibutuhkan test: PDO SQLite, PDO PostgreSQL, dan GD

## Menjalankan aplikasi

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
```

Atur koneksi PostgreSQL pada `.env`, lalu jalankan:

```bash
php artisan migrate
npm run build
composer run dev
```

Jangan commit `.env`, password database, atau webhook deployment.

## Test dan build

Build frontend harus tersedia sebelum feature test yang merender halaman Inertia:

```bash
npm run build
php artisan test --compact
```

Format file PHP yang berubah:

```bash
vendor/bin/pint --dirty --format agent
```

## Deployment

- Deployment utama Docker, GHCR, Dokploy, PostgreSQL, dan persistent local storage: [`docs/DEPLOYMENT_DOKPLOY.md`](docs/DEPLOYMENT_DOKPLOY.md)
- Deployment Vercel dan Supabase lama untuk rollback sementara: [`docs/DEPLOYMENT_VERCEL_SUPABASE.md`](docs/DEPLOYMENT_VERCEL_SUPABASE.md)

Workflow GitHub Actions:

- Pull request dan push ke `main`: install, build, dan test.
- Tag `v*`: test, build image GHCR, menunggu approval environment `production`, lalu memicu webhook Dokploy.

Konfigurasi Vercel/Supabase lama jangan dihapus sebelum deployment baru, migrasi data, backup, dan restore drill selesai diverifikasi.
