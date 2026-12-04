<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $roles = [
            ['name' => 'Admin', 'display_name' => 'Admin', 'description' => 'Administrator sistem dengan akses penuh.'],
            ['name' => 'Ketua Tim MBKM', 'display_name' => 'Ketua Tim MBKM', 'description' => 'Melakukan plotting PIC Verifikator, DPL, dan Penguji Semhas.'],
            ['name' => 'Tim MBKM', 'display_name' => 'Tim MBKM', 'description' => 'Dapat menjadi PIC Verifikator berkas pendaftaran dan RKM.'],
            ['name' => 'DPL', 'display_name' => 'Dosen Pembimbing Lapangan', 'description' => 'Membimbing mahasiswa selama magang.'],
            ['name' => 'Penguji Semhas', 'display_name' => 'Penguji Seminar Hasil', 'description' => 'Menguji seminar hasil magang mahasiswa lain.'],
            ['name' => 'Mahasiswa', 'display_name' => 'Mahasiswa', 'description' => 'Peserta magang MBKM.'],
            ['name' => 'GPM', 'display_name' => 'Gugus Penjaminan Mutu', 'description' => 'Mengelola kuesioner dan evaluasi mutu MBKM.'],
            ['name' => 'Wakil Dekan', 'display_name' => 'Wakil Dekan', 'description' => 'Melihat laporan dan statistik eksekutif MBKM.'],
            ['name' => 'Ketua Capstone', 'display_name' => 'Ketua Capstone', 'description' => 'Mengelola seleksi portofolio, ujian tulis, penempatan mitra, plotting DPL, dan rekap nilai akhir Capstone.'],
            ['name' => 'Tim Capstone', 'display_name' => 'Tim Capstone', 'description' => 'Melakukan seleksi portofolio, penilaian ujian tulis, penempatan mitra, dan verifikasi RKM Capstone.'],
        ];

        foreach ($roles as $role) {
            DB::table('roles')->updateOrInsert(
                ['name' => $role['name']],
                [
                    'display_name' => $role['display_name'],
                    'description' => $role['description'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }
}
