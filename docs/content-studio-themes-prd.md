# PRD: Tema Konten — rename Pilar dan dialog Atur tema

| Field | Value |
|---|---|
| Status | Draft, menunggu persetujuan owner |
| Owner | Prasetya Group |
| Last updated | 2026-11-15 |
| Branch | `feat/content-studio-themes` (bukan `main`) |
| Decision | [ADR-0018](decisions/0018-content-themes-rename-and-dialog.md) (amandemen ADR-0017) |
| Related | [ADR-0017](decisions/0017-simplified-content-studio-surfaces.md), [design.md](design.md), [data-dictionary.md](data-dictionary.md) |

## 1. Latar belakang

Content Studio memakai istilah **Pilar** untuk tema berulang sebuah brand. Istilah itu terasa kaku dan internal, sehingga operator tidak langsung paham gunanya. Selain itu ditemukan tiga masalah nyata di produksi lokal:

| Temuan | Bukti |
|---|---|
| Sebagian besar item tidak punya pilar | 3 item: 2 tanpa pilar, 1 berpilar (`Edukasi website`) |
| Target persentase tidak dapat diubah dari UI | `target_share` hanya ada di seeder & `prasetya-webworks.json`; tidak ada form |
| Endpoint edit sudah ada tetapi tidak dipakai | `routes/web.php` punya `pillars.store` & `pillars.update`; `routes.ts` punya `contentPillars`/`contentPillar`; **nol** pemakaian di Vue |

Target persentase juga menimbulkan janji yang tidak ditepati: angka 40/25/20/15 tampil di UI, tetapi tidak dapat diatur siapa pun, dan komposisi mingguan tidak pernah dibandingkan secara operasional.

## 2. Tujuan

1. Mengganti istilah yang dilihat pengguna dari **Pilar** menjadi **Tema**, termasuk pesan validasi dan label audit.
2. Menghapus konsep **target persentase** dari UI, payload API, dan validasi, sehingga tema menjadi label murni (selaras semangat ADR-0017).
3. Menyediakan **dialog Atur tema** yang ringkas untuk menambah dan mengubah tema: nama, deskripsi, aktif/nonaktif.
4. Membuat **Komposisi tema minggu ini** bermakna sebagai laporan sebaran, bukan pembanding target.

## 3. Bukan tujuan

- Tidak membuat halaman master data tema tersendiri dan tidak menambah menu sidebar.
- Tidak mengubah `design.md` secara visual di luar teks istilah dan penghapusan penanda target.
- Tidak menambah permission atau role baru.
- Tidak menyentuh modul Campaign, transaksi, atau payment.

## 4. Keputusan yang sudah disetujui owner

| # | Keputusan |
|---|---|
| D1 | Istilah pengguna: **Tema** |
| D2 | Rename menyeluruh: frontend, backend, route name, kelas, kolom DB, tes, dan dokumen |
| D3 | Target persentase **dihapus** dari UI, payload, dan validasi |
| D4 | Dialog **Atur tema** dipertahankan (Opsi X): nama, deskripsi, aktif/nonaktif |
| D5 | Pekerjaan dilakukan di branch `feat/content-studio-themes`, tidak di `main` |

## 5. Istilah

| Sebelum | Sesudah | Catatan |
|---|---|---|
| Pilar | **Tema** | Dipakai di label, kolom, filter, status kosong |
| Tanpa pilar | **Tanpa tema** | |
| Pilar baru… | **Tema baru…** | |
| Nama pilar baru | **Nama tema baru** | |
| Komposisi pilar minggu ini | **Komposisi tema minggu ini** | |
| Total target pilar aktif lebih dari 100% | *dihapus* | Validasi hilang bersama target |
| content.pillar_created | **content.theme_created** | event audit |
| content.pillar_updated | **content.theme_updated** | event audit |

Istilah **Topik** tidak dipakai karena sudah menjadi field terpisah (`content_items.topic`) yang juga dikirim ke prompt AI. Dua hal berbeda tidak boleh bernama sama.

## 6. Perubahan data

### 6.1 Rename tabel dan kolom

| Lama | Baru |
|---|---|
| tabel `content_pillars` | `content_themes` |
| kolom `content_pillars.target_share` | *dihapus* |
| kolom `content_items.content_pillar_id` | `content_items.content_theme_id` |

Migrasi baru (bukan mengubah migrasi lama), dengan `down()` yang mengembalikan struktur semula:

```php
// 1) rename tabel
Schema::rename('content_pillars', 'content_themes');
// 2) drop target_share
Schema::table('content_themes', fn (Blueprint $t) => $t->dropColumn('target_share'));
// 3) rename FK
Schema::table('content_items', fn (Blueprint $t) => $t->renameColumn('content_pillar_id', 'content_theme_id'));
```

Catatan penting untuk reviewer:

- **Drop `target_share` bersifat final.** Nilai 40/25/20/15 hilang. File `resources/content-brands/prasetya-webworks.json` tetap menyimpan key `target_share`; importer harus **mengabaikan** key itu tanpa error.
- Rename kolom FK wajib memakai `doctrine/dbal` atau Laravel versi ini; periksa kompatibilitas `renameColumn` sebelum migrasi produksi.
- Index `(content_brand_id, name)` ikut pindah bersama rename tabel; verifikasi ulang nama index.

### 6.2 Rename kelas dan route

| Lama | Baru |
|---|---|
| `App\Domain\Content\Models\ContentPillar` | `ContentTheme` |
| `App\Domain\Content\Actions\SavePillar` | `SaveTheme` |
| `App\Http\Requests\BackOffice\Content\SavePillarRequest` | `SaveThemeRequest` |
| `pillars.store` | `themes.store` |
| `pillars.update` | `themes.update` |
| `contentPillars()` / `contentPillar()` | `contentThemes()` / `contentTheme()` |
| `pillar` (relasi `ContentItem`) | `theme` |
| `content_pillar_id` di `IdeaPlan`/`ContentPlan` | `content_theme_id` |

Route URL juga ikut berubah: `/content/brands/{brand}/pillars` → `/content/brands/{brand}/themes`.

## 7. Kebutuhan fungsional

### F1 — Rename label pengguna

Semua teks pengguna memakai **Tema**. Titik yang wajib berubah:

| File | Perubahan |
|---|---|
| `features/content/ContentPlanFields.vue` | label `Pilar` → `Tema`, `Tanpa pilar` → `Tanpa tema`, `Pilar baru…` → `Tema baru…`, `Nama pilar baru` → `Nama tema baru` |
| `features/content/ContentFilterFields.vue` | `Semua pilar` → `Semua tema` |
| `features/content/ContentTable.vue` | header kolom `Pilar` → `Tema`, `Tanpa pilar` → `Tanpa tema` |
| `features/content/detail/ContentPlanDialog.vue` | judul/teks pilar → tema |
| `features/content/ContentComposition.vue` | judul `Komposisi pilar minggu ini` → `Komposisi tema minggu ini` |
| `pages/content/ContentCalendarPage.vue` | badge filter `Pilar: …` → `Tema: …`, teks `Tanpa pilar` |
| `pages/content/ContentInsightsPage.vue` | label sebaran pilar → tema |
| `lib/status.ts` | `Pilar ditambahkan` → `Tema ditambahkan`, `Pilar diubah` → `Tema diubah`, event key |
| `ContentDetailsRules.php` | `Pilih pilar yang ada.` → `Pilih tema yang ada.` |
| `UpdateContentDetailsRequest.php` | pesan `new_pillar.prohibits` → `new_theme.prohibits` |
| `ContentBrandController.php` | pesan sukses `Pilar … disimpan.` → `Tema … disimpan.` |
| `SaveTheme.php` | pesan `Pilar ini milik brand lain.`, `Pilar "…" sudah ada.` |
| `ContentRuleValidator.php` | peringatan `inactive_pillar` → `inactive_theme`, teks `Pilar "…" sudah tidak aktif.` |
| `CopyPromptBuilder.php` | key prompt `'pilar'` → `'tema'` |

### F2 — Hapus target persentase

| File | Perubahan |
|---|---|
| `SaveThemeRequest.php` | hapus rule `target_share` |
| `SaveTheme.php` | hapus parameter `$targetShare`, hapus query penjumlahan, hapus validasi total ≤ 100% |
| `ContentBrandPresenter.php` | hapus `targetShare` dari output |
| `ContentCalendarController.php` | hapus `'targetShare' => …` dari payload komposisi |
| `types/content.ts` | hapus `targetShare` dari `PlanOptions.pillars` dan `CompositionEntry` |
| `ContentComposition.vue` | hapus teks `/ target N%` dan elemen penanda garis target |
| `design.md` | perbarui kalimat komposisi |

Form tema final hanya memiliki tiga isian: **nama**, **deskripsi**, **aktif**.

### F3 — Dialog Atur tema

Ditambahkan di halaman Kalender, dibuka dari tombol berlabel teks **Atur tema** (bukan ikon saja), ditempatkan dekat ringkasan Komposisi tema.

Perilaku:

- Menampilkan **semua** tema brand aktif dan nonaktif dalam satu daftar.
- Tiap baris: nama, deskripsi (ringkas), status Aktif/Nonaktif, dan tombol **Ubah**.
- **Tambah tema** membuka form kosong; **Ubah** memuat nilai yang ada.
- Simpan memakai `themes.store` / `themes.update`.
- Duplikat nama ditolak dengan pesan `Tema "…" sudah ada.`
- Tema milik brand lain ditolak dengan `Tema ini milik brand lain.`
- Menonaktifkan tema **tidak** menghapusnya dan tidak mengubah item lama; item lama tetap menampilkan tema itu.
- Perubahan memicu audit `content.theme_created` / `content.theme_updated`.
- Menutup dialog mengembalikan fokus ke tombol pemicu.
- Deskripsi menjelaskan secara eksplisit bahwa tema **bukan** target KPI.

### F4 — Komposisi tema tanpa target

Ringkasan menampilkan jumlah post dan persentase sebaran tiap tema, plus berapa post tanpa tema. Tidak ada pembanding target, tidak ada penanda garis target. Angka tetap disertai teks, bukan warna saja.

## 8. Kriteria penerimaan

- [ ] Tidak ada teks "pilar" yang terlihat pengguna di seluruh Content Studio.
- [ ] Tidak ada referensi `targetShare` / `target_share` di kode aplikasi (kecuali migrasi drop dan file JSON brand).
- [ ] `target_share` hilang dari tabel `content_themes`.
- [ ] Tabel `content_pillars` tidak ada lagi; `content_items` memakai `content_theme_id`.
- [ ] Operator dapat menambah tema baru dari dialog Atur tema.
- [ ] Operator dapat mengubah nama dan deskripsi tema yang ada.
- [ ] Operator dapat menonaktifkan tema; item lama tetap utuh.
- [ ] Komposisi tema menampilkan jumlah dan sebaran tanpa target.
- [ ] Prompt AI mengirim key `tema` beserta deskripsi tema.
- [ ] Semua tes backend dan frontend lulus.
- [ ] `npm run typecheck` dan `npm run lint` bersih.

## 9. Rencana implementasi

| Fase | Isi | Keluaran |
|---|---|---|
| 0 | Branch + PRD + ADR | Dokumen disetujui |
| 1 | Migrasi rename tabel/kolom + drop `target_share` | Skema baru |
| 2 | Rename model, action, request, relasi, route, event audit | Backend hijau |
| 3 | Hapus target share di presenter, controller, validasi | Payload bersih |
| 4 | Rename label di seluruh Vue + `status.ts` + types | UI konsisten |
| 5 | Dialog Atur tema | Fitur utama |
| 6 | Komposisi tanpa target | UI ringkas |
| 7 | Perbarui tes, `design.md`, `data-dictionary.md` | Dokumen sinkron |

## 10. Dampak ke tes

Berkas tes yang menyebut pilar dan wajib diperbarui:

- `tests/Feature/Content/ContentRulesTest.php` (27 kemunculan)
- `tests/Feature/Content/InsightTest.php` (13)
- `tests/Feature/Content/BrandKnowledgeTest.php` (13)
- `tests/Feature/Content/ContentWorkflowTest.php` (11)
- `tests/js/content-brand.test.ts` (4)
- `tests/js/content-detail.test.ts` (2)
- `tests/js/content.test.ts` (1)
- `tests/e2e/content.spec.ts` (1)
- `tests/e2e/content-insight.spec.ts` (1)
- `tests/Feature/BackOffice/EntityAuditTest.php` (1)

Tes baru yang dibutuhkan:

1. Unit `SaveTheme`: buat tema, ubah nama, tolak duplikat, tolak lintas brand, nonaktifkan tema, dan **tidak ada lagi** penolakan total 100%.
2. Feature: komposisi tema mengembalikan jumlah dan persentase tanpa `targetShare`.
3. Komponen: dialog Atur tema menampilkan tema aktif dan nonaktif, dan menyimpan perubahan.
4. E2E: buka Kalender → Atur tema → tambah → ubah → nonaktifkan.

## 11. Risiko

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Drop `target_share` tidak dapat dibatalkan | Data target hilang | Disetujui owner; nilai masih ada di `prasetya-webworks.json` |
| Rename kolom FK gagal di MySQL lama | Migrasi gagal | Uji di `prasetya_platform_testing` sebelum produksi |
| Istilah "Tema" bertabrakan dengan "Topik" di kepala pengguna | Kebingungan | Deskripsi tema menjelaskan perbedaan; `topic` tetap Topik |
| Rename route memutus bookmark | Tautan lama mati | Tambah redirect 301 dari `/pillars` ke `/themes` |
| Snapshot tes besar ikut berubah | PR besar | Rename dilakukan per fase, commit terpisah |

## 12. Pertanyaan terbuka

1. Apakah perlu redirect permanen dari URL `pillars` lama, atau cukup menganggapnya internal? **Usulan: perlu, biayanya satu route.**
2. Apakah tema nonaktif harus tetap muncul di filter Kalender? **Usulan: ya, tetapi di bawah label "Nonaktif".**
3. Apakah dialog Atur tema cukup di Kalender, atau juga perlu pintasan dari halaman Brand? **Usulan: hanya Kalender (sesuai D4).**
