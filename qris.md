# ROLE & OBJECTIVE
Bertindaklah sebagai **Senior Full-Stack Software Architect & Fintech Engineer**. 
Tugas Anda adalah **menambahkan dan mengintegrasikan modul "QRIS Payment Management"** ke dalam *codebase* aplikasi **POS SaaS (Laravel)** saya yang sudah berjalan saat ini, tanpa merusak arsitektur, struktur database, maupun alur transaksi eksisting.

# LANGKAH 1: ANALISIS CODEBASE EKSISTING (WAJIB DILAKUKAN PERTAMA)
Sebelum membuat file atau menulis kode apa pun, lakukan inspeksi pada proyek saya saat ini untuk mengidentifikasi:
1. **Struktur Multi-Tenancy / Toko:** Cari nama tabel dan model untuk entitas Toko/Tenant (misalnya `stores`, `outlets`, `merchants`, atau `tenants`) serta cara mendapatkan `store_id` yang sedang aktif pada sesi user/kasir.
2. **Struktur Transaksi POS Eksisting:** Cari tabel dan model untuk pesanan/transaksi kasir (misalnya `orders`, `transactions`, atau `sales`) serta bagaimana metode pembayaran (*payment method*) saat ini dicatat.
3. **Stack Frontend & Layout:** Identifikasi *template engine* / *framework* frontend yang digunakan proyek ini (Blade, Livewire, Vue, atau React) serta struktur *sidebar/navigation menu* agar tampilan modul QRIS menyatu secara konsisten dengan UI yang sudah ada.
4. **Versi Laravel & PHP:** Cek `composer.json` untuk memastikan sintaks, *packages* (seperti library generator QR Code / PDF), dan standar penulisan kode sesuai dengan versi yang terpasang.

*Tampilkan ringkasan hasil temuan Anda atas 4 poin di atas dan konfirmasi titik integrasinya sebelum melanjutkan ke tahap penulisan kode.*

---

# LANGKAH 2: SPESIFIKASI FITUR QRIS MANAGEMENT YANG AKAN DITAMBAHKAN

Setelah memetakan codebase eksisting, bangun modul QRIS dengan aturan bisnis dan teknis berikut:

## 1. Aturan Bisnis Utama
- **1 Toko = 1 QRIS Merchant:** Setiap entitas toko hanya boleh mendaftarkan/membuat QRIS **sebanyak 1 kali** (dikunci dengan constraint `unique` pada foreign key toko di database dan status *read-only* pada UI setelah diajukan).
- **Sub-Merchant / Aggregator Model:** Nama yang tampil pada QRIS adalah **nama toko tersebut** (contoh: `WARUNG MAJU JAYA`), namun secara teknis terdaftar sebagai *sub-merchant* di bawah akun induk (*Master Merchant*) aplikasi POS SaaS ini.
- **Hybrid QRIS (Kasir & Cetak Mandiri):**
  - **Dynamic QRIS (Integrasi Kasir POS):** Saat kasir memilih metode bayar QRIS, sistem memunculkan kode QR sesuai total belanja. Saat pembayaran masuk via *webhook*, status transaksi POS otomatis berubah menjadi `PAID` dan siap cetak struk.
  - **Static QRIS (Cetak Mandiri):** Toko dapat melihat *live preview*, mengunduh PNG, mencetak poster PDF siap tempel (ukuran A5), atau mencetak QRIS langsung ke printer thermal 58mm/80mm dari menu manajemen.
- **Ledger, MDR & Pencairan Dana (*Settlement*):** Menghitung potongan biaya MDR (default 0.7%), memisahkan saldo kotor (*gross*), potongan MDR, dan saldo bersih (*net*) milik toko, serta menyediakan fitur penarikan dana ke rekening bank terdaftar.

## 2. Komponen Backend yang Harus Ditambahkan
- **Database Migrations & Models:**
  - `store_qris_merchants` (relasi `hasOne` ke model Toko eksisting, menyimpan nama merchant QRIS, NMID, `static_qris_payload`, data KYC KTP/foto toko, rekening bank pencairan, dan status `pending_verification | active | rejected | suspended`).
  - `qris_transactions` (relasi ke model Toko dan nullable relasi ke model Transaksi POS eksisting, menyimpan `reference_id` unique, `qris_type` [`dynamic`/`static`], `gross_amount`, `mdr_fee`, `net_amount`, `issuer_name`, `status`, `paid_at`).
  - `store_settlements` (riwayat penarikan saldo bersih toko ke rekening bank).
  - `qris_webhook_logs` (pencatatan raw JSON payload webhook untuk audit trail).
- **Service Layer (`App\Services\Qris\`):**
  - Gunakan pola *Interface/Adapter* (`PaymentGatewayInterface`) sehingga integrasi mudah dihubungkan ke Payment Gateway Indonesia (seperti Xendit / Midtrans / Duitku).
  - `QrisOnboardingService`: Mengurus pengajuan 1x QRIS toko (memastikan toko tidak bisa membuat lebih dari 1 QRIS).
  - `QrisPaymentService`: Generate *Dynamic QRIS* untuk kasir, cek status pembayaran (*inquiry*), dan render PDF/Thermal *Static QRIS*.
  - `QrisWebhookService`: Handler webhook dengan **Signature Verification**, **Idempotency Check** (mencegah saldo masuk ganda jika webhook terkirim ulang), dan `DB::transaction()` + `lockForUpdate()`.
- **Integrasi ke Alur Kasir POS Eksisting:**
  - Tambahkan opsi pembayaran `QRIS` pada alur *checkout* kasir yang sudah ada tanpa mengganggu metode pembayaran tunai/lainnya.
  - Sediakan endpoint polling/event real-time untuk mengecek status pembayaran QRIS di layar kasir.

## 3. Komponen Frontend & Menu Manajemen QRIS
Tambahkan menu navigasi **Manajemen QRIS** pada dashboard admin toko yang berisi 4 halaman/tab terintegrasi dengan layout eksisting:
1. **Dashboard QRIS:** KPI Cards (Omzet QRIS Hari Ini, Saldo Siap Cair, Dana Tertahan, Total Transaksi), grafik tren 7 hari, dan rincian sumber pembayaran (GoPay, DANA, OVO, ShopeePay, Mobile Banking).
2. **Profil & Cetak QRIS Toko:** Form pengajuan 1x (otomatis terkunci menjadi *read-only* setelah disubmit), *Live Preview* kartu QRIS resmi ber-NMID dengan nama toko, serta tombol `Download PNG`, `Download PDF (A5)`, dan `Print Thermal`.
3. **Riwayat Transaksi QRIS:** Tabel log transaksi masuk (gabungan transaksi kasir POS & scan meja) dengan filter tanggal/status dan tombol *Cek Status Manual*.
4. **Pencairan Dana (*Settlement*):** Form pengaturan rekening bank tujuan, tombol tarik saldo, dan riwayat pencairan dana.

# STANDAR EKSEKUSI
- Ikuti *naming convention*, struktur folder, *middleware*, dan pola *routing* yang sudah digunakan di proyek ini.
- Seluruh operasi finansial (penambahan saldo & penarikan dana) wajib menggunakan `DB::transaction()` dan `lockForUpdate()`.
- Kerjakan secara bertahap: **Langkah 1 (Inspeksi & Rencana Integrasi)** -> **Langkah 2 (Migrations, Models & Relasi)** -> **Langkah 3 (Services, Webhook & API Kasir)** -> **Langkah 4 (UI Dashboard & Integrasi Layar Kasir)**.