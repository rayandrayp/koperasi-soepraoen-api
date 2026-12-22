# Rencana kredit belanja potong gaji

Anggota berbelanja di kasir toko, lalu membayarnya dengan cicilan yang dipotong dari gaji. Fitur ini menggantikan kolom "Kredit" pada laporan toko PUSKOPAD yang sampai sekarang selalu 0. Kredit belanja terpisah dari saldo belanja dan dari pinjaman simpan pinjam.

## Milestone

| Milestone | Isi | Status |
|---|---|---|
| KB1 | Limit per pangkat dan per anggota, pembayaran kredit di kasir lewat QR tagihan, jadwal angsuran, pembatalan saat void/retur, struk kredit, halaman kredit anggota dan admin | selesai |
| KB2 | Angsuran kredit masuk daftar potongan gaji bulanan (bersama simpanan wajib dan angsuran pinjaman), alokasi hasil potongan, tunggakan, pembayaran tunggakan secara tunai | selesai |
| KB3 | Laporan dan cetakan kredit, impor kredit lama dari sistem PUSKOPAD per 31 Desember 2026 | dikerjakan |

## Keputusan (disetujui pemilik proyek, 2026-12-22)

1. **Limit:** batas per pangkat, dengan batas khusus per anggota yang didahulukan. Anggota tanpa keduanya memakai batas bawaan (`STORE_CREDIT_DEFAULT_LIMIT`; bawaan 0, artinya tidak boleh kredit).
2. **Tenor dan jasa:** tenor 1–3 bulan (`STORE_CREDIT_TENORS`). Jasa flat per bulan dari pokok (`STORE_CREDIT_SERVICE_RATE_BP`). **Angka jasa harus ditetapkan pengurus**; sampai ada keputusan, bawaannya 0.
3. **Persetujuan anggota:** dengan PIN saldo, lewat QR tagihan bertipe `credit`. Anggota memilih tenor saat menyetujui. PIN tidak pernah diketik di perangkat kasir.
4. **Tunggakan:** anggota yang punya angsuran kredit menunggak tidak bisa mengambil kredit baru.
5. **Urutan alokasi potongan gaji** (KB2): simpanan wajib → angsuran pinjaman → angsuran kredit belanja.
6. **Belanja online:** tidak bisa dibayar dengan kredit, hanya belanja langsung di kasir.
7. **Kredit lama dari PUSKOPAD:** diimpor di KB3.

## Alur di kasir (KB1)

1. Kasir membuat QR tagihan kredit: `POST /pos-bills` `{amount, type: "credit"}`. Nominalnya adalah bagian belanja yang dikredit; sisanya boleh dibayar tunai atau QRIS.
2. Anggota memindai QR di aplikasi (`GET /me/pos-bills/{code}`). Aplikasi menampilkan limit, sisa limit, dan rincian angsuran untuk setiap pilihan tenor.
3. Anggota memilih tenor dan menyetujui dengan PIN (`POST /me/pos-bills/{code}/authorize` `{pin, tenor}`). Server menolak bila akun nonaktif, ada tunggakan, atau nominal melebihi sisa limit.
4. Kasir menyelesaikan penjualan: `POST /sales` dengan pembayaran `{method: "credit", amount, pos_bill_id}`. Limit dan tunggakan diperiksa ulang, lalu kredit dan jadwal angsurannya dibuat dalam transaksi yang sama.
5. Struk memuat nomor kredit dan jadwal angsuran.

Angsuran pertama jatuh pada periode potong gaji berikutnya yang daftar potongannya belum dibuat (aturan yang sama dengan pinjaman). Pokok per bulan dibulatkan ke atas ke `LOAN_PRINCIPAL_ROUNDING`; selisihnya masuk ke angsuran terakhir.

## Potong gaji dan tunggakan (KB2)

- Angsuran kredit bulan itu ikut daftar potongan simpan pinjam (kolom `kredit_belanja`); format realisasi dari keuangan tidak berubah.
- Hasil potongan dialokasikan: simpanan wajib → angsuran pinjaman → angsuran kredit belanja, masing-masing angsuran utuh. Angsuran yang tidak tertutup menjadi tunggakan dan menahan kredit baru.
- Tunggakan tidak ikut daftar bulan berikutnya; anggota membayarnya tunai di kantor koperasi (`POST /store-credits/{id}/installments/pay`, angsuran tertua lebih dulu).
- Kredit lunas setelah angsuran terakhir dibayar. Penjualan berkredit yang sudah ada angsuran dibayar tidak dapat di-void atau diretur; pengembaliannya diselesaikan di luar sistem.

## Laporan dan impor kredit lama (KB3)

- Laporan format PUSKOPAD (`docs/referensi/format-laporan-toko-puskopad.md`): Master Limit Kredit Anggota, Angsuran Kredit Primer Macet (satu baris per bulan menunggak, posisi hari ini), dan Pelanggan Kredit (Lancar / Menunggak / Lunas). Toko Sekunder belum ada, jadi laporan hanya untuk toko primer.
- Kartu angsuran per kredit (PDF/Excel/CSV) dan kwitansi pembayaran angsuran (data untuk dicetak frontend).
- Kredit yang masih berjalan di PUSKOPAD per 31 Desember 2026 diimpor dengan template CSV (`POST /imports/opening-store-credits`), seperti impor pinjaman berjalan. Kredit hasil impor tidak punya penjualan, menyimpan nomor kredit PUSKOPAD, dan langsung ikut potong gaji serta laporan. Tunggakan lama langsung menahan kredit baru; limit tidak diperiksa saat impor.

## Pertanyaan untuk pengurus

- Berapa persen jasa kredit belanja per bulan?
- Berapa batas kredit untuk setiap pangkat?
- Apakah ada batas bawaan untuk anggota yang pangkatnya belum diberi batas?
