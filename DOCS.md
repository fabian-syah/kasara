# Dokumentasi Proyek — Kasara (APEX POS)

## 1. Tentang Proyek

**Kasara** (juga dikenal sebagai **APEX POS** pada konfigurasi internal) adalah sistem **Point of Sale (POS)**, manajemen inventaris, dan operasional ritel **multi-cabang** yang dirancang khusus untuk bisnis ritel gadget/smartphone (HP & produk non-HP/aksesori).

Sistem ini menangani alur bisnis ujung-ke-ujung:
- **Kasir & Penjualan**: transaksi penjualan reguler, DP (uang muka), pelunasan DP, refund/pembatalan, tukar tambah (*trade-in*), tukar unit, *downgrade*, angkat barang, serta penjualan kanal toko online.
- **Pelacakan Unit & IMEI**: pencatatan stok masuk/keluar berbasis IMEI, koreksi IMEI, hingga riwayat pergerakan unit.
- **Operasional Multi-Cabang & Gudang**: transfer stok antar cabang/gudang, penanganan transfer gagal, *stock opname*, *stock balancing*, hingga *leaderboard* performa cabang (*Branch League*).
- **Kontrol, Audit & Keamanan**: pemeriksaan keamanan (*security scan* QR), audit penjualan/profit/stok, reset PIN transaksi, dan pelacakan aktivitas pengguna.

---

## 2. Arsitektur Sistem

Proyek ini menggunakan arsitektur **decoupled (terpisah)** dalam satu repositori (*monorepo*):

1. **Backend API (`backend/`)** — RESTful API berbasis **Laravel 12** yang dijalankan di atas **Laravel Octane (FrankenPHP)** untuk performa tinggi, dilengkapi **Laravel Reverb** (WebSocket server) dan **Queue Worker** di dalam container Docker.
2. **Frontend SPA (`frontend/`)** — *Single Page Application* berbasis **Vue 3** dan **Vite**, berkomunikasi dengan backend melalui **Axios** (autentikasi Bearer Token / Laravel Sanctum + header konteks cabang `X-Branch-ID`) serta **Laravel Echo + Pusher JS** untuk pembaruan *realtime*.
3. **Database & Cache (`docker-compose.yml`)** — **PostgreSQL 16** sebagai basis data utama (disertai container *auto-backup* `pg_dump` harian) dan **Redis** untuk *cache*, *session*, dan *queue*.

---

## 3. Tech Stack

### Backend (`backend/`)
| Lapisan | Teknologi | Keterangan |
|---|---|---|
| Bahasa & Runtime | **PHP 8.2+ / 8.4** (FrankenPHP Alpine) | Ekstensi `pdo_pgsql`, `pgsql`, `redis`, `pcntl`, `intl`, `gd`, `zip`, `bcmath`, `exif`, OPcache + JIT |
| Framework | **Laravel 12** (`laravel/framework ^12.0`) | Pola Controller → Service Layer (`ServiceLayerProvider` singleton) → Eloquent Model |
| Application Server | **Laravel Octane (`^2.13`) + FrankenPHP** | 4 worker (`FRANKENPHP_CONFIG="worker_count=4"`), port `8000` |
| Realtime / WebSocket | **Laravel Reverb (`^1.7`)** | WebSocket server pada port `8080` |
| Autentikasi | **Laravel Sanctum (`^4.3`)** | Token API & proteksi endpoint |
| Role & Permission | **Spatie Laravel Permission (`^6.24`)** | RBAC multi-role |
| Ekspor Data | **Maatwebsite Excel (`^1.1`)** | Ekspor laporan penjualan & mutasi stok ke spreadsheet |
| Dokumentasi API | **Dedoc Scramble (`dedoc/scramble`)** | Generator dokumentasi OpenAPI otomatis |
| Testing & Dev Tools | **PHPUnit 11.5**, **Laravel Pint**, **Laravel Pail**, **Mockery**, **Faker** | Pengujian, *code style*, dan *log tailing* |

### Frontend (`frontend/`)
| Lapisan | Teknologi | Keterangan |
|---|---|---|
| Framework | **Vue 3 (`^3.5.24`)** | Composition API & `<script setup>` |
| Build Tool | **Vite (`^7.2.4`)** + `@vitejs/plugin-vue` | Bundling terpecah (*manualChunks*), kompatibel dengan *strict CSP* |
| State Management | **Pinia (`^3.0.4`)** | Store `auth`, `cart`, `inventory`, `theme` |
| Routing | **Vue Router 4 (`^4.6.4`)** | Navigasi SPA dengan *route guard* berbasis role/permission |
| Styling & UI | **Tailwind CSS v4 (`^4.1.18`)**, **Lucide Vue Next (`^0.563.0`)** | Utility-first CSS & ikon |
| HTTP Client | **Axios (`^1.13.4`)** | Interceptor token, `X-Branch-ID`, dan penanganan error `401/403/422/500` |
| Grafik & Analitik | **Chart.js (`^4.5.1`)**, **vue-chartjs (`^5.3.3`)** | Visualisasi laporan penjualan & performa |
| QR / Barcode | **html5-qrcode (`^2.3.8`)**, **qrcode (`^1.5.4`)** | Pemindaian kamera & pembuatan QR code |
| OCR | **Tesseract.js (`^7.0.0`)** | Pembacaan teks/struk di sisi klien via Web Worker |
| Nota & Ekspor Gambar/PDF | **jsPDF (`^4.2.1`)**, **html2canvas (`^1.4.1`)**, **html-to-image (`^1.11.13`)** | Cetak/unduh nota transaksi & transfer |
| Realtime Client | **Laravel Echo (`^2.3.4`)**, **Pusher JS (`^8.5.0`)** | Koneksi WebSocket ke Laravel Reverb (diaktifkan via `VITE_ENABLE_REVERB=true`) |

### Infrastruktur & Keamanan
- **Containerization**: Docker & Docker Compose (`backend`, `db`, `redis`, `db-backup`).
- **Database**: **PostgreSQL 16 Alpine** (`apex_pos`), lengkap dengan backup otomatis harian (`pg_dump -Fc`, retensi 7 file terakhir).
- **Cache / Queue / Session**: **Redis Alpine** (`maxmemory 128mb`, `allkeys-lru`, `appendonly yes`).
- **Keamanan & CSP**: Middleware `SecurityHeaders`, *rate-limiting* login (`throttle:login`), verifikasi password & PIN transaksi, serta konfigurasi Vite yang bebas `eval()` dan inline script agar kompatibel dengan `Content-Security-Policy`.

---

## 4. Fitur & Modul Utama

1. **Kasir & Transaksi Penjualan**
   - POS (`POS.vue`), pembuatan penjualan bertahap (`CreateSale.vue`), pengecekan penjualan (`CheckSales.vue`).
   - Kategori transaksi lengkap: DP (`DpForm`), pelunasan DP (`PelunasanDpForm`), refund (`RefundForm`), refund DP (`RefundDpForm`), tukar tambah (`TukarTambahForm`), tukar unit (`TukarUnitForm`), *downgrade* (`DowngradeForm`), angkat barang (`AngkatBarangForm`), dan penjualan online toko (`PenjualanOnlineTokoForm`).
   - Kustomisasi & cetak nota (`CustomNota.vue`, `NotaSettings.vue`, `ReceiptModal.vue`), serta halaman nota publik (`PublicReceiptController`) dan berbagi via WhatsApp (`WhatsAppShareController`).

2. **Inventaris, Gudang & Transfer**
   - Stok masuk (`StockIn`), stok keluar (`StockOut`), riwayat input gagal, dan pelacakan stok/IMEI (`TrackStock`, `ImeiHistory`, `ImeiCorrectionController`).
   - Transfer masuk/keluar antar cabang/gudang serta penanganan transfer gagal (`FailedTransfers`).
   - *Stock Opname* (`StockOpnameRun`, `StockOpnameHistory`), retur barang (`ReturItems`), analisis stok & produk terjual (`StockAnalysis`, `SoldProductsAnalysis`), serta *Download Center* untuk ekspor data.

3. **Multi-Cabang, Distributor & Toko Online**
   - Manajemen cabang (`branches`), gudang (`warehouses`), distributor (`distributor`), dan master data (kategori, brand, tipe produk, warna, harga bertingkat, metode pembayaran, channel, lokasi).
   - Modul Toko Online & Shopee (`online-shop`: analitik, *order scan*, riwayat Shopee, *monitoring* stok online).

4. **Audit, Balancing & Keamanan**
   - Audit penjualan, profit, stok masuk/keluar, transfer, analisis cabang, dan reset PIN (`audit/`).
   - *Balancing* kasir/cabang: pemilihan metode pembayaran & transaksi terlewat (`balancing/`).
   - Pemindaian keamanan QR (`security/ScanQR`, `SecurityScan`, `SecurityHistory`).

5. **Laporan & Peringkat**
   - Laporan penjualan, profit, laporan per brand & tipe, serta papan peringkat cabang (`BranchRanking`, `BranchLeagueController`).

---

## 5. Role & Hak Akses

Berdasarkan `backend/database/seeders/RoleAndUserSeeder.php`, terdapat **13 role** menggunakan `spatie/laravel-permission`:
- `super_admin` (akses global lintas cabang)
- `analist`
- `admin_produk`
- `audit`
- `security`
- `leader`
- `distribution`
- `sales`
- `inventory`
- `gudang`
- `inventory_kasir`
- `toko_online`
- `leader_shopee`

---

## 6. Struktur Direktori Utama

```text
apex-frontend/
├── docker-compose.yml              # Orkestrasi FrankenPHP backend, PostgreSQL 16, Redis, & db-backup
├── README.md                       # Ringkasan awal proyek
├── DOCS.md                         # Dokumentasi menyeluruh proyek ini
├── backend/                        # API Laravel 12
│   ├── Dockerfile                  # Image FrankenPHP PHP 8.4 Alpine + ekstensi & OPcache JIT
│   ├── composer.json               # Dependensi PHP/Laravel
│   ├── app/
│   │   ├── Console/Commands/       # Command Artisan kustom (backfill & perbaikan log inventaris)
│   │   ├── Events/                 # Event realtime (InventoryLogEvent, StockInEvent, StockOutEvent)
│   │   ├── Exports/                # Kelas ekspor Excel (SalesExport, StockMutationExport)
│   │   ├── Http/
│   │   │   ├── Controllers/        # Controller API per domain (Sales, Inventory, Audit, Report, dll.)
│   │   │   └── Middleware/         # SecurityHeaders, UpdateLastSeen
│   │   ├── Models/                 # Model Eloquent (Product, Inventory, Branch, Order, dll.)
│   │   ├── Providers/              # AppServiceProvider & ServiceLayerProvider
│   │   └── Services/               # Business logic terpisah (Inventory, StockOut, Transfer, Audit, Report, Cache, Notification)
│   ├── database/
│   │   ├── migrations/             # 149 file migrasi skema database
│   │   └── seeders/                # Seeder role, user awal, cabang, pertanyaan audit, toko online
│   └── routes/
│       ├── api.php                 # Definisi seluruh endpoint REST API
│       ├── channels.php            # Otorisasi channel WebSocket Reverb
│       └── web.php                 # Route web
└── frontend/                       # SPA Vue 3 + Vite
    ├── package.json                # Dependensi JS/Vue
    ├── vite.config.js              # Konfigurasi Vite, manualChunks, & kompatibilitas CSP
    └── src/
        ├── api/axios.js            # Konfigurasi instance Axios & helper endpoint API
        ├── components/             # Komponen UI (layout, modal nota/PIN/password/batal, stok)
        ├── composables/            # Composable reusable (useToast, useEscapeKey, stockOut)
        ├── layouts/                # Layout utama aplikasi (MainLayout.vue)
        ├── router/index.js         # Konfigurasi rute SPA & guard otorisasi
        ├── store/                  # Pinia store (auth, cart, inventory, theme)
        ├── utils/                  # Helper (formatters, permissions, imageCompressor, debounce, wilayah Indonesia)
        └── views/                  # Halaman per modul (cashier, sales, inventory, audit, balancing, reports, master, dll.)
```

---

## 7. Cara Menjalankan Proyek

### Opsi A — Menggunakan Docker Compose (Direkomendasikan)
Menjalankan seluruh stack (`backend` FrankenPHP + Reverb + Queue Worker, `db` PostgreSQL 16, `redis`, dan `db-backup`):

```bash
# 1. Pastikan backend/.env sudah dikonfigurasi sesuai database Postgres & Redis di Docker
docker compose up --build -d
```
- API & Octane berjalan di `http://localhost:8000` (health check: `/up` dan `/api/health-check`).
- WebSocket Laravel Reverb berjalan di port `8080`.

### Opsi B — Menjalankan Manual (Lokal)

**1. Backend**
```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
# Sesuaikan konfigurasi DB (PostgreSQL / MySQL / SQLite), Redis, dan Reverb di .env
php artisan migrate --seed
php artisan serve
# Opsional untuk realtime:
php artisan reverb:start
```

**2. Frontend**
```bash
cd frontend
npm install
cp .env.example .env
# Atur VITE_API_BASE_URL=http://localhost:8000/api (dan VITE_ENABLE_REVERB=true jika memakai Reverb)
npm run dev
```
Aplikasi frontend dapat diakses di `http://localhost:5173`.
