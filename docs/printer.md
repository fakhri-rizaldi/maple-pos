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

## 3. Kalau bermasalah

| Gejala | Penyebab dan solusi |
|---|---|
| *QZ Tray is not connected* | QZ Tray belum jalan, atau izin Chrome ditolak. Jalankan QZ Tray, cek ikon di kiri alamat situs, lalu *Check again*. |
| *QZ Tray did not answer* | Jendela izin QZ Tray tertutup jendela lain. Cari, lalu pilih *Allow*. |
| *… was not found* | Nama printer berubah atau printer dilepas. Pilih ulang. |
| Status terkirim tetapi kertas tidak keluar | Printer mati, kertas habis, atau antrean print komputer tertahan. Terkirim berarti sudah diterima komputer, bukan sudah tercetak. |
| Teks terpotong atau turun baris | Samakan *Paper width* dengan kertasnya. |

Logo tidak ikut tercetak lewat QZ Tray (nama outlet dicetak tebal); logo tetap ada pada *Browser print*.
