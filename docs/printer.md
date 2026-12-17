# Cetak struk langsung ke printer thermal (QZ Tray)

Panduan untuk laptop/PC kasir dengan printer thermal 58/80 mm (mis. iWare XS-80). QZ Tray adalah aplikasi kecil di komputer kasir yang meneruskan struk dari browser ke printer tanpa dialog print.

- Hanya untuk **Windows, macOS, atau Linux**. Tablet dan HP tetap memakai *Browser print*.
- Pengaturan koneksi, printer, dan opsi cetak disimpan **per perangkat** (di browser itu). Ganti browser atau hapus data browser = atur ulang.
- Kalau QZ Tray mati, halaman struk otomatis membuka dialog print browser.

## 1. Pasang di laptop kasir

1. Pasang driver printer, lalu pastikan printer muncul di daftar printer komputer dan bisa mencetak halaman tes.
2. Pasang QZ Tray dari <https://qz.io/download>, lalu jalankan (ikon muncul di dekat jam). Aktifkan *Automatically start* di menu QZ Tray.
3. Buka Maple POS di Chrome/Edge, login, lalu *Settings > Printer & receipt*.
4. **Connection**: pilih *QZ Tray (direct print)*. Kalau Chrome meminta izin mengakses aplikasi/jaringan lokal, pilih *Allow*. Kalau jendela QZ Tray muncul, pilih *Allow*.
5. **Printer on this computer**: pilih printer thermalnya. **Paper width**: 80 mm, lalu *Save changes*.
6. Klik **Test print**. Struk contoh keluar; laci kas ikut terbuka kalau tersambung ke printer.

Tanpa langkah 2 di bawah, QZ Tray meminta *Allow* berulang kali karena permintaannya tidak bertanda tangan.

## 2. Hilangkan dialog "Allow" (sekali saja)

1. Di laptop kasir: ikon QZ Tray > *Advanced > Site Manager > + > Create New*, jawab *Yes*. Muncul folder *QZ Tray Demo Cert* di Desktop berisi `digital-certificate.txt` dan `private-key.pem`. QZ Tray di laptop itu langsung mempercayai sertifikat ini.
2. Ubah tiap file menjadi satu baris base64:
   - macOS/Linux: `base64 < digital-certificate.txt | tr -d '\n'` dan `base64 < private-key.pem | tr -d '\n'`
   - Windows PowerShell: `[Convert]::ToBase64String([IO.File]::ReadAllBytes("digital-certificate.txt"))`, sama untuk `private-key.pem`
3. Di Dokploy, service `maple-web` > *Environment*, tambahkan lalu *Redeploy*:
   ```
   QZ_CERTIFICATE=<base64 digital-certificate.txt>
   QZ_PRIVATE_KEY=<base64 private-key.pem>
   ```
4. Muat ulang halaman Settings, klik *Test print*, centang *Remember this decision*, lalu *Allow*. Setelah itu tidak ada dialog lagi.

`private-key.pem` adalah rahasia: jangan di-commit dan jangan dikirim lewat chat. Komputer kasir kedua harus mempercayai sertifikat yang **sama**: salin `digital-certificate.txt` ke sana sebagai `override.crt` di folder instalasi QZ Tray, lalu jalankan ulang QZ Tray.

## 3. Isi struk dan tiket dapur

**Receipt content** (Settings > Printer & receipt, izin `settings.printer`) berlaku untuk semua perangkat setelah *Save changes*. Struk di layar, pratinjau, dan cetak langsung mengikuti pilihan yang sama.

| Pilihan | Bawaan | Kalau dimatikan |
|---|---|---|
| Logo | aktif | tidak tampil di struk layar (lewat QZ Tray logo memang tidak dicetak) |
| Address | aktif | alamat tidak dicetak |
| Phone and Instagram | aktif | telepon, WhatsApp, dan Instagram tidak dicetak |
| Cashier name | aktif | baris Cashier hilang |
| Table and guest name | aktif | baris meja dan nama tamu hilang (takeaway tetap mencetak nomor pickup) |
| Tax breakdown | aktif | baris pajak hilang, total tetap dicetak dengan tulisan *TOTAL (incl. tax)* |
| Wi-Fi name and password | mati | nama dan kata sandi Wi-Fi tidak dicetak |
| QR for feedback | mati | tidak ada QR |

- **Wi-Fi**: nama dan kata sandi diambil dari *Tables > Print QR*. Kata sandi hanya dikirim ke halaman struk dan pratinjau printer **selama pilihan ini aktif**; layar lain tidak pernah menerimanya. Tanpa nama jaringan tidak ada yang dicetak. Pratinjau memakai contoh sampai pilihannya disimpan.
- **QR for feedback**: tautan penilaian milik bill itu (`/f/<token>`). Struk pecahan dari satu bill memakai tautan yang sama. Lewat QZ Tray QR dicetak dengan perintah QR bawaan printer (`GS ( k`, model 2, hanya byte di bawah 0x80); tautan lebih dari 124 karakter dicetak sebagai teks. Tamu menilai tiap menu yang dibeli 1-5 bintang, komentar opsional (maks. 200 karakter), satu kali. Tautan bill yang belum lunas atau sudah di-refund tidak bisa dipakai.
- **Tiket dapur** (per perangkat, Settings > Printer & receipt > Printing, hanya dengan QZ Tray, bawaan mati): tercetak di printer perangkat ini saat perangkat ini menerima pesanan QR, mengirim pesanan dine-in ke dapur, atau membayar takeaway. Sekali per pesanan, isinya nomor pesanan, meja atau nomor pickup, nama tamu, jam, lalu menu dengan jumlah, opsi, dan catatan dalam huruf besar (nama bundle sebagai judul), tanpa harga. Kalau gagal tercetak muncul pemberitahuan dan pesanan tetap jalan. Nyalakan hanya kalau dapur tidak memakai Kitchen Display.

*Tables* juga punya tombol **Download PNG** di sheet satu meja: gambar tent A6 (1240 x 1748 px, 300 dpi) untuk dicetak di tempat lain. Wi-Fi tidak ikut di gambar ini; pakai *Print* kalau tent perlu Wi-Fi.

## 4. Kalau bermasalah

| Gejala | Penyebab dan solusi |
|---|---|
| *QZ Tray is not connected* | QZ Tray belum jalan, atau izin Chrome ditolak. Jalankan QZ Tray, cek ikon di kiri alamat situs, lalu *Check again*. |
| *QZ Tray did not answer* | Jendela izin QZ Tray tertutup jendela lain. Cari, lalu pilih *Allow*. |
| *… was not found* | Nama printer berubah atau printer dilepas. Pilih ulang. |
| Status terkirim tetapi kertas tidak keluar | Printer mati, kertas habis, atau antrean print komputer tertahan. Terkirim berarti sudah diterima komputer, bukan sudah tercetak. |
| Teks terpotong atau turun baris | Samakan *Paper width* dengan kertasnya. |

Logo tidak ikut tercetak lewat QZ Tray (nama outlet dicetak tebal); logo tetap ada pada *Browser print*. QR feedback ikut tercetak di keduanya.
