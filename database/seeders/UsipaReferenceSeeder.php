<?php

namespace Database\Seeders;

use App\Models\Rank;
use App\Models\Satker;
use Illuminate\Database\Seeder;

/**
 * Master pangkat & satker, disalin dari dropdown USIPA (menu Master Data,
 * diambil 2026-12-22). Urutan = urutan dropdown USIPA. USIPA tidak menyimpan
 * potongan per pangkat, jadi deduction_amount dibiarkan kosong.
 *
 * Idempoten: baris yang sudah ada (berdasarkan nama) tidak diubah, sehingga
 * suntingan admin tidak tertimpa saat seeder dijalankan ulang.
 */
class UsipaReferenceSeeder extends Seeder
{
    /** @var list<string> */
    public const RANKS = [
        'KOLONEL', 'LETKOL', 'MAYOR', 'KAPTEN', 'LETTU', 'LETDA',
        'PELTU', 'PELDA', 'SERMA', 'SERKA', 'SERTU', 'SERDA',
        'KOPTU', 'KOPDA', 'PRAKA', 'PRATU',
        'PNS IV/A', 'PNS III/D', 'PNS III/C', 'PNS III/B', 'PNS III/A',
        'PNS II/D', 'PNS II/C', 'PNS II/B', 'PNS II/A',
        'PPPK', 'PBLU',
    ];

    /** @var list<string> */
    public const SATKERS = [
        'RS Tk.II dr. Soepraoen',
    ];

    public function run(): void
    {
        foreach (self::RANKS as $i => $name) {
            Rank::query()->firstOrCreate(
                ['name' => $name],
                ['sort_order' => ($i + 1) * 10, 'deduction_amount' => null, 'is_active' => true],
            );
        }

        foreach (self::SATKERS as $name) {
            Satker::query()->firstOrCreate(['name' => $name], ['is_active' => true]);
        }
    }
}
