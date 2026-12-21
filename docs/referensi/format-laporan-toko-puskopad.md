# Format laporan toko PUSKOPAD (acuan "samakan semua")

Diambil dari akun toko di rst.primkopadkodamv.com, 21 Desember 2026, dengan hanya membaca. Data anggota tidak disalin; yang dicatat hanya susunan kolom, judul, dan tata letak.

## Pola umum (berlaku untuk semua laporan)

- **Kop:** logo koperasi di kiri, lalu teks di tengah:
  - **PRIMKOP KARTIKA dr. SOEPRAOEN** (tebal, 14–16 pt);
  - Jln. S. Supriadi No. 22 Sukun Malang;
  - Telp. 0341-340022 | Email: kartikaprimkop@gmail.com.
  - Di bawah kop ada garis hitam (1 px; pada laporan angsuran macet 3 px).
- **Judul:** HURUF BESAR, tebal, rata tengah, 13–14 pt.
- **Baris info:** filter di kiri (status, kategori, periode, satker, pangkat); di kanan "Tanggal Cetak: dd/mm/yyyy HH:mm WIB" beserta total ringkas.
- **Tabel:**
  - huruf Arial 8–9,5 pt, garis hitam 1 px;
  - judul kolom berlatar abu #f0f0f0 dan tebal;
  - angka rata kanan, format 1.000.000, kadang diawali "Rp ";
  - header tabel diulang di setiap halaman;
  - baris tidak terpotong di pergantian halaman.
- **Baris total:** "TOTAL:" atau "TOTAL KESELURUHAN" (kadang dengan jumlah, misalnya "(994 ANGGOTA)"), tebal, berlatar abu.
- **Tanda tangan:** di kanan bawah: "Malang, dd Bulan yyyy", lalu "Kalak Toko,", ruang tanda tangan sekitar 55–60 px, lalu nama yang diambil dari profil, tebal dan bergaris bawah. Laporan kredit, macet, dan rekap memakai "Mengetahui, Pengurus Koperasi" dengan isian "( ........ )".
- **Kertas:** A4. Daftar barang memakai potret; riwayat belanja, kupon, rekap anggota, dan angsuran macet memakai lanskap. Margin 8–15 mm.
- **Excel:**
  - Baris 1–3 di-*merge* selebar tabel: nama koperasi, judul, dan info filter beserta tanggal unduh.
  - Lalu ringkasan, kepala tabel, data, dan baris TOTAL KESELURUHAN.
  - Tanda tangan Kalak Toko ada di bawah tabel.
  - Cetak *fit to page*.
  - Tidak ada *freeze pane* dan tidak ada autofilter.

## Daftar laporan

| Laporan | Kertas | Kolom |
|---|---|---|
| Daftar Persediaan Barang Toko Primer / Sekunder | A4 potret | No, Kode, Barcode, Nama Barang, Kategori (khusus primer), Stok, Satuan, HPP, HPJ, Nominal HPP. Total: stok dan nominal HPP |
| Laporan Riwayat Belanja Barang (PDF) | A4 lanskap | No, ID Faktur, Jenis, Tanggal, Nama Pemasok, Metode Bayar, Qty Item, Total Belanja, Modal (HPP), Nilai Jual (HPJ), Estimasi Jasa |
| Laporan Riwayat Faktur Belanja Barang (Excel) | — | sama dengan PDF ditambah Jatuh Tempo; ringkasan Total Faktur (primer/sekunder), Total Belanja, Estimasi Jasa |
| Laporan Master Limit Kredit Anggota | A4 potret | No, NRP/NIP, Nama Anggota, Pangkat, Satker, Batas Kredit, Terpakai, Sisa Limit. Info: satker, pangkat |
| Laporan Rekapitulasi Kupon Wajib Belanja Anggota (per periode) | A4 lanskap | No, NRP/NIP, Nama Anggota, Pangkat, Satker, Status Kupon, Masuk (bulan), Belanja (bulan), Sisa Saldo |
| Daftar Stok Opname Barang (lembar kerja) | A4 potret | No, Kode, Nama Barang, Satuan, MUTASI STOK BARANG [Bln Lalu, Belanja (+), Jual (−), Sisa], Sisa Fisik (kosong untuk diisi). Info: kode opname, unit, kategori, petugas. Tanda tangan: Petugas dan Penanggung Jawab Toko |
| Laporan Riwayat Stok Opname | A4 lanskap | No, Tanggal, No. Opname, Nama Produk, Stok Sistem, Stok Fisik, Selisih, HPP, HPJ, Selisih×HPP, Selisih×HPJ, Petugas. Ringkasan: total baris, selisih qty, selisih HPP/HPJ. Tanda tangan: petugas dan "Mengetahui / Menyetujui, Kepala Toko / Pengurus Koperasi" |
| Laporan Angsuran Kredit Primer / Sekunder Macet | A4 lanskap | No, Nama Pelanggan, NRP, No Transaksi, Tgl Kredit, Sisa Keseluruhan [Pokok, Jasa, Total], Bulan Menunggak (satu baris per bulan), Rincian Tunggakan [Pokok, Jasa, Total]. "Per Tanggal" |
| Laporan Barang Terjual | — | Excel: NO, KODE BARANG, NAMA BARANG, BARCODE, KATEGORI, QTY, SATUAN, TOTAL HPP, TOTAL HPJ, TOTAL JASA. Ringkasan: Total Penjualan (HPJ), Modal (HPP), Jasa (Laba), Qty |
| Laporan Rekapitulasi Belanja Anggota | A4 lanskap | NO, NAMA, PANGKAT, NRP/NIP, JML TRANS., TUNAI, KREDIT, KUPON, TRANSFER, TOTAL BELANJA, TOTAL JASA |
| Laporan Riwayat Transaksi Penjualan | A4 potret | NO, ID TRANSAKSI, TANGGAL, PELANGGAN, KASIR, PEMBAYARAN, TOTAL, STATUS. Tanda tangan: Petugas/Kasir dan Pengurus Koperasi |
| Laporan Pelanggan (kredit) | A4 potret | NO, NAMA PELANGGAN, JUMLAH TRANSAKSI, SISA HUTANG, STATUS |
| Laporan Rekapitulasi Bulanan Toko | A4 potret | No, Uraian, Keterangan, Jumlah/Nilai. Baris: Penjualan, HPP, Qty Terjual, Pembelian/Kulakan, Jasa Penjualan (Penjualan − HPP), dengan rincian tunai/kredit |
| Kartu angsuran, kwitansi tagihan, struk kredit, laporan tutup shift (A4 dan struk) | — | butuh transaksi atau shift yang sudah ada; belum bisa dilihat |

## Catatan

- Laporan Riwayat Stok Opname di PUSKOPAD saat ini menampilkan pesan error PHP di baris total, jadi itu bukan format yang perlu ditiru.
- Laporan produk titipan (ekspor Excel/PDF) mengembalikan 404 di PUSKOPAD.
- Dalam laporan, PDF di PUSKOPAD adalah halaman HTML yang dicetak lewat browser ("Cetak / Simpan PDF"). Aplikasi kita membuat berkas PDF langsung dari server, dengan isi dan tata letak yang disamakan.
