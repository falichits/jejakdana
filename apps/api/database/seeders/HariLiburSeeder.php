<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HariLiburSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $holidays = [
            // 2025
            ['tanggal' => '2025-01-01', 'keterangan' => 'Tahun Baru 2025 Masehi'],
            ['tanggal' => '2025-01-27', 'keterangan' => 'Isra Mikraj Nabi Muhammad SAW'],
            ['tanggal' => '2025-01-29', 'keterangan' => 'Tahun Baru Imlek 2576 Kongzili'],
            ['tanggal' => '2025-03-29', 'keterangan' => 'Hari Suci Nyepi (Tahun Baru Saka 1947)'],
            ['tanggal' => '2025-03-31', 'keterangan' => 'Hari Raya Idulfitri 1446 Hijriah (Hari Pertama)'],
            ['tanggal' => '2025-04-01', 'keterangan' => 'Hari Raya Idulfitri 1446 Hijriah (Hari Kedua)'],
            ['tanggal' => '2025-04-18', 'keterangan' => 'Wafat Yesus Kristus'],
            ['tanggal' => '2025-04-20', 'keterangan' => 'Kebangkitan Yesus Kristus (Paskah)'],
            ['tanggal' => '2025-05-01', 'keterangan' => 'Hari Buruh Internasional'],
            ['tanggal' => '2025-05-12', 'keterangan' => 'Hari Raya Waisak 2569 BE'],
            ['tanggal' => '2025-05-29', 'keterangan' => 'Kenaikan Yesus Kristus'],
            ['tanggal' => '2025-06-01', 'keterangan' => 'Hari Lahir Pancasila'],
            ['tanggal' => '2025-06-06', 'keterangan' => 'Hari Raya Iduladha 1446 Hijriah'],
            ['tanggal' => '2025-06-27', 'keterangan' => '1 Muharam Tahun Baru Islam 1447 Hijriah'],
            ['tanggal' => '2025-08-17', 'keterangan' => 'Hari Kemerdekaan Republik Indonesia'],
            ['tanggal' => '2025-09-05', 'keterangan' => 'Maulid Nabi Muhammad SAW'],
            ['tanggal' => '2025-12-25', 'keterangan' => 'Kelahiran Yesus Kristus (Natal)'],

            // 2026
            ['tanggal' => '2026-01-01', 'keterangan' => 'Tahun Baru 2026 Masehi'],
            ['tanggal' => '2026-01-16', 'keterangan' => 'Isra Mikraj Nabi Muhammad SAW'],
            ['tanggal' => '2026-02-17', 'keterangan' => 'Tahun Baru Imlek 2577 Kongzili'],
            ['tanggal' => '2026-03-19', 'keterangan' => 'Hari Suci Nyepi (Tahun Baru Saka 1948)'],
            ['tanggal' => '2026-03-21', 'keterangan' => 'Hari Raya Idulfitri 1447 Hijriah (Hari Pertama)'],
            ['tanggal' => '2026-03-22', 'keterangan' => 'Hari Raya Idulfitri 1447 Hijriah (Hari Kedua)'],
            ['tanggal' => '2026-04-03', 'keterangan' => 'Wafat Yesus Kristus'],
            ['tanggal' => '2026-04-05', 'keterangan' => 'Kebangkitan Yesus Kristus (Paskah)'],
            ['tanggal' => '2026-05-01', 'keterangan' => 'Hari Buruh Internasional'],
            ['tanggal' => '2026-05-14', 'keterangan' => 'Kenaikan Yesus Kristus'],
            ['tanggal' => '2026-05-27', 'keterangan' => 'Hari Raya Iduladha 1447 Hijriah'],
            ['tanggal' => '2026-05-31', 'keterangan' => 'Hari Raya Waisak 2570 BE'],
            ['tanggal' => '2026-06-01', 'keterangan' => 'Hari Lahir Pancasila'],
            ['tanggal' => '2026-06-16', 'keterangan' => '1 Muharam Tahun Baru Islam 1448 Hijriah'],
            ['tanggal' => '2026-08-17', 'keterangan' => 'Hari Kemerdekaan Republik Indonesia'],
            ['tanggal' => '2026-08-25', 'keterangan' => 'Maulid Nabi Muhammad SAW'],
            ['tanggal' => '2026-12-25', 'keterangan' => 'Kelahiran Yesus Kristus (Natal)'],

            // 2027
            ['tanggal' => '2027-01-01', 'keterangan' => 'Tahun Baru 2027 Masehi'],
            ['tanggal' => '2027-01-05', 'keterangan' => 'Isra Mikraj Nabi Muhammad SAW'],
            ['tanggal' => '2027-02-06', 'keterangan' => 'Tahun Baru Imlek 2578 Kongzili'],
            ['tanggal' => '2027-03-08', 'keterangan' => 'Hari Suci Nyepi (Tahun Baru Saka 1949)'],
            ['tanggal' => '2027-03-10', 'keterangan' => 'Hari Raya Idulfitri 1448 Hijriah (Hari Pertama)'],
            ['tanggal' => '2027-03-11', 'keterangan' => 'Hari Raya Idulfitri 1448 Hijriah (Hari Kedua)'],
            ['tanggal' => '2027-03-26', 'keterangan' => 'Wafat Yesus Kristus'],
            ['tanggal' => '2027-03-28', 'keterangan' => 'Kebangkitan Yesus Kristus (Paskah)'],
            ['tanggal' => '2027-05-01', 'keterangan' => 'Hari Buruh Internasional'],
            ['tanggal' => '2027-05-06', 'keterangan' => 'Kenaikan Yesus Kristus'],
            ['tanggal' => '2027-05-17', 'keterangan' => 'Hari Raya Iduladha 1448 Hijriah'],
            ['tanggal' => '2027-05-20', 'keterangan' => 'Hari Raya Waisak 2571 BE'],
            ['tanggal' => '2027-06-01', 'keterangan' => 'Hari Lahir Pancasila'],
            ['tanggal' => '2027-06-06', 'keterangan' => '1 Muharam Tahun Baru Islam 1449 Hijriah'],
            ['tanggal' => '2027-08-15', 'keterangan' => 'Maulid Nabi Muhammad SAW'],
            ['tanggal' => '2027-08-17', 'keterangan' => 'Hari Kemerdekaan Republik Indonesia'],
            ['tanggal' => '2027-12-25', 'keterangan' => 'Kelahiran Yesus Kristus (Natal)'],
        ];

        DB::table('hari_libur')->upsert($holidays, ['tanggal'], ['keterangan']);
    }
}
