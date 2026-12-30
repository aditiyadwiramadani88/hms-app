---
description: Aturan kerja Antigravity untuk repo hms-source agar selalu memberi konfirmasi terkait apa saja yang perlu di-update.
---

# Aturan Agent Antigravity (`hms-source`)

Setiap kali mengerjakan analisis, perbaikan bug, atau perubahan kode di repository ini, agent **wajib** mengikuti aturan konfirmasi berikut:

## 1. Selalu Mention & Konfirmasi Apa yang Perlu Di-update
- **Saat investigasi / audit masalah**: Jelaskan akar masalah terlebih dahulu, sebutkan semua file atau halaman lain yang terdampak/serupa, lalu **minta konfirmasi user** bagian mana saja yang perlu ikut di-update sebelum mengedit file di luar scope permintaan.
- **Jangan diam-diam mengubah layout, alur bisnis, atau file tambahan** yang belum disetujui user. Jika menemukan bug tambahan atau peluang refactor di sekitar area kerja, catat dan tanyakan konfirmasi apakah perlu di-update juga.

## 2. Konfirmasi Sebelum Aksi Berdampak (Git, DB, Docker/Server)
- Kecuali user sudah meminta secara eksplisit di pesan terakhir, selalu **minta konfirmasi dulu** sebelum menjalankan:
  - `git push` atau mengubah branch remote.
  - Migrasi database (`php artisan migrate`), seeder, atau perubahan data massal.
  - Restart/rebuild container Docker atau menjalankan script update server (`autopull.sh`).

## 3. Ringkasan Konfirmasi Setelah Update / Push
Setiap kali selesai melakukan update atau `git push`, selalu tutup dengan bagian singkat **"Konfirmasi Update Lanjutan"** yang menyebutkan:
1. Apakah ada langkah lanjutan yang perlu dijalankan (mis. `git pull` / `autopull.sh` di server atau Docker, `php artisan optimize:clear`, `php artisan view:clear`, `php artisan migrate`, atau reload Octane).
2. Apakah ada temuan tambahan di halaman/file lain yang disarankan untuk ikut di-update.

## 4. Catatan Teknis Penting Codebase
- **Kategori Inventory**: Kolom `inventories.category` adalah kolom legacy (`amenity`/`supply`). Untuk menampilkan kategori barang di UI maupun API/export, selalu gunakan relasi `inventoryCategory?->name` (dengan eager loading `inventoryCategory`), bukan `$inventory->category`.
