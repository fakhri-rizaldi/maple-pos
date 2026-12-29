# Deploy Maple POS ke Render (staging kantor)

Panduan ini memindahkan staging dari homelab (Dokploy, `pos.fakhriproject.my.id`) ke **Render** milik kantor. Kode ada di repo GitLab kantor `git.roketin.com/fakhri.rizaldi/pos-fnb-maple`, dan file upload disimpan di **Cloudflare R2**.

Semua nilai rahasia (password, key, token) diisi langsung di dashboard Render atau Cloudflare. **Jangan** di-commit ke repo dan jangan dikirim lewat chat.

## Gambaran

Satu **web service** Render (`maple-pos`) menjalankan semuanya dalam satu container (`/entrypoint.sh all`), dijaga **supervisord** (proses yang mati otomatis dinyalakan ulang):

| Proses | Fungsi |
|---|---|
| nginx + PHP-FPM | Aplikasi di `$PORT` |
| Reverb | Websocket real-time (POS, KDS, notifikasi). Browser terhubung lewat URL aplikasi yang sama (`/app`), diteruskan nginx ke Reverb di dalam container |
| Queue worker | Antrean job (insight, email PO, broadcast) |
| Scheduler | Jadwal (insight mingguan, pengingat) |

Ditambah satu **Postgres 17** (`maple-db`). Semua ada di `render.yaml` (Render Blueprint). Migrasi database berjalan otomatis saat container start, sebelum aplikasi menerima trafik.

Paket di `render.yaml` adalah **free** untuk demo/uji:
- Service **tidur setelah ±15 menit tanpa pengunjung**. Saat tidur websocket putus, dan kunjungan pertama butuh sekitar 1 menit untuk bangun.
- Postgres gratis **kedaluwarsa** setelah beberapa waktu.

Untuk dipakai kasir sungguhan, ganti `plan` service ke `starter` dan database ke `basic-256mb` (atau lebih), dengan persetujuan CTO.

Domain: untuk sekarang memakai domain bawaan Render (`https://maple-pos.onrender.com`). Pindah ke subdomain kantor (pola `*.roketinapp.com`) nanti: tambahkan domain di Render (Settings → Custom Domains), minta admin DNS menambahkan CNAME ke host Render, lalu ganti `APP_URL` dan `VITE_REVERB_HOST`.

## 1. Siapkan Cloudflare R2 (file upload)

Disk Render **terhapus setiap deploy**, jadi foto menu, logo, QRIS, banner, dan foto nota disimpan di R2.

1. Cloudflare → **R2** → **Create bucket**, misalnya `maple-pos-media`.
2. **Bucket tetap privat** (disarankan, karena ada foto nota supplier): kosongkan `MEDIA_URL`. Foto disalurkan lewat aplikasi di alamat `/media/...`. Foto menu, bundle, kategori, banner, logo, dan QRIS bisa dibuka tanpa login (dipakai menu QR tamu dan layar TV); foto nota pembelian dan foto profil staf hanya untuk staf yang login.
   Alternatif: aktifkan **Public access** (r2.dev atau custom domain) dan isi `MEDIA_URL` dengan URL publiknya. Foto lalu diambil langsung dari R2, tapi semua file, termasuk nota, terbuka bagi siapa pun yang tahu alamatnya.
3. R2 → **Manage R2 API Tokens → Create API token**, izin **Object Read & Write** untuk bucket tadi. Catat:
   - Access Key ID → `MEDIA_KEY`
   - Secret Access Key → `MEDIA_SECRET`
   - Endpoint `https://<account-id>.r2.cloudflarestorage.com` → `MEDIA_ENDPOINT`

## 2. Hubungkan kode ke Render

Render bisa membaca GitLab kantor (`git.roketin.com`) dengan auto-deploy, sama seperti proyek klinik (`roketin-products/clinic-management`).

- Render → **New → Blueprint** → **GitLab** → pilih repo `pos-fnb-maple`.
- Kalau repo tidak muncul, akun GitLab yang terhubung ke Render belum punya akses ke repo ini (repo ada di namespace pribadi `fakhri.rizaldi`). Pindahkan repo ke grup kantor (Settings → General → Advanced → **Transfer project**, misalnya ke `roketin-products`), atau beri akun tersebut akses ke repo.
- Auto-deploy aktif secara default: setiap push ke `development` men-deploy ulang keempat service.

## 3. Buat service dari Blueprint

1. Render → **New → Blueprint** → pilih repo, branch `development`.
2. Render membaca `render.yaml`, lalu menanyakan semua variabel `sync: false`. Isi:

| Variabel | Isi |
|---|---|
| `APP_KEY` | Jalankan di laptop: `php artisan key:generate --show`, lalu tempel nilai `base64:...` |
| `APP_URL` | `https://maple-pos.onrender.com` (sesuaikan kalau Render memberi nama lain) |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | String acak panjang (`openssl rand -hex 16` dan `openssl rand -hex 32`) |
| `VITE_REVERB_APP_KEY` | Sama persis dengan `REVERB_APP_KEY` |
| `VITE_REVERB_HOST` | Host yang sama dengan aplikasi, tanpa `https://`: `maple-pos.onrender.com` |
| `MEDIA_KEY`, `MEDIA_SECRET`, `MEDIA_BUCKET`, `MEDIA_ENDPOINT` | Dari langkah 1. `MEDIA_URL` dikosongkan supaya bucket tetap privat |
| `OWNER_USERNAME`, `OWNER_PIN` | **Wajib.** Akun Owner pertama yang dibuat `db:seed`. PIN 6 angka, bukan 123456 |
| `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | API key Resend dan alamat pengirim di domain yang sudah diverifikasi di Resend. Setelah terisi, ubah `MAIL_MAILER` menjadi `smtp`, supaya email PO ke supplier benar-benar terkirim |
| `GEMINI_API_KEY` | Opsional: narasi AI di Insights. Kosong = teks template |
| `QZ_CERTIFICATE`, `QZ_PRIVATE_KEY` | Opsional: cetak langsung QZ Tray tanpa popup izin (lihat `docs/printer.md`) |

`TRUSTED_PROXIES=*` wajib di Render: router Render menghubungi aplikasi dari `127.0.0.1`. Tanpa ini, alamat CSS/JS ditulis `http://` di halaman `https://`, browser memblokirnya, dan halaman login tampil kosong.

`MAPLE_DEMO_DATA=true` sudah diatur supaya perintah data demo bisa dipakai di staging. **Jangan** dipakai di outlet sungguhan.

3. **Kalau R2 belum siap:** di Environment service, kosongkan `MEDIA_DISK` dan isi `MEDIA_*` lain dengan `-`. Aplikasi jalan, tapi foto yang di-upload **hilang setiap deploy**. Setelah R2 siap, isi nilainya, kembalikan `MEDIA_DISK=s3`, lalu Manual Deploy.
4. **Soal `VITE_*`:** nilai ini ditanam ke JavaScript saat **build** image (lihat `ARG` di `Dockerfile`). Setelah mengubah `VITE_REVERB_HOST` atau `VITE_REVERB_APP_KEY`, jalankan **Manual Deploy → Clear build cache & deploy**.

## 4. Data awal

Pilih salah satu:

- **Mulai bersih:** pastikan `OWNER_USERNAME` dan `OWNER_PIN` sudah terisi, lalu buka Shell service `maple-pos` di Render dan jalankan `php artisan db:seed --force` (membuat akun Owner dan data awal).
- **Pindahkan data homelab:**
  1. Di homelab: `pg_dump --no-owner --no-acl -Fc -h <host> -p <port> -U maple maple_pos > maple.dump`
  2. Ke Render: `pg_restore --no-owner --no-acl -d "<External Database URL dari maple-db>" maple.dump`
  3. Salin isi folder `storage/app/public` homelab ke bucket R2 dengan struktur path yang sama (misalnya pakai `rclone copy`), supaya foto lama tetap muncul.

## 5. Cek setelah deploy

- `https://maple-pos.onrender.com/up` membalas 200.
- Login, buka POS, tambah foto menu → foto tersimpan dan tetap ada setelah redeploy (berarti R2 jalan).
- Buka Kitchen Display di tab lain, kirim pesanan dari POS → muncul tanpa refresh (berarti Reverb jalan).
- Settings → Queue display → buka link TV → tampil sesuai jam buka.

## Catatan

- Homelab Dokploy tetap jalan dengan pengaturan lama (role `web`, `reverb`, `queue`, `scheduler` terpisah). Tanpa `PORT`, container memakai port 8080.
- Variabel `MEDIA_DISK` kosong = file upload di folder lokal (perilaku lama). `MEDIA_DISK=s3` = R2.
