<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WilayahSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $now = now();

        DB::table('wilayah')->upsert([
            [
                'kode_bps' => '00',
                'nama' => 'Indonesia',
                'tipe' => 'nasional',
                'parent_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ], ['kode_bps'], ['nama', 'tipe', 'parent_id', 'updated_at']);

        $nasionalId = (int) DB::table('wilayah')->where('kode_bps', '00')->value('id');

        $provinsi = [
            ['kode_bps' => '11', 'nama' => 'Aceh'],
            ['kode_bps' => '12', 'nama' => 'Sumatera Utara'],
            ['kode_bps' => '13', 'nama' => 'Sumatera Barat'],
            ['kode_bps' => '14', 'nama' => 'Riau'],
            ['kode_bps' => '15', 'nama' => 'Jambi'],
            ['kode_bps' => '16', 'nama' => 'Sumatera Selatan'],
            ['kode_bps' => '17', 'nama' => 'Bengkulu'],
            ['kode_bps' => '18', 'nama' => 'Lampung'],
            ['kode_bps' => '19', 'nama' => 'Kepulauan Bangka Belitung'],
            ['kode_bps' => '21', 'nama' => 'Kepulauan Riau'],
            ['kode_bps' => '31', 'nama' => 'DKI Jakarta'],
            ['kode_bps' => '32', 'nama' => 'Jawa Barat'],
            ['kode_bps' => '33', 'nama' => 'Jawa Tengah'],
            ['kode_bps' => '34', 'nama' => 'Daerah Istimewa Yogyakarta'],
            ['kode_bps' => '35', 'nama' => 'Jawa Timur'],
            ['kode_bps' => '36', 'nama' => 'Banten'],
            ['kode_bps' => '51', 'nama' => 'Bali'],
            ['kode_bps' => '52', 'nama' => 'Nusa Tenggara Barat'],
            ['kode_bps' => '53', 'nama' => 'Nusa Tenggara Timur'],
            ['kode_bps' => '61', 'nama' => 'Kalimantan Barat'],
            ['kode_bps' => '62', 'nama' => 'Kalimantan Tengah'],
            ['kode_bps' => '63', 'nama' => 'Kalimantan Selatan'],
            ['kode_bps' => '64', 'nama' => 'Kalimantan Timur'],
            ['kode_bps' => '65', 'nama' => 'Kalimantan Utara'],
            ['kode_bps' => '71', 'nama' => 'Sulawesi Utara'],
            ['kode_bps' => '72', 'nama' => 'Sulawesi Tengah'],
            ['kode_bps' => '73', 'nama' => 'Sulawesi Selatan'],
            ['kode_bps' => '74', 'nama' => 'Sulawesi Tenggara'],
            ['kode_bps' => '75', 'nama' => 'Gorontalo'],
            ['kode_bps' => '76', 'nama' => 'Sulawesi Barat'],
            ['kode_bps' => '81', 'nama' => 'Maluku'],
            ['kode_bps' => '82', 'nama' => 'Maluku Utara'],
            ['kode_bps' => '91', 'nama' => 'Papua'],
            ['kode_bps' => '92', 'nama' => 'Papua Barat'],
            ['kode_bps' => '93', 'nama' => 'Papua Selatan'],
            ['kode_bps' => '94', 'nama' => 'Papua Tengah'],
            ['kode_bps' => '95', 'nama' => 'Papua Pegunungan'],
            ['kode_bps' => '96', 'nama' => 'Papua Barat Daya'],
        ];

        DB::table('wilayah')->upsert(
            array_map(static fn (array $item): array => [
                'kode_bps' => $item['kode_bps'],
                'nama' => $item['nama'],
                'tipe' => 'provinsi',
                'parent_id' => $nasionalId,
                'created_at' => $now,
                'updated_at' => $now,
            ], $provinsi),
            ['kode_bps'],
            ['nama', 'tipe', 'parent_id', 'updated_at']
        );

        $jatimId = (int) DB::table('wilayah')->where('kode_bps', '35')->value('id');

        $kabkota = [
            ['kode_bps' => '3578', 'nama' => 'Kota Surabaya', 'lng' => 112.7521, 'lat' => -7.2575],
            ['kode_bps' => '3515', 'nama' => 'Kabupaten Sidoarjo', 'lng' => 112.7183, 'lat' => -7.4478],
            ['kode_bps' => '3573', 'nama' => 'Kota Malang', 'lng' => 112.6326, 'lat' => -7.9666],
        ];

        DB::table('wilayah')->upsert(
            array_map(static fn (array $item): array => [
                'kode_bps' => $item['kode_bps'],
                'nama' => $item['nama'],
                'tipe' => 'kabupaten',
                'parent_id' => $jatimId,
                'created_at' => $now,
                'updated_at' => $now,
            ], $kabkota),
            ['kode_bps'],
            ['nama', 'tipe', 'parent_id', 'updated_at']
        );

        foreach ($kabkota as $item) {
            DB::statement(
                'UPDATE wilayah SET centroid = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE kode_bps = ?',
                [$item['lng'], $item['lat'], $item['kode_bps']]
            );
        }

        $surabayaId = (int) DB::table('wilayah')->where('kode_bps', '3578')->value('id');

        $kecamatanSurabaya = [
            ['kode_bps' => '357801', 'nama' => 'Karang Pilang'],
            ['kode_bps' => '357802', 'nama' => 'Wonocolo'],
            ['kode_bps' => '357803', 'nama' => 'Rungkut'],
            ['kode_bps' => '357804', 'nama' => 'Wonokromo'],
            ['kode_bps' => '357805', 'nama' => 'Tegalsari'],
            ['kode_bps' => '357806', 'nama' => 'Sawahan'],
            ['kode_bps' => '357807', 'nama' => 'Genteng'],
            ['kode_bps' => '357808', 'nama' => 'Gubeng'],
            ['kode_bps' => '357809', 'nama' => 'Sukolilo'],
            ['kode_bps' => '357810', 'nama' => 'Tambaksari'],
            ['kode_bps' => '357811', 'nama' => 'Simokerto'],
            ['kode_bps' => '357812', 'nama' => 'Pabean Cantian'],
            ['kode_bps' => '357813', 'nama' => 'Bubutan'],
            ['kode_bps' => '357814', 'nama' => 'Tandes'],
            ['kode_bps' => '357815', 'nama' => 'Krembangan'],
            ['kode_bps' => '357816', 'nama' => 'Semampir'],
            ['kode_bps' => '357817', 'nama' => 'Kenjeran'],
            ['kode_bps' => '357818', 'nama' => 'Lakarsantri'],
            ['kode_bps' => '357819', 'nama' => 'Benowo'],
            ['kode_bps' => '357820', 'nama' => 'Wiyung'],
            ['kode_bps' => '357821', 'nama' => 'Dukuh Pakis'],
            ['kode_bps' => '357822', 'nama' => 'Gayungan'],
            ['kode_bps' => '357823', 'nama' => 'Jambangan'],
            ['kode_bps' => '357824', 'nama' => 'Tenggilis Mejoyo'],
            ['kode_bps' => '357825', 'nama' => 'Gunung Anyar'],
            ['kode_bps' => '357826', 'nama' => 'Mulyorejo'],
            ['kode_bps' => '357827', 'nama' => 'Sukomanunggal'],
            ['kode_bps' => '357828', 'nama' => 'Asemrowo'],
            ['kode_bps' => '357829', 'nama' => 'Bulak'],
            ['kode_bps' => '357830', 'nama' => 'Pakal'],
            ['kode_bps' => '357831', 'nama' => 'Sambikerep'],
        ];

        DB::table('wilayah')->upsert(
            array_map(static fn (array $item): array => [
                'kode_bps' => $item['kode_bps'],
                'nama' => $item['nama'],
                'tipe' => 'kecamatan',
                'parent_id' => $surabayaId,
                'created_at' => $now,
                'updated_at' => $now,
            ], $kecamatanSurabaya),
            ['kode_bps'],
            ['nama', 'tipe', 'parent_id', 'updated_at']
        );
    }
}
