# Tata cara deploy Maple POS di Dokploy (home server)

Panduan langkah demi langkah untuk menjalankan Maple POS di Dokploy pada home server sendiri.
Referensi teknis singkat (daftar env lengkap) ada di [`deploy.md`](deploy.md); dokumen ini urutan kerjanya.

> Nama menu di Dokploy bisa sedikit berbeda antar versi. Kalau tidak sama persis, cari menu dengan fungsi yang sama.

## Gambaran besar

```
Internet ──► Router (port 80/443) ──► Home server ──► Traefik (bawaan Dokploy, HTTPS otomatis)
                                                        ├─ pos.domainmu.com ──► maple-web     (port 8080)
                                                        └─ ws.domainmu.com  ──► maple-reverb  (port 8081)
                                                        maple-queue   (tanpa domain)
                                                        maple-db      (Postgres, tanpa domain)
```

Satu image Docker dipakai untuk semua peran; perannya ditentukan oleh **command**:
`web`, `reverb`, `queue` (dan `scheduler`, belum dipakai di Fase 1 — boleh dilewati).

Saran: buat **dua project** — `maple-staging` (branch `development`) dan `maple-production` (branch `main`) — dengan langkah yang sama, domain dan database berbeda.

---

## 0. Persiapan (sekali saja)

1. **Domain & DNS** — di pengelola DNS domainmu, buat dua record `A` ke IP publik rumah:
   - `pos.domainmu.com` → IP rumah
   - `ws.domainmu.com` → IP rumah
   (staging misalnya `pos-staging.` dan `ws-staging.`)
   Kalau IP rumah berubah-ubah, pakai DDNS atau Cloudflare Tunnel.
2. **Router** — teruskan (port forward) **80** dan **443** ke home server. Port 8080/8081 **jangan** di-forward.
3. **Dokploy** sudah terpasang dan bisa dibuka, dan **GitHub** sudah tersambung di *Settings → Git* (GitHub App) dengan akses ke repo `fakhri-rizaldi/maple-pos`.
4. **Siapkan rahasia** di laptop (simpan di password manager, jangan di-commit):
   ```bash
   cd ~/Project/maple-pos
   php artisan key:generate --show          # → APP_KEY (base64:...)
   openssl rand -hex 16                     # → REVERB_APP_KEY
   openssl rand -hex 32                     # → REVERB_APP_SECRET
   openssl rand -hex 24                     # → password database
   ```
   Pilih juga `OWNER_USERNAME` dan `OWNER_PIN` (6 angka, **bukan** 123456).

---

## 1. Buat project

*Dashboard → Projects → Create Project* → nama `maple-staging`.

## 2. Database Postgres

1. Di project: *Create Service → Database → PostgreSQL*.
2. Isi: name `maple-db`, database `maple_pos`, user `maple`, password (dari langkah 0), versi **17**.
3. *Deploy*. Catat **Internal Host** yang ditampilkan Dokploy (dipakai untuk `DB_HOST`).
4. Jangan buka port database ke luar (biarkan *External Port* kosong).

## 3. Aplikasi `maple-web` (build dari GitHub)

1. *Create Service → Application* → name `maple-web`.
2. **General / Provider**: GitHub → repo `fakhri-rizaldi/maple-pos` → branch `development` (production: `main`) → **Build Type: Dockerfile**, path `Dockerfile`, context `.`.
3. **Environment** — tempel (ganti nilai `<...>`):
   ```
   APP_NAME="Maple POS"
   APP_ENV=production
   APP_DEBUG=false
   APP_KEY=<APP_KEY>
   APP_URL=https://pos.domainmu.com
   APP_TIMEZONE=Asia/Jakarta
   SESSION_SECURE_COOKIE=true
   LOG_CHANNEL=stderr
   DB_CONNECTION=pgsql
   DB_HOST=<internal host maple-db>
   DB_PORT=5432
   DB_DATABASE=maple_pos
   DB_USERNAME=maple
   DB_PASSWORD=<password database>
   SESSION_DRIVER=database
   CACHE_STORE=database
   QUEUE_CONNECTION=database
   BROADCAST_CONNECTION=reverb
   REVERB_APP_ID=maple
   REVERB_APP_KEY=<REVERB_APP_KEY>
   REVERB_APP_SECRET=<REVERB_APP_SECRET>
   REVERB_HOST=ws.domainmu.com
   REVERB_PORT=443
   REVERB_SCHEME=https
   OWNER_USERNAME=<username owner>
   OWNER_PIN=<6 angka>
   ```
4. **Build Args / Build-time variables** (bagian terpisah dari env biasa — nilainya ditanam ke JavaScript saat build):
   ```
   VITE_APP_NAME=Maple POS
   VITE_REVERB_APP_KEY=<REVERB_APP_KEY yang sama>
   VITE_REVERB_HOST=ws.domainmu.com
   VITE_REVERB_PORT=443
   VITE_REVERB_SCHEME=https
   ```
   Kalau nilai `VITE_*` berubah, **redeploy** `maple-web` (build ulang).
5. **Domains**: host `pos.domainmu.com`, container port **8080**, HTTPS on, certificate **Let's Encrypt**.
6. **Advanced → Mounts / Volumes**: tambah volume (misal `maple-uploads`) ke path
   `/var/www/html/storage/app/public` — supaya foto menu & logo tidak hilang saat redeploy.
7. **Replicas: 1** (hanya peran `web` yang menjalankan migrasi).
8. *Deploy*. Build pertama agak lama (unduh paket PHP/npm/Composer + font). Kalau gagal karena jaringan, cukup *Deploy* ulang.
9. Cek: buka `https://pos.domainmu.com/up` → harus tampil OK (HTTP 200).

## 4. Seed pertama (sekali saja)

Di `maple-web` → *Terminal* (atau `docker exec -it <container maple-web> sh` di server):
```sh
su-exec www-data php artisan db:seed --force
```
Ini membuat izin, satuan, kategori menu, dan akun **Owner** dari `OWNER_USERNAME`/`OWNER_PIN`.
Login di `https://pos.domainmu.com` dengan akun itu, lalu **buat Owner kedua** di menu Users (cadangan kalau satu terkunci).

## 5. Aplikasi `maple-reverb` (realtime)

Supaya tidak build 3×, pakai image hasil build `maple-web`:

1. *Create Service → Application* → name `maple-reverb`.
2. **Provider: Docker** → image = nama image `maple-web` di server (lihat di *maple-web → Deployments/Logs*, biasanya nama aplikasinya, mis. `maple-staging-maple-web-xxxx:latest`).
   Alternatif paling gampang (tapi build ulang): provider GitHub yang sama seperti `maple-web` + Dockerfile + build args yang sama.
3. **Advanced → Command**: `/entrypoint.sh reverb`
4. **Environment**: sama persis dengan `maple-web` (boleh tanpa `OWNER_*`).
5. **Domains**: host `ws.domainmu.com`, container port **8081**, HTTPS on, Let's Encrypt. Traefik otomatis meneruskan websocket.
6. **Health check**: matikan health check bawaan untuk aplikasi ini (health check image hanya cocok untuk `web`).
7. *Deploy*. Di log harus muncul `Starting server on 0.0.0.0:8081`.

## 6. Aplikasi `maple-queue`

Sama seperti langkah 5, kecuali:
- name `maple-queue`, **Command** `/entrypoint.sh queue`
- **tanpa domain**, health check dimatikan.

(`maple-scheduler` dengan command `/entrypoint.sh scheduler` belum perlu di Fase 1.)

## 7. Urutan deploy & update

- Urutan: **maple-db → maple-web → maple-reverb → maple-queue**.
- Update kode: push/merge ke branch → *Deploy* `maple-web` (bisa otomatis lewat *Auto Deploy*/webhook GitHub) → setelah selesai, *Redeploy* `maple-reverb` dan `maple-queue` (kalau provider Docker, agar memakai image baru).
- Migrasi database berjalan otomatis setiap `maple-web` start.

## 8. Uji setelah deploy

- [ ] `https://pos.domainmu.com/up` → 200
- [ ] Login Owner berhasil; buat user Kasir dan Dapur.
- [ ] Settings: isi nama outlet, alamat, logo, pajak, ukuran kertas struk.
- [ ] Tables: buat meja, cetak QR, scan dari HP → menu tamu terbuka.
- [ ] Order dari HP → muncul di POS **tanpa refresh** (Reverb jalan) dan berbunyi.
- [ ] Kitchen Display di tablet dapur: tap sekali untuk mengaktifkan suara.
- [ ] TV: buka link "Order TV Display" dari akun Owner (berisi token).
- [ ] Bayar tunai → struk tercetak dari browser.
- [ ] Upload foto menu, redeploy `maple-web`, foto tetap ada (volume benar).

## 9. Backup

- Dokploy: *maple-db → Backups* → jadwal harian ke S3/penyimpanan yang tersedia, **atau**
- cron di host:
  ```sh
  docker exec <container maple-db> pg_dump -U maple -Fc maple_pos > /backups/maple_pos_$(date +%F).dump
  ```
- Backup juga volume `maple-uploads` (foto) sesekali.
- Uji restore sekali ke database staging supaya yakin backup-nya bisa dipakai.

## 10. Kalau ada masalah

| Gejala | Cek |
|---|---|
| Build gagal `ECONNRESET` / `apk` error | Jaringan putus saat unduh paket → *Deploy* ulang |
| `/up` tidak 200 / 502 | Log `maple-web`: biasanya `DB_HOST`/password salah atau `APP_KEY` kosong |
| Order tidak muncul realtime | `maple-reverb` jalan? domain `ws.` HTTPS valid? `VITE_REVERB_*` (build args) sama dengan `REVERB_*`? `maple-queue` jalan? |
| Semua tamu kena limit "too many requests" | Proxy tidak dipercaya: pastikan akses lewat Traefik, bukan port 8080 langsung (`TRUSTED_PROXIES`) |
| Jam "hari ini" di Dashboard salah | `APP_TIMEZONE=Asia/Jakarta` |
| Foto menu hilang setelah redeploy | Volume `/var/www/html/storage/app/public` belum dipasang di `maple-web` |
| Owner terkunci (5× salah PIN) | Terminal `maple-web`: `su-exec www-data php artisan maple:unlock <username>` |
| Struk/halaman lama setelah update | Hard refresh browser kasir (Ctrl+Shift+R) |

## 11. Promosi ke production

1. Uji di staging (bagian 8).
2. Buat PR `development` → `main` di GitHub, merge.
3. Project `maple-production` dengan langkah 1–9, branch `main`, domain production, database & rahasia **berbeda** dari staging.
