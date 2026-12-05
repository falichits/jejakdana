<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NationalWilayahSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $this->importProvinces($now);
        $provinceIds = DB::table('wilayah')->where('tipe', 'provinsi')->pluck('id', 'kode_bps')->all();
        $this->importRegencies($now, $provinceIds);
        $regencyIds = DB::table('wilayah')->whereIn('kode_bps', $this->readCodes('regencies.csv'))->pluck('id', 'kode_bps')->all();
        $this->importDistricts($now, $regencyIds);
        $districtIds = DB::table('wilayah')->whereIn('kode_bps', $this->readCodes('districts.csv'))->pluck('id', 'kode_bps')->all();
        $this->importVillages($now, $districtIds);
    }

    private function importProvinces(mixed $now): void
    {
        $nasionalId = DB::table('wilayah')->where('kode_bps', '00')->value('id');
        $rows = [];
        foreach ($this->records('provinces.csv') as [$code, $name]) {
            $rows[] = $this->row($code, $name, 'provinsi', $nasionalId, $now);
        }
        $this->upsert($rows);
    }

    /** @param array<string, mixed> $provinceIds */
    private function importRegencies(mixed $now, array $provinceIds): void
    {
        $rows = [];
        foreach ($this->records('regencies.csv') as [$code, $provinceCode, $name]) {
            $parentId = $provinceIds[(string) $provinceCode] ?? null;
            if ($parentId === null) {
                throw new RuntimeException("Provinsi induk tidak ditemukan untuk kabupaten/kota {$code}.");
            }
            $rows[] = $this->row($code, $name, 'kabupaten', $parentId, $now);
        }
        $this->upsert($rows);
    }

    /** @param array<string, mixed> $regencyIds */
    private function importDistricts(mixed $now, array $regencyIds): void
    {
        $rows = [];
        foreach ($this->records('districts.csv') as [$code, $regencyCode, $name]) {
            $parentId = $regencyIds[(string) $regencyCode] ?? null;
            if ($parentId === null) {
                throw new RuntimeException("Kabupaten/kota induk tidak ditemukan untuk kecamatan {$code}.");
            }
            $rows[] = $this->row($code, $name, 'kecamatan', $parentId, $now);
        }
        $this->upsert($rows);
    }

    /** @param array<string, mixed> $districtIds */
    private function importVillages(mixed $now, array $districtIds): void
    {
        $rows = [];
        foreach ($this->records('villages.csv') as [$code, $districtCode, $name]) {
            $parentId = $districtIds[(string) $districtCode] ?? null;
            if ($parentId === null) {
                throw new RuntimeException("Kecamatan induk tidak ditemukan untuk desa/kelurahan {$code}.");
            }
            $rows[] = $this->row($code, $name, 'desa', $parentId, $now);
            if (count($rows) === 500) {
                $this->upsert($rows);
                $rows = [];
            }
        }
        $this->upsert($rows);
    }

    /** @return list<string> */
    private function readCodes(string $file): array
    {
        return array_map(
            static fn (array $record): string => (string) $record[0],
            iterator_to_array($this->records($file)),
        );
    }

    /** @return iterable<list<string>> */
    private function records(string $file): iterable
    {
        $path = database_path("data/wilayah/{$file}");
        if (! is_readable($path)) {
            throw new RuntimeException("Dataset wilayah tidak ditemukan: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Dataset wilayah tidak dapat dibuka: {$path}");
        }

        try {
            fgetcsv($handle);
            while (($record = fgetcsv($handle)) !== false) {
                if ($record === [null] || count($record) < 2) {
                    continue;
                }
                yield array_map(static fn (string $value): string => trim($value), $record);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string, mixed> */
    private function row(string $code, string $name, string $type, mixed $parentId, mixed $now): array
    {
        return [
            'kode_bps' => $code,
            'nama' => $name,
            'tipe' => $type,
            'parent_id' => $parentId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('wilayah')->upsert(
                $chunk,
                ['kode_bps'],
                ['nama', 'tipe', 'parent_id', 'updated_at'],
            );
        }
    }
}
