# Cipta Jaya Printing

Web toko untuk **Cipta Jaya Printing**, usaha print, fotokopi, spanduk, dan ATK di Pekarungan, Sukodono, Sidoarjo. Dibuat untuk tugas praktikum Pemrograman Web dan Aplikasi (PENS) dengan Cipta Jaya Printing sebagai mitra UMKM.

Pelanggan bisa melihat katalog, menghitung harga, mengunggah file desain, lalu memesan dan mengambil pesanan di toko. Bayarnya tunai saat ambil (sesuai kebiasaan toko) atau online. Pemilik toko mengelola pesanan, antrean kerja, pembayaran tunai, laporan, pengeluaran, produk, dan pengaturan toko dari halaman admin.

![Beranda Cipta Jaya Printing](docs/screenshots/gambar-4-1-beranda.jpg)

## Masalah yang dijawab

Project ini berangkat dari kajian kelompok soal masalah usaha percetakan: *belum optimalnya pengelolaan pesanan dan operasional akibat pencatatan manual*.

| Masalah | Status |
| --- | --- |
| Pencatatan pesanan manual | ✅ Pesanan online dengan nomor pesanan |
| Salah hitung biaya | ✅ Harga dihitung sistem dari varian, finishing, dan jumlah |
| Antrean belum teratur | ✅ Antrean kerja admin dengan perkiraan selesai, nomor antrean tampil ke pelanggan |
| Status pesanan sulit dipantau | ✅ Status, perkiraan selesai, dan sisa tagihan bisa dilihat pelanggan dan admin |
| Stok bahan | ➖ Di luar cakupan, alasannya di `docs/masalah-mitra.md` |
| Salah hasil cetak | ✅ File dicek dan disetujui toko sebelum dicetak, atau diminta revisi |
| Keuangan tidak terstruktur | ✅ Pembayaran online dan tunai tercatat, pengeluaran dicatat manual |
| Tergantung pegawai tertentu | ✅ Harga, pesanan, dan file tersimpan di sistem |
| File pelanggan berantakan | ✅ File tersimpan per pesanan dan per item |
| Keuntungan sulit dihitung | ✅ Laba kotor per periode di laporan |

Dari 10 masalah klasik di kajian: 9 selesai, 1 di luar cakupan. Rincian per masalah dan buktinya di kode ada di [`docs/masalah-mitra.md`](docs/masalah-mitra.md).

## Stack

- Laravel 13 (PHP 8.3+), Blade, Laravel Breeze untuk login dan registrasi
- Tailwind CSS 4 lewat Vite, Alpine.js, font Archivo Variable
- MySQL (SQLite di memori untuk test)
- Pembayaran online: mode simulasi untuk demo, atau Xendit Invoices API v2 kalau sudah punya kunci
- DomPDF (`barryvdh/laravel-dompdf`) untuk receipt PDF
- Queue `database` untuk mengirim email receipt

## Fitur

**Pelanggan**

- Beranda, katalog (`/katalog`), halaman kategori (`/k/{slug}`), dan detail produk (`/p/{slug}`) dengan kalkulator harga: varian, finishing, harga bertingkat, dan ukuran untuk produk meteran
- Print dokumen (Print Warna, Print Hitam Putih): pilih file PDF, jumlah halamannya langsung dihitung di browser dan jumlah lembar terisi otomatis (halaman × rangkap). Server menghitung ulang halaman PDF dan menyimpannya supaya admin bisa mencocokkan dengan jumlah lembar yang dipesan
- Kategori Print & Fotokopi, Banner & Spanduk, Stiker, Kartu Nama & Brosur, dan Alat Tulis (ATK). Barang ATK tidak perlu file desain
- Keranjang dan checkout. Semua pesanan diambil di toko, tanpa ongkos kirim
- Pilih cara bayar: **tunai di toko** atau **online**. Produk yang dikerjakan mitra percetakan (spanduk, banner, stiker, kartu nama, ID card, brosur) wajib DP 50% dan baru dikerjakan setelah DP masuk
- Riwayat pesanan (`/pesanan`): status, nomor antrean ("Ke-2 dari 5 pesanan"), perkiraan selesai, total, DP, sisa tagihan, bayar DP atau pelunasan online, dan unduh receipt PDF
- Upload file desain per item, lihat hasil pengecekan file dari toko, dan kirim ulang file kalau diminta revisi
- Registrasi, lupa kata sandi, dan edit profil. Verifikasi email tidak wajib untuk pesan (toko menghubungi lewat nomor HP), tapi dibutuhkan untuk reset kata sandi dan receipt
- Halaman error 403, 404, 419, 429, 500, dan 503 dalam bahasa Indonesia

**Admin** (`/admin`)

- Dashboard: pesanan dan pendapatan hari ini, pendapatan bulan ini, jumlah pesanan per status
- Antrean kerja (`/admin/antrean`): pesanan yang boleh dikerjakan (lunas, DP sudah masuk, atau bayar tunai saat ambil), urut dari yang paling dulu masuk antrean, dengan keadaan bayar, status file, perkiraan selesai, tanda lewat estimasi, dan tombol cepat
- Pesanan (`/admin/orders`): cari dan filter, ubah status, unduh file desain, **cek file sebelum cetak** (File OK atau Minta revisi dengan catatan), dan **terima pembayaran tunai** (DP atau pelunasan) dengan riwayat pembayaran. Pesanan tidak bisa dipindah ke Diproses atau Siap diambil sebelum semua file disetujui
- Laporan (`/admin/laporan`): periode hari ini, 7 hari, bulan ini, atau rentang tanggal; omzet, omzet per hari, layanan terlaris, pengeluaran, laba kotor, dan ekspor CSV. Omzet dihitung dari pesanan lunas
- Pengeluaran (`/admin/pengeluaran`): catat, ubah, dan hapus biaya toko per tanggal dan kategori
- Kelola produk (termasuk tanda "Dikerjakan mitra" dan "Butuh file desain"), kategori, subkategori, banner, cabang, dan pengaturan toko

Screenshot tiap halaman ada di [`docs/screenshots`](docs/screenshots).

## Data toko di seeder

Seeder (`SettingAndBranchSeeder`, `CatalogSeeder`) memakai data asli toko:

- Alamat: Pekorungan, Pekarungan, Kec. Sukodono, Kab. Sidoarjo, Jawa Timur 61258
- Jam buka: setiap hari, 07.00 sampai 22.00 WIB
- WhatsApp: 0896-9998-2010
- Harga dari pemilik toko: print warna Rp2.000, print hitam putih Rp1.000, dan fotokopi Rp300 per lembar (bisa ditunggu); spanduk Flexi Rp18.000 per m²; stiker A3+ Rp5.000 per lembar
- Cara kerja toko: pesanan diambil di toko, bayar tunai saat ambil, DP 50% untuk produk yang dikerjakan mitra
- Foto depan toko asli di `public/images/toko/depan-toko.jpg`

Foto produk masih ilustrasi dari Unsplash. Daftar foto dan lisensinya ada di [`docs/foto-unsplash.md`](docs/foto-unsplash.md).

## Desain

Gaya "kertas dan tinta": latar krem kertas, teks tinta gelap, dan magenta sebagai satu-satunya aksen. Token warna ada di `resources/css/app.css`. Aturan desain dan catatan redesain ada di [`docs/handoff-redesain.md`](docs/handoff-redesain.md).

## Menjalankan di lokal

### Pakai Laravel Herd

```bash
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
```

Isi `.env` (lihat bagian di bawah), lalu:

```bash
mysql -uroot -e "CREATE DATABASE printshop"
php artisan migrate --seed
php artisan storage:link
herd link printshop
```

Buka `http://printshop.test`. Saat mengubah tampilan, jalankan `npm run dev` supaya CSS dan JS ter-update otomatis.

### Tanpa Herd

```bash
php artisan serve --port=8000
```

Lalu set `APP_URL=http://localhost:8000` di `.env`.

### Queue worker

Email receipt dikirim lewat queue. Jalankan di terminal terpisah:

```bash
php artisan queue:work
```

Email verifikasi dan reset kata sandi dikirim langsung, tidak lewat queue.

### Cache

Data publik yang jarang berubah disimpan di cache dengan batas waktu (TTL) agar halaman lebih ringan tanpa mengganggu data transaksi:

- Kategori menu navigasi (`navCategories`) dan pengaturan toko (`siteSettings`): 1 jam.
- Daftar produk aktif di beranda dan halaman katalog: 10 menit.
- Angka ringkasan di dashboard admin (pesanan hari ini, pendapatan hari ini, dan omzet bulan ini): 5 menit.

Penghapusan otomatis:

- Saat admin menambah, mengubah, atau menghapus kategori, subkategori, produk, varian, harga bertingkat, opsi finishing, atau pengaturan toko, key cache yang terkait langsung dihapus lewat model event (`saved` dan `deleted`).
- Cache ringkasan dashboard admin langsung dihapus setiap ada pembayaran masuk (tunai maupun online), atau kedaluwarsa sendiri setelah 5 menit.
- Keranjang belanja, pesanan, pembayaran, antrean kerja, laporan per periode, dan halaman akun pelanggan tidak pernah disimpan di cache.

Untuk menghapus seluruh isi cache secara manual dari terminal:

```bash
php artisan cache:clear
```

## Konfigurasi `.env`

```dotenv
APP_ENV=local
APP_URL=http://printshop.test
APP_LOCALE=id

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=printshop
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=database

# Akun admin dibuat oleh seeder. Email admin wajib memakai domain ini.
ADMIN_EMAIL_DOMAIN=
ADMIN_EMAIL=
ADMIN_PASSWORD=

# Bayar online: "simulasi" untuk demo (hanya jalan di APP_ENV=local), atau "xendit"
PAYMENT_GATEWAY=simulasi
XENDIT_SECRET_KEY=
XENDIT_WEBHOOK_TOKEN=

# "log" menulis email ke storage/logs/laravel.log. Untuk kirim sungguhan pakai Gmail SMTP:
# MAIL_SCHEME=smtps, MAIL_HOST=smtp.gmail.com, MAIL_PORT=465, dan Sandi Aplikasi Google
MAIL_MAILER=log
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="Cipta Jaya Printing"
```

Jangan simpan kunci atau kata sandi (`ADMIN_PASSWORD`, `MAIL_PASSWORD`, `XENDIT_SECRET_KEY`, `XENDIT_WEBHOOK_TOKEN`) di kode. Isi hanya di `.env`, dan `.env` tidak ikut ke Git. Kalau `ADMIN_PASSWORD` dikosongkan, seeder membuat password acak.

## Mencoba pembayaran

### Tunai di toko

1. Login sebagai pelanggan, pesan sesuatu, lalu pilih **Tunai di toko** saat checkout.
2. Login sebagai admin, buka pesanan itu di `/admin/orders`, lalu tekan **Terima DP** atau **Terima lunas** setelah uang diterima.

### Online, mode simulasi

Dipakai untuk demo karena pendaftaran Xendit atau Midtrans butuh data usaha. Set `PAYMENT_GATEWAY=simulasi` dan `APP_ENV=local`.

1. Pesan sesuatu, pilih **Online** saat checkout.
2. Di halaman pesanan, klik **Bayar online** (atau **Bayar DP online**). Halaman simulasi terbuka.
3. Pilih **Bayar berhasil**, **Pembayaran gagal**, atau **Tagihan kedaluwarsa**. Hasilnya dicatat seperti pembayaran asli, termasuk antrean, laporan, dan receipt.

Mode simulasi otomatis mati kalau `APP_ENV` bukan `local`, jadi tidak bisa dipakai di web yang sudah online.

### Online, Xendit

Set `PAYMENT_GATEWAY=xendit`, lalu isi `XENDIT_SECRET_KEY` (Xendit Dashboard mode Test, Settings, API Keys) dan `XENDIT_WEBHOOK_TOKEN` (Settings, Webhooks). Xendit butuh URL publik HTTPS untuk mengirim webhook ke `POST /xendit/webhook`, jadi di lokal pakai `herd share` atau ngrok, lalu isi URL webhook Invoice paid dan Invoice expired di dashboard Xendit.

Setelah webhook masuk, status bayar jadi **DP Dibayar** atau **Lunas**, dan pesanan masuk antrean. Pesanan lunas online berstatus **Dibayar** sampai admin mengecek file dan memprosesnya.

## Testing

```bash
php artisan test
```

Status terakhir: 122 test lulus.

## Dokumen

- [`docs/masalah-mitra.md`](docs/masalah-mitra.md): pemetaan masalah dari kajian ke fitur web
- [`docs/ringkasan-laporan.md`](docs/ringkasan-laporan.md): ringkasan fitur, riwayat pekerjaan, dan hasil test untuk laporan
- [`docs/handoff-redesain.md`](docs/handoff-redesain.md): aturan desain, data toko, dan catatan pekerjaan
- [`docs/foto-unsplash.md`](docs/foto-unsplash.md): sumber dan lisensi foto ilustrasi
- [`docs/screenshots`](docs/screenshots): screenshot halaman untuk laporan

## Yang belum selesai

- Harga kartu nama, backdrop, roll banner, stiker meteran, ID card, brosur, dan selisih harga varian bahan masih estimasi tim.
- Harga 12 barang ATK masih perkiraan harga pasaran, belum dicek ke toko.
- Estimasi 3 hari kerja untuk spanduk masih perkiraan dari "beberapa hari".
- Layanan di papan nama toko (pengetikan, service komputer/laptop, neon box, undangan, yasin) belum ada di web.
- Foto produk masih ilustrasi Unsplash. Foto asli bisa diunggah lewat Admin, Produk.
- Data pengeluaran asli belum dicatat, jadi laba kotor di laporan belum mencerminkan biaya sebenarnya.
- Web belum di-deploy. Di server, pembayaran online butuh kunci Xendit karena mode simulasi hanya jalan di lokal.
