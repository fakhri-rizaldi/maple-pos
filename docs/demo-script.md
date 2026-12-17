# Demo Maple POS untuk mentor (Kamis, 2026-12-17)

Durasi alur utama 10-12 menit. Staging: https://pos.fakhriproject.my.id. Semua login = username + PIN 6 digit `123456`.

| User | Role | Dipakai untuk |
|---|---|---|
| hendra | Owner | Dashboard, laporan, master data, RBAC |
| tazrin / rafi / nadia | Kasir | POS, pembayaran, shift |
| budi / sari | Dapur | Kitchen Display |

Catatan: pembayaran hanya **Cash** (QRIS/Debit ditunda ke fase berikutnya). Jangan dijanjikan hari ini.

## 1. Persiapan (H-1, Rabu 2026-12-16)

- [ ] Pastikan build terbaru ter-deploy (auto-deploy dari GitHub ke Dokploy). Cek commit terakhir di Dokploy = HEAD branch `phase-1.5` yang sudah di-merge ke branch deploy.
- [ ] Tutup semua bill & shift dulu (seeder menolak jalan kalau ada bill/shift terbuka).
- [ ] Isi riwayat demo (Order History, Shift Logs, Sales Report):
  1. Dokploy: set env `MAPLE_DEMO_DATA=true` di aplikasi maple, lalu Redeploy.
  2. Buka terminal Dokploy di container `maple-web`, jalankan:
     `su-exec www-data php artisan maple:demo-history`
     (opsi: `--days=14` default, `--fresh` untuk hapus riwayat demo lama dulu).
  3. Kembalikan `MAPLE_DEMO_DATA=false`, Redeploy lagi.
- [ ] Isi penjualan **hari ini** (dashboard, Order History, Sales Report), pada hari demo, minimal 1,5 jam setelah jam buka. Di terminal container web:
  `su-exec www-data php artisan maple:demo-today`
  Kalau demonya pagi, tambahkan `--until=16:00` supaya harinya terisi sampai jam itu walaupun belum lewat.
  Perintah ini menghapus semua order, bill, pembayaran, dan shift **hari ini** (termasuk yang diketik manual), lalu mengisinya dengan data contoh dari menu yang ada. Data lain tidak berubah. Tambahkan `--check` untuk melihat dulu apa yang akan dihapus.
- [ ] (Opsional) Tambah bahan bumbu dapur (garam, micin, kaldu, dst.) beserta stok awalnya:
  `su-exec www-data php artisan maple:demo-ingredients`
  Nama yang sudah ada dilewati. Bahan baru berkurang setelah dimasukkan ke resep.
- [ ] Isi absensi bulan ini (Reports > Attendance), di terminal container web:
  `su-exec www-data php artisan maple:demo-attendance`
  Hanya mengisi hari yang masih kosong, untuk semua staff aktif kecuali Owner; staff tanpa jadwal diberi jadwal contoh. Absensi dan jadwal yang sudah ada tidak diubah. Batalkan dengan `--remove`.
- [ ] Login semua user sekali (pastikan PIN benar, tidak terkunci).
- [ ] Siapkan perangkat:
  - Laptop = kasir (tab 1 login `tazrin`, tab 2 login `hendra` di jendela incognito).
  - HP = pesan lewat QR meja. Buka `Tables` (login hendra) dan cetak/tampilkan QR salah satu meja, atau siapkan URL `/t/{token}`.
  - Tab/TV kedua: `/kitchen` (login `budi`) dan `/queue` (URL dengan token, salin dari nav `Order TV Display`).
- [ ] Tes cetak struk satu kali (printer atau dialog print browser). Cetak langsung ke printer thermal: [`printer.md`](printer.md).
- [ ] Pastikan shift kasir hari ini belum terbuka (supaya bisa demo "Start shift") dan stok Cheese Burger cukup.
- [ ] Siapkan docker lokal sebagai cadangan (lihat bagian 3).

## 2. Alur demo (10-12 menit)

### Scene 1 - Login dan role (1 mnt)
- Role: belum login. Buka `/login`, masukkan username `tazrin`, PIN salah dua kali.
- Tunjukkan pesan "Incorrect PIN. N attempts left." lalu login dengan PIN benar.
- Ucapkan: "Login pakai username + PIN 6 digit, ada pembatasan percobaan salah. Menu sidebar mengikuti hak akses role."

### Scene 2 - Dashboard (30 dtk)
- Role: hendra (Owner). Klik `Dashboard`.
- Ucapkan: "Owner melihat ringkasan penjualan. Kasir tidak melihat omzet kecuali diizinkan di User Access."

### Scene 3 - Order dine-in, Kitchen, TV (2 mnt)
- Role: tazrin (Kasir). `POS` > `POS Menu`. Mulai shift lewat `Start shift` bila diminta (isi `Opening cash`).
- Pilih Order type dine-in, Table `T2`, tambah `Cheese Burger` (opsi `Extra cheese`) dan `Iced Orange` (`Iced`), klik `Send to kitchen`.
- Pindah ke tab `Kitchen Display` (budi): tiket muncul langsung tanpa refresh. Ubah status sampai `Ready`.
- Tunjukkan `/queue` (TV): nomor pesanan pindah kolom.
- Ucapkan: "Kasir, dapur, dan layar antrean sinkron real-time lewat WebSocket (Reverb)."

### Scene 4 - Pesan lewat QR dari HP (1,5 mnt)
- Role: tamu (tanpa login). Scan QR meja `T4` di HP, isi `Guest name`, pilih menu, `Send order`.
- Di POS (tazrin), panel `Incoming orders` menampilkan pesanan: klik `Accept` (atau `Reject order` untuk contoh penolakan).
- Ucapkan: "Tamu tidak perlu akun. Token meja adalah satu-satunya identitas, token tak dikenal = 404."

### Scene 5 - Bayar cash, diskon, struk (1,5 mnt)
- Role: tazrin. Buka bill meja `T2` dari `Open bills`.
- Isi `Discount for the whole bill`, tunjukkan `Total due`. (Opsional: `Split bill` per item.)
- `Payment` > `Cash`, isi `Amount received`, lihat `Change`, selesaikan. Tampilkan struk, klik print / `Reprint`.
- Ucapkan: "Diskon, rounding, dan kembalian dihitung server. Struk bisa dicetak ulang."

### Scene 6 - Void dengan PIN approver dan refund (1,5 mnt)
- Role: tazrin. Pada order yang sudah dikirim ke dapur, klik `Void`, pilih `Items to void`, isi `Reason`, lalu `Approver username` + `Approver PIN` (hendra / 123456).
- Pindah ke `POS` > `Order History`: cari order yang sudah `Paid`, klik `Refund`. Status berubah `Refunded`.
- Ucapkan: "Void butuh persetujuan PIN Owner, refund tercatat dan muncul di laporan."

### Scene 7 - Tutup shift dan Shift Logs (1 mnt)
- Role: tazrin. `POS` > `Shift Logs`, klik `Close Shift`, isi `Counted cash`, lihat `Cash difference` (`Balanced` bila pas).
- Ucapkan: "Selisih kas dihitung otomatis. Riwayat shift hari-hari sebelumnya terisi dari data demo."

### Scene 8 - Sales Report (1 mnt)
- Role: hendra. `Reports` > `Sales Report`. Ganti `Date range`: `Today`, `This week`, `This month`, `Custom range`.
- Tunjuk Gross sales, Refunds, Voids, dan perbandingan dengan periode sebelumnya.
- Ucapkan: "Angka berasal dari order dan pembayaran nyata, bukan tabel ringkasan terpisah."

### Scene 9 - Resep dan potong stok (1 mnt)
- Role: hendra. `POS` > `Menu List` > buka `Cheese Burger`, tunjukkan resep (patty, bun, cheddar, dst) dan biaya Rp 13.600.
- `Master Data` > `Stock` > `Stock History`: tampilkan pengurangan stok dari order Scene 3 dan `Extra cheese` (potong 1 cheddar slice).
- Ucapkan: "Setiap penjualan memotong bahan sesuai resep. Void/refund mengembalikan atau mencatat pergerakannya."

### Scene 10 - Goods Receipt dengan purchase unit (1 mnt)
- Role: hendra. `Master Data` > `Stock` > `Goods Receipt`, buat baru, pilih supplier `Pasar Induk · Pak Darto`, ingredient `Lettuce`, purchase unit `Kg` (isi 1000 g), qty 2, isi harga, lalu post.
- Kembali ke `Stock History`: stok Lettuce bertambah 2000 g.
- Bila ingin contoh karung: tambah purchase unit "Karung 5 kg" (isi 5 kg) pada ingredient di `Master Ingredients` sebelum demo, supaya tampil di pilihan.
- Ucapkan: "Beli per kemasan, stok disimpan per satuan dasar, harga rata-rata ikut terhitung."

### Scene 11 - Appearance dark mode (20 dtk)
- `Settings` > `Appearance` > pilih dark, lalu kembalikan ke light.
- Ucapkan: "Tema disimpan per perangkat."

### Scene 12 - User Access (RBAC) (40 dtk)
- Role: hendra. `Master Data` > `User Access (RBAC)`. Tunjukkan matriks permission per role, centang/hapus satu izin.
- Ucapkan: "Hak akses diatur per role dari UI, dicek di server lewat policy, bukan cuma menyembunyikan menu."

## 3. Rencana cadangan

| Masalah | Tindakan |
|---|---|
| Realtime (Kitchen/Queue) tidak update | Refresh halaman (F5). Halaman juga punya polling sebagai cadangan. Jelaskan bahwa Reverb butuh WebSocket lewat tunnel. |
| Cetak gagal | Pakai dialog print browser (Ctrl/Cmd+P) dari halaman struk. |
| Staging mati | Jalankan stack docker lokal: `cd ~/Project/maple-pos-local && docker compose up -d`, buka http://localhost:8080 (sudah berisi DemoSeeder; untuk riwayat jalankan `docker compose exec web su-exec www-data php artisan maple:demo-history` dengan env `MAPLE_DEMO_DATA: "true"` di compose.yml). Layar TV/HP cukup di jaringan yang sama. |
| QR di HP tidak terbuka | Buka URL `/t/{token}` di tab browser laptop (mode HP via devtools). |
| PIN terkunci | Login hendra, `Users` > reset PIN. |

## 4. Pertanyaan mentor yang mungkin muncul

- **Stack?** Laravel 12, Inertia + React (TypeScript), PostgreSQL, Laravel Reverb untuk WebSocket, Docker di Dokploy di belakang Cloudflare Tunnel, auto-deploy dari GitHub.
- **Kesesuaian desain?** UI dibangun dari desain Figma, dijaga dengan tes pixel diff (screenshot dibandingkan terhadap desain) supaya tidak melenceng.
- **Keamanan/RBAC?** Permission per role (Owner, Kasir, Dapur, bisa tambah role), dicek di route (`can:`) dan controller. Void butuh PIN approver, login punya throttle dan lockout.
- **Testing?** Sekitar 400 tes Pest (unit, feature, dan browser).
- **Kenapa QRIS belum ada?** Ditunda; Phase 1 fokus alur inti dengan cash. Masuk roadmap.
- **Roadmap?** Phase 2-4 ada di `docs/superpowers/phase1-followups.md`: CI GitHub + dependabot, elemen desain yang belum dibangun, perbaikan minor (idempotency Goods Receipt, tablet portrait POS), dan Insights bernarasi AI di Phase 4.
- **Kalau internet outlet mati?** Belum offline-first; jujur sebut sebagai batasan dan kandidat fase berikut.
