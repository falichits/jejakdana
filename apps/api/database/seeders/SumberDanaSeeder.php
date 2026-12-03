<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SumberDanaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rows = [
            ['kode' => 'APBN', 'nama' => 'Anggaran Pendapatan dan Belanja Negara', 'tipe' => 'pusat'],
            ['kode' => 'DAU', 'nama' => 'Dana Alokasi Umum', 'tipe' => 'transfer'],
            ['kode' => 'DAK_FISIK', 'nama' => 'Dana Alokasi Khusus Fisik', 'tipe' => 'transfer'],
            ['kode' => 'DAK_NONFISIK', 'nama' => 'Dana Alokasi Khusus Non-Fisik', 'tipe' => 'transfer'],
            ['kode' => 'DANA_DESA', 'nama' => 'Dana Desa', 'tipe' => 'transfer'],
            ['kode' => 'APBD_PROV', 'nama' => 'Anggaran Pendapatan dan Belanja Daerah Provinsi', 'tipe' => 'daerah'],
            ['kode' => 'APBD_KABKOTA', 'nama' => 'Anggaran Pendapatan dan Belanja Daerah Kabupaten/Kota', 'tipe' => 'daerah'],
            ['kode' => 'ADD', 'nama' => 'Alokasi Dana Desa', 'tipe' => 'desa'],
            ['kode' => 'ADK', 'nama' => 'Alokasi Dana Kelurahan', 'tipe' => 'daerah'],
            ['kode' => 'HIBAH_RTRW', 'nama' => 'Hibah / Operasional RT & RW', 'tipe' => 'lain'],
        ];

        DB::table('sumber_dana')->upsert($rows, ['kode'], ['nama', 'tipe']);
    }
}
