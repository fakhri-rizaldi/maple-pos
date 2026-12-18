# Revisi pasca-presentasi mentor — 17 Des 2026

Sumber: presentasi ke mentor 17 Des 2026, masukan CEO, dan temuan QA/PM. Dicatat 18 Des 2026.
Status: **belum dikerjakan** kecuali disebut lain.

## Ringkasan

| No | Revisi | Kategori | Besar | Status keputusan |
|---|---|---|---|---|
| 1 | Dashboard: hapus kartu Total Orders & Total Revenue di bawah, sisakan Kitchen Status | Penyesuaian | Kecil | Final |
| 2 | POS: seluruh kartu menu bisa diklik untuk menambah | Penyesuaian UX | Kecil | Final (tombol Add tetap tampil) |
| 3 | Open bills: angka penanda + notifikasi bill baru / tambah pesanan + search bar | Penyesuaian + fitur | Sedang | Final |
| 4 | POS: modal Start shift otomatis kalau shift belum dibuka | Penyesuaian UX | Kecil | Final |
| 5 | Konfirmasi bayar sebelum Served + meja tetap terisi | Penyesuaian + bug | Sedang | Final |
| 6 | Split bill hanya per item, mode Bagi rata dihapus | Penyesuaian | Sedang | Final |
| 7 | Item Takeaway di dalam bill dine-in | Fitur baru | Sedang | **Menunggu SA** (biaya kemasan) |
| 8 | Open bill dibuka & dibayar dari Order Summary | Penyesuaian UX | Besar | Final |
| 9 | Pembayaran QRIS statis (gambar), Debit tetap coming soon | Fitur baru | Sedang | Final |
| 10 | Order Status (layar TV): filter All orders / Takeaway only | Penyesuaian | Kecil | Final |
| 11 | Seluruh baris tabel bisa diklik (aksi utama) | Penyesuaian UX | Sedang | Final |
| 12 | Stock opname langsung ke lembar kerja + kolom Difference | Penyesuaian UX | Sedang | Final |
| 13 | Tab Options menu: placeholder, "Pick ingredient", pesan validasi ramah | Penyesuaian UX | Sedang | Final |
| 14 | Kolom angka konsisten: kosong + placeholder di seluruh aplikasi | Penyesuaian UX | Sedang | Final |
| 15 | Pilihan menu terkunci saat batas Max tercapai | Penyesuaian | Kecil | Final |
| 16 | Diskon: toggle Rp / % beranimasi di dalam kolom | Penyesuaian UX | Kecil | Final |
| 17 | Aplikasi responsif untuk mobile | Penyesuaian besar | Besar | **Menunggu prioritas halaman** |

Urutan kerja yang disarankan: 1 → 2 → 4 → 15 → 14 (+13) → 16 → 11 → 10 → 3 → 12 → 6 → 9 → 5 → 8 → 7 (7 setelah jawaban SA; 7 dibangun di atas 8).

---

## 1. Dashboard — baris kartu paling bawah

- **Hapus** kartu **Total Orders** dan **Total Revenue** di baris bawah: angka & persentasenya sudah ada di kotak **Today's Overview**.
- **Pertahankan** **Kitchen Status** (Pending / Cooking / Ready) utuh, jadi satu-satunya kartu di baris itu dan melebar penuh.
- File: `resources/js/pages/dashboard.tsx` (baris kartu di bawah grafik).
- Catatan: tes fidelity Dashboard kemungkinan perlu disesuaikan (tata letak berbeda dari desain).

## 2. POS — seluruh kartu menu bisa diklik

Alasan: pengguna di Indonesia ingin serba cepat; target ketuk besar mempercepat kasir.

| Bagian | Perilaku |
|---|---|
| Ketuk kartu di mana saja | Menambah menu (sama dengan tombol Add; menu berpilihan tetap membuka lembar pilihan) |
| Ikon hati (favorit) | Hanya favorit, tidak ikut menambah |
| Kartu Sold out | Tidak bisa diklik, tetap redup |
| Keyboard (Tab + Enter) | Tetap bisa |
| Umpan balik | Kartu sedikit mengecil saat ditekan |

- Tombol **Add +** tetap ditampilkan sebagai penanda visual (usulan; koreksi kalau mau dihapus).
- File: `resources/js/components/pos/menu-grid.tsx`.

## 3. Open bills lebih terlihat

**3a. Angka penanda** di tombol Open bills POS, misalnya `Open bills (3)`, ter-update otomatis.

**3b. Notifikasi baru** (bisa diatur per role di Settings → Notifications):

| Kejadian | Contoh |
|---|---|
| Open bill baru (pesanan pertama meja / takeaway belum bayar) | "Open bill baru · Meja 5 · Budi · 3 item" |
| Pesanan tambahan di bill aktif | "Tambah pesanan · Meja 5 · Budi · +2 item (pesanan ke-2)" |

- Penerima bawaan: **Kasir** (Popup) dan **Owner** (Lonceng). Tanpa bunyi.
- Orang yang membuat pesanan tidak ikut dinotifikasi.
- Pesanan QR: notifikasi "QR order waiting" tetap; notifikasi di atas muncul setelah kasir menerima, jadi tidak ganda.
- File: `app/Services/NotifyEvents.php`, `app/Services/OrderService.php`, `resources/js/pages/pos/index.tsx`, tes.

**3c. Search bar di drawer Open bills**
- Kolom cari di atas daftar bill: cari berdasarkan **nama customer** atau **nama meja** (juga nomor ambil takeaway).
- Menyaring langsung saat mengetik, tidak peka huruf besar/kecil; kosong = semua bill.
- Tidak ada hasil → "No open bills match".
- Penyaringan di browser (daftar open bill sudah dikirim ke POS). File: `resources/js/components/pos/open-bills.tsx`, tes.

## 4. POS — modal Start shift otomatis (permintaan CEO)

Alasan: kasir sering lupa membuka shift; sistem mengingatkan di awal, bukan di tengah transaksi.

| Situasi | Perilaku |
|---|---|
| User dengan izin `pos.shift` (bawaan Kasir, Owner) membuka POS, shift belum dibuka | Modal **Start shift** langsung muncul |
| Modal ditutup tanpa memulai | Pita kuning + tombol Start shift tetap; modal muncul lagi tiap halaman POS dibuka |
| User dengan `pos.order` tapi tanpa `pos.shift` (hanya role buatan sendiri) | Tanpa modal, pita "Ask a cashier to start one" |
| Shift sudah dibuka | Tanpa modal |

- Aturan mengikuti izin, bukan nama role. Dapur bawaan tidak punya akses POS, tapi Owner bisa mencentangnya di Roles.
- File: `resources/js/pages/pos/index.tsx` (pakai `ClockInDialog` yang sudah ada).

## 5. Konfirmasi bayar sebelum Served + meja tetap terisi

Temuan QA/PM: bill dine-in bisa dibayar saat item masih Pending/Cooking/Ready tanpa peringatan. Pembayaran **tidak diblokir** (bayar di awal lazim di Indonesia), tapi diberi konfirmasi.

| Bagian | Perilaku |
|---|---|
| Dine-in, ada item belum Served, tekan **Pay bill** | Modal: "2 item belum disajikan (1 Cooking, 1 Pending). Tetap terima pembayaran?" → **Batal** / **Tetap bayar** |
| Dine-in, semua Served | Langsung ke pembayaran |
| Takeaway | Tanpa modal |
| Meja setelah dibayar duluan | **Tetap terisi** sampai semua pesanannya Served (bug sekarang: meja langsung kosong saat lunas) |
| Setelah dibayar | Dapur tetap memasak; notifikasi "Ready to serve" tetap ke kasir |

- File: modal di Order Summary (lihat revisi 8), status meja di `app/Services/PaymentService.php::closeIfDone` / `TableController`, tes.

## 6. Split bill hanya per item (keputusan CEO)

Alasan: bagi rata belum lazim di POS Indonesia, terlalu riskan.

- **Hapus** pilihan **Equally** di `resources/js/components/pos/split-dialog.tsx` serta `PaymentService::payShare`, `PaymentController::share`, `ShareRequest`, route `payments.share`, dan tesnya.
- **Tetap**: split per item; tiap tamu bayar bagiannya; tamu boleh bayar lalu pulang duluan.
- Item tambahan setelah split dimulai muncul sebagai item belum ditandai, kasir menandainya ke tamu yang tersisa.
- Cek staging: bill terbuka yang sedang memakai mode bagi rata (kalau ada) tetap bisa dilunasi.
- Tes skenario: tamu A bayar lalu pulang → tamu B tambah pesanan → B bayar → meja kosong setelah semua Served.

## 7. Item Takeaway di dalam bill dine-in

Kasus: tamu makan di tempat, tapi sebagian menu dibawa pulang.

- Label **Takeaway** (bukan "Bungkus") per item, dan tombol **Takeaway all** di Order Summary (revisi 8).
- Item Takeaway diberi label **TAKEAWAY** di Kitchen Display & tiket dapur, ditandai **(Takeaway)** di struk.
- Ikut bill meja, dibayar bersama di akhir.
- Item yang sudah Served tidak bisa diubah ke Takeaway. Mengubah item Pending/Cooking langsung ter-update di Kitchen Display.
- **Tidak dikenakan service charge** (keputusan 18 Des; dikonfirmasi ulang kalau tafsiran salah).
- **Menunggu System Analyst:** apakah ada **biaya kemasan** per item Takeaway, dan berapa.

## 8. Open bill dibuka & dibayar dari Order Summary

Alur:
1. Kasir buka drawer **Open bills**, ketuk **kartu bill** di mana saja (pola sama dengan revisi 2).
2. Drawer tertutup; **Order Summary** menampilkan bill itu: item yang sudah dipesan beserta statusnya, lalu item tambahan baru.
3. Tombol menyesuaikan keadaan:

| Keadaan | Tombol |
|---|---|
| Ada item tambahan belum dikirim | Hanya **Send to kitchen** |
| Tidak ada tambahan | **Pay bill** (membuka pembayaran / split per item; modal revisi 5 berlaku) |

Sketsa:

```
┌─ Meja 5 · Budi · Open bill ──────── ✕ ─┐
│                        [ Takeaway all ] │
│ Sudah dipesan                           │
│ 2× Nasi Goreng          Rp 50.000       │
│    Cooking        [ ] Takeaway          │
│ 1× Es Teh               Rp  8.000       │
│    Served                               │
│ Tambahan baru                           │
│ 1× Ayam Bakar           Rp 35.000  − + │
│                   [ ] Takeaway          │
│ Total                   Rp  93.000      │
│ [ Send to kitchen ]                     │
└─────────────────────────────────────────┘
```

Aturan:
- Item lama tidak bisa dihapus / diubah jumlahnya dari sini; pembatalan tetap lewat alur void.
- Tombol ✕ menutup bill, kembali ke keranjang kosong.
- **Dihapus**: tombol **Pay** gabungan (kirim + bayar) untuk dine-in, dan tombol **Pay di drawer Open bills** (satu jalur bayar saja). Drawer jadi daftar bill yang bisa diketuk.
- Pesanan dine-in baru (meja baru) hanya punya **Send to kitchen**.
- **Takeaway penuh tidak berubah**: wajib bayar dulu lewat **Pay now**; **Hold** dipertahankan (simpan pesanan Waiting tanpa masuk dapur, muncul di Open bills sebagai Unpaid, dibayar nanti lewat Order Summary).
- File: `resources/js/components/pos/order-summary.tsx`, `open-bills.tsx`, `pages/pos/index.tsx`, `payment-dialog.tsx`, tes browser POS.

## 9. Pembayaran QRIS statis

- Owner mengunggah **gambar QRIS** toko di **Settings → Payment**. Selama belum diunggah, QRIS tetap "coming soon".
- Kasir pilih QRIS → gambar tampil besar + "Bayar tepat Rp X" → tamu bayar → kasir cek bukti di HP tamu → **Pembayaran diterima**. Batal → bisa pilih Tunai.
- Tanpa kembalian, **tanpa nomor referensi** (keputusan 18 Des).
- Berlaku di Pay bill dine-in, Pay now takeaway, dan split per item.
- Laporan penjualan & tutup shift menampilkan QRIS terpisah; kas shift sudah hanya menghitung Tunai (`ShiftService::cashTotals`).
- **Debit tetap coming soon.**
- Risiko: QRIS statis tidak terhubung ke bank; kebenaran pembayaran bergantung pada pengecekan kasir.

## 10. Order Status (layar TV) — filter

- Pengaturan di **Settings → Queue display**: **All orders** / **Takeaway only** (bawaan: Takeaway only, seperti sekarang).
- All orders: dine-in ikut tampil dengan **nama meja** (dine-in tidak punya nomor ambil).
- File: `app/Http/Controllers/QueueController.php`, `resources/js/pages/queue/index.tsx`, Settings.

## 11. Seluruh baris tabel bisa diklik

- Klik di mana saja pada baris → **aksi utama** (Edit / Lihat detail). Kursor tangan saat hover.
- Tombol lain di kolom action (Hapus, Nonaktifkan, Cetak, …), checkbox, toggle, dan link tidak memicu aksi utama.
- Keyboard: Tab + Enter.
- Pengecualian: tabel berisi isian (Stock opname hitung, form Goods Receipt).
- Berlaku di ±14 halaman bertabel; daftar aksi utama per halaman dibuat saat pengerjaan.

## 12. Stock opname langsung ke lembar kerja

- **Start count** tanpa modal: langsung lembar kerja berisi **semua bahan aktif**, judul otomatis ("Opname 18 Des 2026"). Kalau ada opname belum selesai → **Lanjutkan count**.
- Kolom: Bahan · Satuan · **Stok sistem** · **Jumlah fisik** · **Difference** (hijau lebih / merah kurang / abu 0) · Catatan.
- **Jumlah fisik kosong = sama dengan stok sistem** (Difference 0), boleh dikirim.
- Blind count dihapus. Pengaman: saat approve, Owner melihat ringkasan "X diisi, Y dikosongkan (dianggap sama)" dan baris kosong ditandai.
- Persetujuan Owner tetap ada. Pemilihan cakupan (kategori/bahan) hilang.

## 13. Tab Options di form menu

- **13a.** Kolom Min / Max / harga pilihan: kosong + placeholder (lihat revisi 14).
- **13b.** Placeholder pilih bahan "Ingredient" → **"Pick ingredient"** (tab Options dan Recipe).
- **13c.** Pesan validasi ramah, dalam Inggris sederhana, untuk semua form bertingkat (Menu, Bundle, Goods Receipt, Stock opname). Contoh:
  - `The option_groups.0.choices.2.name field is required.` → **Choice 3 in option 1 needs a name.**
  - `option_groups.0.name` → **Option 1 needs a name, like "Temperature".**
  - Max < Min → **Option 1: Max can't be smaller than Min.**
  - `recipe.1.ingredient_id` → **Recipe row 2: pick an ingredient.**

## 14. Kolom angka konsisten di seluruh aplikasi

- Kolom angka/rupiah: **kosong + placeholder abu-abu** nilai bawaan (`0`, `1`, `Rp 0`); diklik langsung bisa mengetik.
- Kosong pada kolom tidak wajib → disimpan sebagai nilai bawaan. Form edit: nilai 0 tersimpan tampil kosong + placeholder 0.
- **Pengecualian (wajib diisi):** Uang diterima (tunai), Modal awal Start shift ("Enter the cash in the drawer, or 0"), Harga menu, Jumlah & harga baris Goods Receipt. Stock opname: kosong = stok sistem (placeholder = angka stok sistem).
- Sebisa mungkin di komponen input bersama; ±15 form.

## 15. Pilihan menu terkunci saat Max tercapai

- Contoh: Cheese Burger di staging (min 1, max 2, 3 pilihan).
- Saat jumlah terpilih = Max, pilihan yang belum dipilih **redup & tidak bisa diketuk**; batal pilih → aktif lagi.
- Judul grup menampilkan **"2 of 2 selected"**.
- Max = 1: tetap mengganti pilihan (tanpa kunci).
- Beda tampilan dengan pilihan "unavailable" (bahan habis).
- Berlaku juga di menu QR tamu (komponen sama). File: `resources/js/components/item-sheet.tsx`.

## 16. Diskon: toggle Rp / % beranimasi

- Toggle **Rp | %** menempel di dalam kolom diskon (per item dan seluruh bill).
- Sorotan **meluncur** (±200 ms) saat berganti; tanpa animasi kalau perangkat memakai "reduce motion". Keyboard: Tab + panah.
- Rp: titik ribuan otomatis. %: 1–100 ("Max 100%"). Ganti mode → kolom dikosongkan.
- Cara lama mengetik `%` manual dihapus. Server tidak berubah.
- Komponen baru **SegmentedToggle** (gabungan gaya Switch + Tabs segmented), bisa dipakai ulang (mis. revisi 10).
- File: `payment-dialog.tsx` (+ `split-dialog.tsx` bila ada diskon), komponen baru, tes.

## 17. Aplikasi responsif untuk mobile

- Pekerjaan paling besar; dikerjakan **terakhir**, setelah revisi lain (banyak revisi mengubah tampilan yang sama).
- Phase 4 sudah memperbaiki sebagian tampilan HP; sisanya perlu audit per halaman di lebar 375 px (HP) dan 768 px (tablet).
- Usulan bertahap, urut prioritas (perlu konfirmasi):
  1. Owner di HP: Dashboard, Insights, laporan, notifikasi, persetujuan (opname, refund).
  2. Kasir di tablet: POS, Open bills, pembayaran.
  3. Dapur di tablet: Kitchen Display, terima barang, waste, stock opname.
  4. Halaman master/pengaturan (Menu, Bahan, Supplier, Users, Roles, Settings).
- Tabel lebar di HP: kolom penting saja + baris bisa diklik (revisi 11), atau tampilan kartu.
- Tes: browser test di ukuran HP & tablet untuk halaman utama tiap tahap.

---

## Tunda dari sebelum presentasi (tetap masuk antrean)

- Teks Gemini di Insights dalam Bahasa Indonesia, termasuk template cadangan dan validator angka.
- Label "Accuracy" → "Rata-rata selisih".
- Hari yang belum selesai tidak digambar sebagai penurunan.
- Ruang kosong saat hanya satu kartu Insights tampil.
- Deploy maple-queue yang selalu gagal (butuh log deploy).
- Layanan scheduler di Dokploy.
