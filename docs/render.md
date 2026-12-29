# Deploy Maple POS ke Render (staging kantor)

Panduan ini memindahkan staging dari homelab (Dokploy, `pos.fakhriproject.my.id`) ke **Render** milik kantor. Kode ada di repo GitLab kantor `git.roketin.com/fakhri.rizaldi/pos-fnb-maple`, dan file upload disimpan di **Cloudflare R2**.

Semua nilai rahasia (password, key, token) diisi langsung di dashboard Render atau Cloudflare. **Jangan** di-commit ke repo dan jangan dikirim lewat chat.

## Gambaran

Satu image Docker (`Dockerfile`) dijalankan dalam empat peran (`docker/entrypoint.sh`):

| Service Render | Jenis | Perintah | Fungsi |
|---|---|---|---|
| `maple-web` | Web | `/entrypoint.sh web` | Aplikasi (nginx + PHP-FPM) di `$PORT` |
| `maple-reverb` | Web | `/entrypoint.sh reverb` | Websocket real-time (POS, KDS, notifikasi) |
| `maple-queue` | Background worker | `/entrypoint.sh queue` | Antrean job (insight, email PO, broadcast) |
| `maple-scheduler` | Background worker | `/entrypoint.sh scheduler` | Jadwal (insight mingguan, pengingat) |
| `maple-db` | Postgres 17 | – | Database |

Semua sudah ditulis di `render.yaml` (Render Blueprint). Migrasi database berjalan di **pre-deploy command** `maple-web` (`/entrypoint.sh migrate`), sebelum versi baru menerima trafik.

## 1. Siapkan Cloudflare R2 (file upload)

Disk Render **terhapus setiap deploy**, jadi foto menu, logo, QRIS, banner, dan foto nota disimpan di R2.

1. Cloudflare → **R2** → **Create bucket**, misalnya `maple-pos-media`.
2. Bucket → **Settings → Public access**: aktifkan **r2.dev subdomain**, atau hubungkan custom domain (misalnya `media.roketin.com`). Catat URL publiknya; itu nilai `MEDIA_URL`.
3. R2 → **Manage R2 API Tokens → Create API token**, izin **Object Read & Write** untuk bucket tadi. Catat:
   - Access Key ID → `MEDIA_KEY`
   - Secret Access Key → `MEDIA_SECRET`
   - Endpoint `https://<account-id>.r2.cloudflarestorage.com` → `MEDIA_ENDPOINT`

## 2. Hubungkan kode ke Render

Render terhubung langsung ke **GitHub, GitLab.com, dan Bitbucket**. Repo kantor ada di **GitLab self-hosted** (`git.roketin.com`). Cek dulu di dashboard Render (New → Blueprint → Connect GitLab) apakah instance kantor bisa dipilih. Kalau tidak bisa, pilih salah satu:

- **A. GitLab CI → Container Registry → Render (disarankan untuk self-hosted).** GitLab CI membangun image dari `Dockerfile` dan mendorongnya ke registry GitLab kantor. Setiap service Render dibuat dengan **"Deploy an existing image"** dari registry itu (beri Render kredensial registry). CI lalu memanggil **Deploy Hook** tiap service. `render.yaml` tetap jadi acuan isi env, tapi service dibuat manual.
- **B. Mirror.** GitLab kantor → Settings → Repository → **Mirroring repositories** ke repo privat di GitLab.com atau GitHub milik kantor. Render terhubung ke repo mirror itu, dan Blueprint `render.yaml` bisa dipakai langsung.

Keputusan ini sebaiknya dikonfirmasi ke CTO.

## 3. Buat service dari Blueprint (kalau repo bisa terhubung)

1. Render → **New → Blueprint** → pilih repo, branch `development`.
2. Render membaca `render.yaml`, lalu menanyakan semua variabel `sync: false`. Isi:

| Variabel | Isi |
|---|---|
| `APP_KEY` | Jalankan di laptop: `php artisan key:generate --show`, lalu tempel nilai `base64:...` |
| `APP_URL` | URL `maple-web`, misalnya `https://maple-web.onrender.com` (bisa diisi setelah service jadi) |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | String acak panjang (misalnya dari `openssl rand -hex 16`) |
| `VITE_REVERB_APP_KEY` | Sama persis dengan `REVERB_APP_KEY` |
| `VITE_REVERB_HOST` | Host publik `maple-reverb`, misalnya `maple-reverb.onrender.com` (tanpa `https://`) |
| `MEDIA_KEY`, `MEDIA_SECRET`, `MEDIA_BUCKET`, `MEDIA_ENDPOINT`, `MEDIA_URL` | Dari langkah 1 |

3. **Penting soal `VITE_*`:** nilai ini ditanam ke JavaScript saat **build** image (lihat `ARG` di `Dockerfile`). Pastikan Render meneruskannya sebagai build argument. Setelah mengubah `VITE_REVERB_HOST`, lakukan **Manual Deploy → Clear build cache & deploy** pada `maple-web`.
4. Paket di `render.yaml`: service `starter`, database `basic-256mb`, region Singapore. Sesuaikan dengan persetujuan kantor. Paket gratis Render **tidak cocok** untuk POS: service tidur saat sepi dan database gratis kedaluwarsa.

## 4. Data awal

Pilih salah satu:

- **Mulai bersih:** buka Shell `maple-web` di Render, lalu `php artisan db:seed --force` (membuat akun Owner dan data awal).
- **Pindahkan data homelab:**
  1. Di homelab: `pg_dump --no-owner --no-acl -Fc -h <host> -p <port> -U maple maple_pos > maple.dump`
  2. Ke Render: `pg_restore --no-owner --no-acl -d "<External Database URL dari maple-db>" maple.dump`
  3. Salin isi folder `storage/app/public` homelab ke bucket R2 dengan struktur path yang sama (misalnya pakai `rclone copy`), supaya foto lama tetap muncul.

## 5. Cek setelah deploy

- `https://<maple-web>/up` membalas 200.
- Login, buka POS, tambah foto menu → foto tersimpan dan tetap ada setelah redeploy (berarti R2 jalan).
- Buka Kitchen Display di tab lain, kirim pesanan dari POS → muncul tanpa refresh (berarti Reverb jalan).
- Settings → Queue display → buka link TV → tampil sesuai jam buka.

## Catatan

- Homelab Dokploy tetap jalan dengan pengaturan lama. Perubahan ini kompatibel: tanpa `PORT` dan `SKIP_MIGRATE`, container tetap memakai port 8080 dan migrasi saat start.
- Variabel `MEDIA_DISK` kosong = file upload di folder lokal (perilaku lama). `MEDIA_DISK=s3` = R2.
