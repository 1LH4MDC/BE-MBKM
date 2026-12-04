<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $periodes = Schema::hasTable('periode_akademiks')
            ? DB::table('periode_akademiks')->get()
            : collect();

        $periodeMap = [];
        $aktifId = null;
        foreach ($periodes as $p) {
            $label = trim("{$p->tahun_ajaran} {$p->semester}");
            $periodeMap[strtolower($label)] = $p->id;
            $periodeMap[strtolower(trim($p->tahun_ajaran))] = $p->id;
            if ($p->is_aktif) {
                $aktifId = $p->id;
            }
        }
        if (! $aktifId && $periodes->isNotEmpty()) {
            $aktifId = $periodes->last()->id;
        }

        $backfillPeriodeAndDrop = function (string $table, string $fkCol) use ($periodeMap, $aktifId) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tahun_ajaran')) {
                return;
            }

            if (Schema::hasColumn($table, $fkCol)) {
                $rows = DB::table($table)->whereNull($fkCol)->get(['id', 'tahun_ajaran']);
                foreach ($rows as $row) {
                    $raw = strtolower(trim((string) ($row->tahun_ajaran ?? '')));
                    $resolvedId = $periodeMap[$raw] ?? $aktifId;
                    if ($resolvedId) {
                        DB::table($table)->where('id', $row->id)->update([$fkCol => $resolvedId]);
                    }
                }
            }

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('tahun_ajaran');
            });
        };

        $backfillPeriodeAndDrop('pendaftaran_mbkms', 'periode_akademik_id');
        $backfillPeriodeAndDrop('rkms', 'periode_akademik_id');
        $backfillPeriodeAndDrop('surat_pengantars', 'periode_akademik_id');
        $backfillPeriodeAndDrop('bimbingan_magangs', 'periode_akademik_id');
        $backfillPeriodeAndDrop('kuisioner_kategoris', 'tahun_ajaran_id');
        $backfillPeriodeAndDrop('kuisioner_pertanyaans', 'tahun_ajaran_id');
        $backfillPeriodeAndDrop('kuisioner_jawabans', 'tahun_ajaran_id');

        if (Schema::hasTable('pendaftaran_mbkms')) {
            if (Schema::hasColumn('pendaftaran_mbkms', 'mitra_magang_text') && Schema::hasTable('mitras')) {
                $customMitras = DB::table('pendaftaran_mbkms')
                    ->whereNull('mitra_id')
                    ->whereNotNull('mitra_magang_text')
                    ->get(['id', 'mitra_magang_text']);

                foreach ($customMitras as $cm) {
                    $namaMitra = trim((string) $cm->mitra_magang_text);
                    if ($namaMitra !== '') {
                        $mitraId = DB::table('mitras')->where('nama', $namaMitra)->value('id');
                        if (! $mitraId) {
                            $mitraId = DB::table('mitras')->insertGetId([
                                'nama' => $namaMitra,
                                'alamat' => '-',
                                'kontak' => '-',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                        DB::table('pendaftaran_mbkms')->where('id', $cm->id)->update(['mitra_id' => $mitraId]);
                    }
                }
            }

            if (Schema::hasColumn('pendaftaran_mbkms', 'sudah_isi_kuisioner') && Schema::hasColumn('pendaftaran_mbkms', 'kuisioner_submitted_at')) {
                DB::table('pendaftaran_mbkms')
                    ->where('sudah_isi_kuisioner', true)
                    ->whereNull('kuisioner_submitted_at')
                    ->update(['kuisioner_submitted_at' => now()]);
            }

            if (Schema::hasColumn('pendaftaran_mbkms', 'link_wa_dpl') && Schema::hasTable('dpl_periode_links')) {
                $rowsWithWa = DB::table('pendaftaran_mbkms')
                    ->whereNotNull('dpl_id')
                    ->whereNotNull('periode_akademik_id')
                    ->whereNotNull('link_wa_dpl')
                    ->get(['dpl_id', 'periode_akademik_id', 'link_wa_dpl']);

                foreach ($rowsWithWa as $r) {
                    $exists = DB::table('dpl_periode_links')
                        ->where('dpl_id', $r->dpl_id)
                        ->where('periode_akademik_id', $r->periode_akademik_id)
                        ->exists();
                    if (! $exists) {
                        DB::table('dpl_periode_links')->insert([
                            'dpl_id' => $r->dpl_id,
                            'periode_akademik_id' => $r->periode_akademik_id,
                            'link_wa' => $r->link_wa_dpl,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            $colsToDrop = array_values(array_filter(
                ['nim', 'nama_lengkap', 'mitra_magang_text', 'link_wa_dpl', 'is_plotted_pic', 'is_plotted_dpl_penguji', 'sudah_isi_kuisioner'],
                fn ($c) => Schema::hasColumn('pendaftaran_mbkms', $c)
            ));
            if (! empty($colsToDrop)) {
                Schema::table('pendaftaran_mbkms', function (Blueprint $table) use ($colsToDrop) {
                    $table->dropColumn($colsToDrop);
                });
            }
        }

        if (Schema::hasTable('rkms') && Schema::hasColumn('rkms', 'total_sks')) {
            Schema::table('rkms', function (Blueprint $table) {
                $table->dropColumn('total_sks');
            });
        }

        if (Schema::hasTable('rkm_mata_kuliahs')) {
            $rkmMkCols = array_values(array_filter(
                ['kode_mk', 'nama_mk', 'sks'],
                fn ($c) => Schema::hasColumn('rkm_mata_kuliahs', $c)
            ));
            if (! empty($rkmMkCols)) {
                Schema::table('rkm_mata_kuliahs', function (Blueprint $table) use ($rkmMkCols) {
                    $table->dropColumn($rkmMkCols);
                });
            }
        }

        if (Schema::hasTable('rkp_dokumens')) {
            $rkpCols = array_values(array_filter(
                ['snapshot_data'],
                fn ($c) => Schema::hasColumn('rkp_dokumens', $c)
            ));
            if (! empty($rkpCols)) {
                Schema::table('rkp_dokumens', function (Blueprint $table) use ($rkpCols) {
                    $table->dropColumn($rkpCols);
                });
            }
        }

        $mkByKode = Schema::hasTable('mata_kuliahs')
            ? DB::table('mata_kuliahs')->pluck('id', 'kode')
            : collect();

        $normalizeMkChildTable = function (string $table, array $dropCols, ?string $oldUniqueIndex = null, ?string $oldNormalIndex = null) use ($mkByKode) {
            if (! Schema::hasTable($table)) {
                return;
            }

            if (Schema::hasColumn($table, 'kode_mk') && Schema::hasColumn($table, 'mata_kuliah_id')) {
                $nullRows = DB::table($table)->whereNull('mata_kuliah_id')->get(['id', 'kode_mk']);
                foreach ($nullRows as $row) {
                    $mkId = $mkByKode[$row->kode_mk] ?? $mkByKode->first();
                    if ($mkId) {
                        DB::table($table)->where('id', $row->id)->update(['mata_kuliah_id' => $mkId]);
                    }
                }
            }

            if ($oldUniqueIndex && Schema::hasIndex($table, $oldUniqueIndex)) {
                try {
                    Schema::table($table, function (Blueprint $b) use ($oldUniqueIndex) {
                        $b->dropUnique($oldUniqueIndex);
                    });
                } catch (\Throwable $e) {
                }
            }

            if ($oldNormalIndex && Schema::hasIndex($table, $oldNormalIndex)) {
                try {
                    Schema::table($table, function (Blueprint $b) use ($oldNormalIndex) {
                        $b->dropIndex($oldNormalIndex);
                    });
                } catch (\Throwable $e) {
                }
            }

            $existingCols = array_values(array_filter($dropCols, fn ($c) => Schema::hasColumn($table, $c)));
            if (! empty($existingCols)) {
                Schema::table($table, function (Blueprint $b) use ($existingCols) {
                    $b->dropColumn($existingCols);
                });
            }
        };

        $normalizeMkChildTable(
            'bimbingan_mata_kuliah_statuses',
            ['kode_mk', 'nama_mk', 'sks'],
            null,
            'bimbingan_mata_kuliah_statuses_bimbingan_magang_id_kode_mk_index'
        );

        $normalizeMkChildTable(
            'penilaian_semhas_mata_kuliahs',
            ['kode_mk', 'nama_mk', 'sks', 'kompetensi', 'nilai_presentasi', 'nilai_total'],
            'uniq_penilaian_mk_kode'
        );

        $normalizeMkChildTable(
            'penilaian_supervisor_mata_kuliahs',
            ['kode_mk', 'nama_mk', 'sks'],
            'uniq_penilaian_spv_mk_kode'
        );

        $normalizeMkChildTable(
            'penilaian_dpl_mata_kuliahs',
            ['kode_mk', 'nama_mk', 'sks'],
            'uniq_penilaian_dpl_mk_kode'
        );

        if (Schema::hasTable('penilaian_semhas')) {
            $psCols = array_values(array_filter(
                ['nilai_presentasi', 'rata_rata_nilai_total'],
                fn ($c) => Schema::hasColumn('penilaian_semhas', $c)
            ));
            if (! empty($psCols)) {
                Schema::table('penilaian_semhas', function (Blueprint $table) use ($psCols) {
                    $table->dropColumn($psCols);
                });
            }
        }

        if (Schema::hasTable('penilaian_supervisors') && Schema::hasColumn('penilaian_supervisors', 'rata_rata_nilai')) {
            Schema::table('penilaian_supervisors', function (Blueprint $table) {
                $table->dropColumn('rata_rata_nilai');
            });
        }

        if (Schema::hasTable('penilaian_dpls')) {
            $pdCols = array_values(array_filter(
                ['jumlah_bimbingan_saat_dinilai', 'rata_rata_nilai'],
                fn ($c) => Schema::hasColumn('penilaian_dpls', $c)
            ));
            if (! empty($pdCols)) {
                Schema::table('penilaian_dpls', function (Blueprint $table) use ($pdCols) {
                    $table->dropColumn($pdCols);
                });
            }
        }

        if (Schema::hasTable('kuisioner_pertanyaans') && Schema::hasColumn('kuisioner_pertanyaans', 'kategori')) {
            if (Schema::hasTable('kuisioner_kategoris') && Schema::hasColumn('kuisioner_pertanyaans', 'kategori_id')) {
                $kats = DB::table('kuisioner_kategoris')->get();
                $orphans = DB::table('kuisioner_pertanyaans')->whereNull('kategori_id')->get();
                foreach ($orphans as $q) {
                    $matched = $kats->first(fn ($k) => $k->slug === $q->kategori && (int) $k->tahun_ajaran_id === (int) $q->tahun_ajaran_id)
                        ?? $kats->first(fn ($k) => $k->slug === $q->kategori);
                    if ($matched) {
                        DB::table('kuisioner_pertanyaans')->where('id', $q->id)->update(['kategori_id' => $matched->id]);
                    }
                }
            }

            Schema::table('kuisioner_pertanyaans', function (Blueprint $table) {
                $table->dropColumn('kategori');
            });
        }

        if (! Schema::hasTable('kuisioner_jawaban_details')) {
            Schema::create('kuisioner_jawaban_details', function (Blueprint $table) {
                $table->id();
                $table->foreignId('kuisioner_jawaban_id')->constrained('kuisioner_jawabans')->cascadeOnDelete();
                $table->foreignId('kuisioner_pertanyaan_id')->constrained('kuisioner_pertanyaans')->cascadeOnDelete();
                $table->unsignedTinyInteger('skor');
                $table->timestamps();

                $table->unique(['kuisioner_jawaban_id', 'kuisioner_pertanyaan_id'], 'uniq_kuisioner_jawaban_pertanyaan');
            });
        }

        if (Schema::hasTable('kuisioner_jawabans')) {
            if (Schema::hasColumn('kuisioner_jawabans', 'jawaban_dpl') || Schema::hasColumn('kuisioner_jawabans', 'jawaban_mitra')) {
                $validQuestionIds = Schema::hasTable('kuisioner_pertanyaans')
                    ? DB::table('kuisioner_pertanyaans')->pluck('id')->flip()
                    : collect();

                $allJawabans = DB::table('kuisioner_jawabans')->get();
                foreach ($allJawabans as $j) {
                    $dplMap = is_string($j->jawaban_dpl ?? null) ? (json_decode($j->jawaban_dpl, true) ?: []) : [];
                    $mitraMap = is_string($j->jawaban_mitra ?? null) ? (json_decode($j->jawaban_mitra, true) ?: []) : [];
                    $merged = array_replace($dplMap, $mitraMap);
                    foreach ($merged as $qId => $skor) {
                        if (is_numeric($qId) && is_numeric($skor) && $validQuestionIds->has((int) $qId)) {
                            DB::table('kuisioner_jawaban_details')->updateOrInsert(
                                [
                                    'kuisioner_jawaban_id' => $j->id,
                                    'kuisioner_pertanyaan_id' => (int) $qId,
                                ],
                                [
                                    'skor' => (int) $skor,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]
                            );
                        }
                    }
                }
            }

            $kjCols = array_values(array_filter(
                ['nama_mitra_snapshot', 'jawaban_dpl', 'jawaban_mitra', 'rata_rata_dpl', 'rata_rata_mitra'],
                fn ($c) => Schema::hasColumn('kuisioner_jawabans', $c)
            ));
            if (! empty($kjCols)) {
                Schema::table('kuisioner_jawabans', function (Blueprint $table) use ($kjCols) {
                    $table->dropColumn($kjCols);
                });
            }
        }

        if (Schema::hasTable('paket_konversis')) {
            $paketCols = array_values(array_filter(
                ['jumlah_mk', 'total_sks_pool'],
                fn ($c) => Schema::hasColumn('paket_konversis', $c)
            ));
            if (! empty($paketCols)) {
                Schema::table('paket_konversis', function (Blueprint $table) use ($paketCols) {
                    $table->dropColumn($paketCols);
                });
            }
        }

        if (Schema::hasTable('surat_pengantar_mahasiswas')) {
            $spmCols = array_values(array_filter(
                ['nim', 'nama_lengkap', 'program_studi'],
                fn ($c) => Schema::hasColumn('surat_pengantar_mahasiswas', $c)
            ));
            if (! empty($spmCols)) {
                Schema::table('surat_pengantar_mahasiswas', function (Blueprint $table) use ($spmCols) {
                    $table->dropColumn($spmCols);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kuisioner_jawaban_details');
    }
};
