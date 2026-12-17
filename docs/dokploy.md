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
                                                        maple-scheduler (tanpa domain)
                                                        maple-db      (Postgres, tanpa domain)
```

Satu image Docker dipakai untuk semua peran; perannya ditentukan oleh **command**:
`web`, `reverb`, `queue`, dan `scheduler` (**wajib** sejak Fase 3b, lihat bagian 6b).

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
   VITE_APP_NAME=Maple POS      # tidak dipakai lagi: nama aplikasi (judul tab) diatur di Settings → General
   VITE_REVERB_APP_KEY=<REVERB_APP_KEY yang sama>
   VITE_REVERB_HOST=ws.domainmu.com
   VITE_REVERB_PORT=443
   VITE_REVERB_SCHEME=https
   ```
   Kalau nilai `VITE_*` berubah, **redeploy** `maple-web` (build ulang).
5. **Domains**: host `pos.domainmu.com`, container port **8080**, HTTPS on, certificate **Let's Encrypt**.
6. **Advanced → Mounts / Volumes** — **wajib**, jangan dilewati: tambah volume bernama `maple-uploads` (tipe *Volume Mount*) ke path
   `/var/www/html/storage/app/public`. Tanpa ini semua foto menu, foto staf, dan logo (Full logo & Mark) **hilang setiap redeploy**
   (disimpan di dalam container, bukan di volume). Detail & daftar service lain ada di bagian 3b.
7. **Replicas: 1** (hanya peran `web` yang menjalankan migrasi).
8. *Deploy*. Build pertama agak lama (unduh paket PHP/npm/Composer + font). Kalau gagal karena jaringan, cukup *Deploy* ulang.
9. Cek: buka `https://pos.domainmu.com/up` → harus tampil OK (HTTP 200).

## 3b. Volume `maple-uploads` (wajib)

Semua unggahan (foto menu, foto staf, Full logo, Mark logo) ditulis ke `storage/app/public`, dan `public/storage` hanya tautan ke sana. Folder itu harus ada di **volume**, kalau tidak hilang saat container diganti.

| Service | Perlu volume? | Alasan |
|---|---|---|
| `maple-web` | **Wajib** | menulis unggahan (Menu, Users, Settings) dan menyajikannya lewat `/storage/...` |
| `maple-queue`, `maple-scheduler`, `maple-reverb` | Belum | kode di peran ini tidak membaca/menulis unggahan (hanya `maple-web` yang memakai `Storage`) |

Aturannya: **setiap service yang membaca atau menulis unggahan harus memasang volume yang sama** (`maple-uploads` → `/var/www/html/storage/app/public`). Kalau suatu saat sebuah job `queue` atau perintah `scheduler` mulai membaca foto, pasang volume itu juga di service tersebut — jangan buat volume kedua dengan nama lain.

Cek (sekali setelah dipasang): upload foto di Menu List, lalu *Redeploy* `maple-web` — foto harus tetap tampil. Dari terminal host: `docker volume ls | grep maple-uploads` harus menampilkan volumenya, dan `docker inspect <container maple-web> --format '{{ json .Mounts }}'` harus memuat tujuan `/var/www/html/storage/app/public`.

**Kalau volume belum terpasang** dan sudah ada unggahan: salin dulu semuanya keluar dari container yang sedang jalan, **sebelum** deploy berikutnya (deploy mengganti container dan unggahan di dalamnya ikut hilang):

```sh
docker ps --format '{{.Names}}' | grep maple-web           # nama container
docker cp <container maple-web>:/var/www/html/storage/app/public ./uploads-backup
ls -R ./uploads-backup | head                               # pastikan fotonya ada
```

Pasang volume, *Deploy*, lalu kembalikan ke container yang baru (volume kosong tidak menimpa apa pun; `chown` oleh entrypoint sudah berjalan saat start, jadi atur ulang pemiliknya setelah menyalin):

```sh
docker cp ./uploads-backup/. <container maple-web baru>:/var/www/html/storage/app/public/
docker exec <container maple-web baru> chown -R www-data:www-data storage/app/public
```

Cek: foto tampil di Menu List; *Redeploy* sekali lagi dan foto tetap ada. Simpan `uploads-backup` sampai itu terbukti.

Entrypoint menjalankan `chown -R www-data storage` setiap start, jadi izin menulis ke volume yang baru dibuat (milik root) diperbaiki otomatis.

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

## 6b. Aplikasi `maple-scheduler` (wajib)

Sejak Fase 3b ada tugas terjadwal. Tanpa service ini aplikasi tetap jalan, tetapi hal-hal berikut **berhenti diam-diam**:

| Tugas (tiap berapa lama) | Yang berhenti kalau scheduler mati |
|---|---|
| `notifications:run order-late` (tiap menit) | notifikasi "Order late" untuk pesanan yang kelamaan di dapur |
| `notifications:run staff` (tiap 5 menit) | notifikasi staf terlambat / tidak masuk (setelah jam kerja berakhir) |
| `notifications:run suppliers` (tiap 5 menit) | pengingat pengiriman supplier hari ini dan tagihan supplier yang jatuh tempo |
| `notifications:run summary` (tiap 5 menit) | ringkasan penjualan harian di lonceng Owner |
| `attendance:auto-close` (tiap jam) | clock-out yang lupa baru ditutup saat ada yang clock in / membuka laporan (tidak ada yang terblokir, tapi telat) |
| `notifications:prune` (03:30) | notifikasi lama menumpuk di database |
| `insights:weekly` (dicek tiap 5 menit, jalan Senin 05:00 kecuali diubah; dikerjakan `maple-queue`) | prediksi dan kartu Insights tidak diperbarui |

Notifikasi yang dipicu aksi (refund, void, selisih kas, stok menipis, dst.) tetap jalan tanpa scheduler.

Cara menambahkan — service sendiri dari **image yang sama** seperti `maple-queue`:

1. *Create Service → Application* → name `maple-scheduler`, provider/image sama dengan `maple-queue` (image `maple-web`, atau GitHub + Dockerfile + build args yang sama).
2. **Advanced → Command**: `/entrypoint.sh scheduler` (menjalankan `config:cache` lalu `php artisan schedule:work`, yang membangunkan scheduler tiap menit; **bukan** cron).
3. **Environment**: sama persis dengan `maple-web` (database, `APP_KEY`, `APP_TIMEZONE`, `REVERB_*` karena notifikasi disiarkan lewat Reverb). `OWNER_*` boleh dihilangkan.
4. **Tanpa domain**, **health check dimatikan** (HEALTHCHECK bawaan image memeriksa port 8080 yang hanya ada di `web`; kalau dibiarkan, service ini terlihat *unhealthy* terus dan di-restart).
5. **Replicas: 1.** Dua scheduler menjalankan setiap tugas dua kali (kunci `withoutOverlapping` dan kunci dedupe notifikasi menahan sebagian besar, tetapi jangan diandalkan).
6. *Deploy*, dan masukkan ke urutan deploy/update (bagian 7).

Cara memastikan jalan:
- *maple-scheduler → Logs*: tiap menit muncul baris `Running [...] notifications:run order-late ... DONE` (sekali per 5 menit untuk tugas lain). Log kosong = tidak jalan.
- Terminal service itu: `su-exec www-data php artisan schedule:list` menampilkan ketujuh tugas beserta "Next Due"; `ps` menunjukkan proses `php artisan schedule:work`.
- Kalau service terus restart, lihat log: biasanya `.env`/variabel database tidak sama dengan `maple-web`.

## 6c. Insights & Forecast dan Gemini (opsional)

Semua angka di *Reports → Insights & Forecast* dihitung Maple sendiri. Gemini hanya menulis kalimat di kartu ringkasan; **tanpa key halaman tetap jalan** dengan teks template, tanpa error.

Yang dikirim ke Gemini: nama menu dan bahan, hari, dan persen. Tidak pernah: rupiah, harga, HPP, nama outlet, nama staf, nama atau no. HP tamu. Di paket gratis Google boleh memakai isi permintaan untuk meningkatkan produknya; di paket berbayar tidak.

**Membuat key (gratis):**

1. Buka <https://aistudio.google.com/apikey> dan login dengan akun Google milik outlet.
2. *Create API key* → pilih project (akun baru otomatis punya satu) → salin key-nya. Simpan di password manager; jangan dikirim lewat chat atau di-commit.
3. Kalau key-nya belum dibatasi: *Add restrictions → Restrict to Gemini API only*. Google menolak key tanpa batasan.

**Memasang di Dokploy:**

1. Tambahkan di *Environment* **`maple-web` dan `maple-queue`**, dengan nilai yang sama. `maple-queue` yang menghubungi Gemini; `maple-web` hanya menampilkan status "Connected".
   ```
   GEMINI_API_KEY=<key dari AI Studio>
   GEMINI_MODEL=gemini-4-hydrogen
   ```
   `GEMINI_MODEL` boleh dihilangkan (itu nilai bawaannya). Ganti hanya kalau Google menghentikan model ini; cek <https://aistudio.google.com/docs/pricing> (kolom *Free Tier*) dan <https://aistudio.google.com/docs/deprecations>. Pilih model Gemini 3 ke atas.
2. *Redeploy* **kedua** service. Mengubah env tanpa redeploy tidak berpengaruh.
3. Cek: *Settings → Insights*, bagian Gemini, tertulis **Connected**. Lalu *Reports → Insights & Forecast → Refresh*: setelah selesai ada tanda **Gemini** di kartu ringkasan.

| Yang terlihat | Artinya |
|---|---|
| "No key: template texts are used" | `GEMINI_API_KEY` belum ada di `maple-web`, atau belum di-redeploy |
| "Connected", tapi tidak ada tanda Gemini dan tidak ada catatan apa pun | key belum ada di `maple-queue`, Gemini dimatikan di Settings, atau belum ada run baru |
| "AI explanation not available yet" | Gemini ditanya tapi gagal atau teksnya ditolak. Alasannya di log `maple-queue` (cari `Insights:`): `HTTP 400/401/403` = key salah, `HTTP 404` = nama model salah, `HTTP 429` = jatah gratis habis, coba lagi nanti |
| "Nothing has started this for over a minute" | `maple-queue` mati |

**Jadwal:** run mingguan (Senin 05:00, bisa diubah di Settings) butuh `maple-scheduler` **dan** `maple-queue`. Tombol *Refresh* hanya butuh `maple-queue`, jadi tetap jalan tanpa scheduler.

**Data untuk demo:** prediksi baru muncul setelah 4 minggu penjualan. Di staging/demo, `maple:demo-history` sudah membuat riwayat yang cukup (butuh `MAPLE_DEMO_DATA=true`, semua bill dan shift tertutup). **Jangan di production.** Di terminal `maple-web`:
```sh
su-exec www-data php artisan maple:demo-history --days=35     # sekitar 3 detik per hari riwayat, jadi ± 2 menit
```

**Supaya keempat kartu Insights muncul** (peluang, peringatan stok, risiko margin, info), pakai perintah ini. Ia membangun ulang penjualan demo 12 minggu dan hari ini, mengubah stok bahan resep, dan menghapus run Insights lama. Semua penjualan **hari ini** ikut dihapus. Hanya untuk staging. Jalankan di latar (± 5 menit), jadi tetap jalan walaupun terminal terputus:
```bash
cd /var/www/html
nohup su-exec www-data php artisan maple:demo-insights --until=16:00 --site=pos.fakhriproject.my.id > /tmp/demo.log 2>&1 &
tail -f /tmp/demo.log        # Ctrl+C hanya menutup tampilan log
```
Kalau terhenti di tengah, jalankan lagi dari awal.
Kalau riwayat demo yang lebih pendek sudah ada, tambahkan `--fresh` (hanya menghapus data demo). Setelah itu klik *Refresh* di halaman Insights.

## 7. Urutan deploy & update

- Urutan: **maple-db → maple-web → maple-reverb → maple-queue → maple-scheduler**.
- Update kode: push/merge ke branch → *Deploy* `maple-web` (bisa otomatis lewat *Auto Deploy*/webhook GitHub) → setelah selesai, *Redeploy* `maple-reverb`, `maple-queue`, dan `maple-scheduler` (kalau provider Docker, agar memakai image baru).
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
- [ ] `maple-scheduler` hidup: log-nya berisi baris `Running [...]` tiap menit.

## 9. Backup

- Dokploy: *maple-db → Backups* → jadwal harian ke S3/penyimpanan yang tersedia, **atau**
- cron di host:
  ```sh
  docker exec <container maple-db> pg_dump -U maple -Fc maple_pos > /backups/maple_pos_$(date +%F).dump
  ```
- Backup juga volume `maple-uploads` (foto) sesekali, mis.
  `docker run --rm -v maple-uploads:/data -v /backups:/out alpine tar czf /out/maple_uploads_$(date +%F).tgz -C /data .`
- Uji restore sekali ke database staging supaya yakin backup-nya bisa dipakai.

## 10. Kalau ada masalah

| Gejala | Cek |
|---|---|
| Build gagal `ECONNRESET` / `apk` error | Jaringan putus saat unduh paket → *Deploy* ulang |
| `/up` tidak 200 / 502 | Log `maple-web`: biasanya `DB_HOST`/password salah atau `APP_KEY` kosong |
| Order tidak muncul realtime | `maple-reverb` jalan? domain `ws.` HTTPS valid? `VITE_REVERB_*` (build args) sama dengan `REVERB_*`? `maple-queue` jalan? |
| Semua tamu kena limit "too many requests" | Proxy tidak dipercaya: pastikan akses lewat Traefik, bukan port 8080 langsung (`TRUSTED_PROXIES`) |
| Jam "hari ini" di Dashboard salah | `APP_TIMEZONE=Asia/Jakarta` |
| Foto menu / logo hilang setelah redeploy | Volume `maple-uploads` belum dipasang di `maple-web` — lihat "Foto atau logo hilang setelah redeploy" di bawah |
| Notifikasi "Order late", staf terlambat, ringkasan harian tidak pernah muncul | `maple-scheduler` belum dibuat / mati (bagian 6b) |
| Owner terkunci (5× salah PIN) | Terminal `maple-web`: `su-exec www-data php artisan maple:unlock <username>` |
| Struk/halaman lama setelah update | Hard refresh browser kasir (Ctrl+Shift+R) |

### Masalah server yang pernah terjadi (15–16 Des 2026)

Empat masalah ini ditemukan di home server dan semuanya berakhir sebagai "deploy macet" atau "data hilang". Perbaikan di bawah dilakukan di **host server** (SSH), bukan di Dokploy. Jangan menaruh password, token, atau alamat privat server di dokumen ini atau di tiket.

#### 1. Pull image timeout lewat IPv6

- **Gejala:** deploy berhenti di tahap unduh image / build, error seperti `i/o timeout`, `context deadline exceeded`, atau `dial tcp [2606:...]:443` (alamat IPv6 di pesan). Berhasil kalau diulang beberapa kali, atau tidak sama sekali.
- **Cek:** di host, `curl -4 -sI https://ghcr.io | head -1` jalan cepat, sedangkan `curl -6 -sI --max-time 10 https://ghcr.io` macet; `docker pull` ke image yang sama macet di alamat IPv6.
- **Perbaikan:** matikan IPv6 di host (rute IPv6 server ini tidak bekerja, sedangkan resolver tetap memberi alamat IPv6 lebih dulu):
  ```sh
  printf 'net.ipv6.conf.all.disable_ipv6=1\nnet.ipv6.conf.default.disable_ipv6=1\n' | sudo tee /etc/sysctl.d/99-disable-ipv6.conf
  sudo sysctl --system
  sudo systemctl restart docker
  ```
  Lalu *Deploy* ulang. Cek `curl -6` tidak lagi dipakai dan `docker pull` selesai dalam hitungan detik.

#### 2. Container tidak bisa resolve nama (DNS)

- **Gejala:** build gagal di `npm ci` / `composer install` / `apk add` dengan `EAI_AGAIN`, `Temporary failure in name resolution`, `Could not resolve host`; atau container jalan tetapi tidak bisa menjangkau `maple-db` / SMTP. Dari host sendiri internet normal.
- **Penyebab di server ini:** Docker memakai resolver host lewat `172.17.0.1` (gateway jaringan bawaan Docker), dan firewall host menjatuhkan UDP 53 dari jaringan Docker. Resolver host (`systemd-resolved`) hanya mendengarkan di `127.0.0.53`, jadi tidak ada yang menjawab di `172.17.0.1`.
- **Cek:** pertama tahu firewall mana yang aktif, karena perbaikannya berbeda:
  ```sh
  docker run --rm alpine nslookup registry.npmjs.org     # macet / "timed out" = masalah ini
  grep -A2 '"dns"' /etc/docker/daemon.json               # menunjuk 172.17.0.1
  sudo ufw status | head -1                              # "Status: active" = ufw dipakai; "inactive" = lihat iptables
  sudo iptables -S INPUT | head                          # kebijakan DROP / aturan yang ada
  ```
- **Perbaikan yang benar-benar dipakai di server ini** (`systemd-resolved` + iptables, tanpa ufw). Tiga bagian, semuanya di host:
  1. Biarkan `systemd-resolved` mendengarkan juga di gateway Docker:
     ```sh
     sudo mkdir -p /etc/systemd/resolved.conf.d
     printf '[Resolve]\nDNSStubListenerExtra=172.17.0.1\n' | sudo tee /etc/systemd/resolved.conf.d/docker-dns.conf
     sudo systemctl restart systemd-resolved
     ```
  2. Arahkan Docker ke alamat itu: di `/etc/docker/daemon.json` pastikan ada `"dns": ["172.17.0.1"]` (gabungkan dengan isi yang sudah ada, jangan menimpa), lalu `sudo systemctl restart docker` (baca peringatan di masalah 3 sebelum restart: ini merestart semua project di host).
  3. Izinkan UDP/TCP 53 dari jaringan Docker lewat iptables, dan buat tetap ada setelah reboot dengan unit systemd kecil, `/etc/systemd/system/docker-dns-allow.service`:
     ```ini
     [Unit]
     Description=Allow DNS from Docker networks to the host resolver
     After=network-online.target docker.service

     [Service]
     Type=oneshot
     RemainAfterExit=yes
     ExecStart=/bin/sh -c 'iptables -C INPUT -s 172.16.0.0/12 -p udp --dport 53 -j ACCEPT 2>/dev/null || iptables -I INPUT -s 172.16.0.0/12 -p udp --dport 53 -j ACCEPT'
     ExecStart=/bin/sh -c 'iptables -C INPUT -s 172.16.0.0/12 -p tcp --dport 53 -j ACCEPT 2>/dev/null || iptables -I INPUT -s 172.16.0.0/12 -p tcp --dport 53 -j ACCEPT'

     [Install]
     WantedBy=multi-user.target
     ```
     ```sh
     sudo systemctl daemon-reload && sudo systemctl enable --now docker-dns-allow.service
     docker run --rm alpine nslookup registry.npmjs.org     # harus menjawab
     ```
- **Varian untuk host yang memakai ufw** (`ufw status` = active): cukup izinkan DNS dari jaringan Docker, tanpa unit di atas (ufw menyimpannya sendiri):
  ```sh
  sudo ufw allow from 172.16.0.0/12 to any port 53 proto udp
  sudo ufw allow from 172.16.0.0/12 to any port 53 proto tcp
  ```
  Bagian 1 dan 2 tetap perlu kalau resolver host belum mendengarkan di `172.17.0.1`.
- `172.16.0.0/12` mencakup jaringan bawaan Docker `172.17.x`–`172.31.x`; kalau Docker memakai rentang lain, sesuaikan dengan `docker network inspect <jaringan>`. Container yang sudah terlanjur jalan tidak perlu diubah; *Deploy*/*Redeploy* ulang service yang gagal.

#### 3. Deploy macet di migrasi atau rollback "paused" karena container database berhenti

- **Gejala:** `maple-web` terus di "running migrations" / tidak pernah sehat; log: `SQLSTATE[08006] ... Connection refused` atau `could not translate host name`. Dokploy menampilkan rollback yang berhenti (*paused*) dan tidak maju. Di aplikasi: semua halaman 500.
- **Cek dulu jenis databasenya**, karena perintahnya berbeda: Dokploy menjalankan database sebagai *service Swarm* atau sebagai container biasa.
  ```sh
  docker service ls | grep maple-db      # ada baris = service Swarm
  docker ps -a | grep maple-db           # container biasa, atau container (task) milik service di atas
  docker inspect -f '{{.HostConfig.RestartPolicy.Name}}' <container maple-db>   # "no" = tidak hidup lagi sendiri
  ```
  Server ini (15 Des) menjalankan `pg-serverbaldi` sebagai container biasa; **cek ulang** sebelum mengikuti salah satu cara di bawah, jangan mengandalkan catatan ini.
- **Perbaikan, container biasa** (`docker service ls` tidak menampilkannya):
  ```sh
  docker update --restart unless-stopped <container maple-db>
  docker start <container maple-db>
  ```
- **Perbaikan, service Swarm:**
  ```sh
  docker service update --force --restart-condition any <service maple-db>
  docker service ps <service maple-db>    # task baru harus Running
  ```
  **Jangan pernah `docker start` container (task) lama dari service Swarm.** Swarm menjalankan task penggantinya sendiri; dua proses Postgres pada satu volume yang sama bisa **merusak data database secara permanen**.
- Setelah database sehat (`docker logs --tail 20 <container maple-db>` menyebut *ready to accept connections*), *Deploy* ulang `maple-web` (dan lanjutkan rollback yang tertahan kalau masih ada). Setiap container service lain (`maple-web`, `reverb`, `queue`, `scheduler`) juga sebaiknya `unless-stopped`: `docker inspect` per container. Cek lagi restart policy-nya setelah database di-*redeploy* dari Dokploy, karena membuat ulang container bisa mengembalikannya.
- **Peringatan `systemctl restart docker`:** perintah ini merestart **semua project di host**, bukan hanya Maple POS. Container yang restart policy-nya `no` tidak ikut hidup lagi dan tetap berhenti. Sebelum merestart Docker, daftar dulu yang akan terdampak dan perbaiki yang `no`:
  ```sh
  docker ps -q | xargs -r docker inspect -f '{{.Name}} {{.HostConfig.RestartPolicy.Name}}' | grep -E ' (no)?$'
  ```
  Setelah restart, `docker ps -a --filter status=exited` untuk melihat apa yang tertinggal berhenti. Lakukan di jam sepi dan beri tahu pemakai project lain.

#### 4. Foto atau logo hilang setelah redeploy

- **Gejala:** foto menu, foto staf, atau logo yang tadinya tampil jadi gambar rusak setelah *Deploy*/*Redeploy* `maple-web`.
- **Cek:** `docker inspect <container maple-web> --format '{{ json .Mounts }}'` tidak memuat tujuan `/var/www/html/storage/app/public`; `docker volume ls | grep maple-uploads` kosong atau volumenya tidak terpasang.
- **Perbaikan:** pasang volume `maple-uploads` di `maple-web` (bagian 3b), *Deploy*. Foto yang sudah hilang **tidak bisa dipulihkan** dari server (hanya ada di container lama yang sudah dihapus): unggah ulang. Cek dengan upload satu foto lalu *Redeploy*.

## 11. Promosi ke production

1. Uji di staging (bagian 8).
2. Buat PR `development` → `main` di GitHub, merge.
3. Project `maple-production` dengan langkah 1–9, branch `main`, domain production, database & rahasia **berbeda** dari staging.
