<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Cpmk;
use App\Models\MataKuliah;
use App\Models\MkJobdesk;
use App\Support\MasterDataCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MataKuliahController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $shouldPaginate = ($request->has('page') || $request->has('per_page') || $request->input('paginate') === 'true')
            && $request->input('paginate') !== 'false'
            && ! $request->boolean('all');

        $prodiLower = $request->filled('prodi') ? strtolower(trim((string) $request->input('prodi'))) : null;
        $lingkupLower = ($prodiLower === null && $request->filled('lingkup'))
            ? strtolower(trim((string) $request->input('lingkup')))
            : null;
        $prodiId = ($prodiLower === null && $lingkupLower === null && $request->filled('program_studi_id'))
            ? (int) $request->input('program_studi_id')
            : null;
        $perPage = $shouldPaginate ? min(max((int) $request->input('per_page', 10), 1), 100) : null;
        $page = $shouldPaginate ? max(1, (int) $request->input('page', 1)) : null;

        $suffix = MasterDataCache::suffixFromParams([
            'prodi' => $prodiLower,
            'lingkup' => $lingkupLower,
            'program_studi_id' => $prodiId,
            'paginate' => $shouldPaginate,
            'per_page' => $perPage,
            'page' => $page,
        ]);

        $payload = MasterDataCache::rememberArray(
            MasterDataCache::DOMAIN_MATA_KULIAH,
            $suffix,
            function () use ($prodiLower, $lingkupLower, $prodiId, $shouldPaginate, $perPage, $page) {
                $query = MataKuliah::with(['cpmks.cpl', 'cpls', 'jobdesks', 'programStudi']);

                if ($prodiLower !== null) {
                    if ($prodiLower === 'fakultas' || $prodiLower === 'umum') {
                        $query->whereRaw('LOWER(lingkup) IN (?, ?)', ['fakultas', 'umum']);
                    } else {
                        $query->where(function ($q) use ($prodiLower) {
                            $q->whereRaw('LOWER(lingkup) IN (?, ?)', ['fakultas', 'umum'])
                                ->orWhereNull('program_studi_id')
                                ->orWhereHas('programStudi', function ($p) use ($prodiLower) {
                                    $p->whereRaw('LOWER(nama) = ?', [$prodiLower])
                                        ->orWhereRaw('LOWER(kode) = ?', [$prodiLower])
                                        ->orWhereRaw('LOWER(nama) LIKE ?', ["%{$prodiLower}%"]);
                                });
                        });
                    }
                } elseif ($lingkupLower !== null) {
                    $query->whereRaw('LOWER(lingkup) = ?', [$lingkupLower]);
                } elseif ($prodiId !== null) {
                    $query->where(function ($q) use ($prodiId) {
                        $q->whereRaw('LOWER(lingkup) IN (?, ?)', ['fakultas', 'umum'])
                            ->orWhereNull('program_studi_id')
                            ->orWhere('program_studi_id', $prodiId);
                    });
                }

                $mapMk = function ($mk) {
                    return [
                        'id' => $mk->id,
                        'kode' => $mk->kode,
                        'nama_mk' => $mk->nama_mk,
                        'sks' => $mk->sks,
                        'lingkup' => $mk->lingkup,
                        'program_studi_id' => $mk->program_studi_id,
                        'program_studi' => $mk->programStudi?->nama,
                        'kompetensi' => $mk->kompetensi,
                        'cpls' => $mk->cpls->map(fn ($c) => [
                            'id' => $c->id,
                            'kode' => $c->kode,
                            'deskripsi' => $c->deskripsi,
                        ]),
                        'cpmks' => $mk->cpmks->map(fn ($c) => [
                            'id' => $c->id,
                            'kode' => $c->kode,
                            'deskripsi' => $c->deskripsi,
                            'cpl_kode' => $c->cpl?->kode,
                            'cpl_id' => $c->cpl_id,
                        ]),
                        'jobdesks' => $mk->jobdesks->map(fn ($j) => [
                            'id' => $j->id,
                            'urutan' => $j->urutan,
                            'deskripsi' => $j->deskripsi,
                        ]),
                    ];
                };

                $query->orderBy('id', 'asc');

                if (! $shouldPaginate) {
                    return [
                        'success' => true,
                        'data' => $query->get()->map($mapMk),
                        'pagination' => null,
                    ];
                }

                $paginator = $query->paginate($perPage, ['*'], 'page', $page);

                return [
                    'success' => true,
                    'data' => collect($paginator->items())->map($mapMk),
                    'pagination' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                        'from' => $paginator->firstItem(),
                        'to' => $paginator->lastItem(),
                    ],
                ];
            }
        );

        return response()->json($payload);
    }

    public function show(int $id): JsonResponse
    {
        $mk = MataKuliah::with(['cpmks.cpl', 'cpls', 'jobdesks', 'programStudi'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $mk->id,
                'kode' => $mk->kode,
                'nama_mk' => $mk->nama_mk,
                'sks' => $mk->sks,
                'lingkup' => $mk->lingkup,
                'program_studi_id' => $mk->program_studi_id,
                'program_studi' => $mk->programStudi?->nama,
                'kompetensi' => $mk->kompetensi,
                'cpls' => $mk->cpls->map(fn ($c) => [
                    'id' => $c->id,
                    'kode' => $c->kode,
                    'deskripsi' => $c->deskripsi,
                ]),
                'cpmks' => $mk->cpmks->map(fn ($c) => [
                    'id' => $c->id,
                    'kode' => $c->kode,
                    'deskripsi' => $c->deskripsi,
                    'cpl_kode' => $c->cpl?->kode,
                    'cpl_id' => $c->cpl_id,
                ]),
                'jobdesks' => $mk->jobdesks->map(fn ($j) => [
                    'id' => $j->id,
                    'urutan' => $j->urutan,
                    'deskripsi' => $j->deskripsi,
                ]),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $isFakultas = $request->input('lingkup') === 'Fakultas';

        $data = $request->validate([
            'program_studi_id' => [$isFakultas ? 'nullable' : 'required', 'exists:program_studis,id'],
            'kode' => ['required', 'string', 'max:20', 'unique:mata_kuliahs,kode'],
            'nama_mk' => ['required', 'string', 'max:150'],
            'sks' => ['required', 'integer', 'min:1', 'max:20'],
            'lingkup' => ['nullable', 'in:Fakultas,Prodi'],
            'kompetensi' => ['nullable', 'string'],
            'cpls' => ['required', 'array', 'min:1'],
            'cpls.*.cpl_id' => ['required', 'exists:cpls,id'],
            'cpls.*.cpmk_deskripsi' => ['required', 'string', 'min:3'],
            'jobdesks' => ['nullable', 'array'],
            'jobdesks.*' => ['string'],
        ], [
            'program_studi_id.required' => 'Pilih Program Studi terlebih dahulu sebelum mengisi data mata kuliah.',
            'cpls.required' => 'Setiap mata kuliah wajib memiliki minimal 1 Capaian Pembelajaran Lulusan (CPL) dan CPMK.',
            'cpls.*.cpmk_deskripsi.required' => 'Deskripsi CPMK wajib diisi untuk setiap CPL yang dipilih.',
        ]);

        $response = DB::transaction(function () use ($data) {
            $mk = MataKuliah::create([
                'program_studi_id' => $data['program_studi_id'] ?? null,
                'kode' => strtoupper(trim($data['kode'])),
                'nama_mk' => $data['nama_mk'],
                'sks' => $data['sks'],
                'lingkup' => $data['lingkup'] ?? 'Prodi',
                'kompetensi' => $data['kompetensi'] ?? 'Mampu memahami dan menerapkan konsep keilmuan secara profesional.',
            ]);

            $cplIds = [];
            foreach ($data['cpls'] as $idx => $cplItem) {
                $cplId = $cplItem['cpl_id'];
                $cplIds[] = $cplId;
                $cpmkKode = $cplItem['cpmk_kode'] ?? ('CPMK-'.($idx + 1));

                Cpmk::create([
                    'mata_kuliah_id' => $mk->id,
                    'cpl_id' => $cplId,
                    'kode' => $cpmkKode,
                    'deskripsi' => $cplItem['cpmk_deskripsi'],
                ]);
            }
            $mk->cpls()->sync(array_unique($cplIds));

            if (! empty($data['jobdesks'])) {
                foreach ($data['jobdesks'] as $idx => $jdText) {
                    MkJobdesk::create([
                        'mata_kuliah_id' => $mk->id,
                        'urutan' => $idx + 1,
                        'deskripsi' => $jdText,
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Mata kuliah berhasil ditambahkan.',
                'data' => $mk->load(['cpmks.cpl', 'cpls', 'jobdesks']),
            ], 201);
        });

        MasterDataCache::invalidateMataKuliah();

        return $response;
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $mk = MataKuliah::findOrFail($id);

        $isFakultas = $request->input('lingkup') === 'Fakultas'
            || ($request->input('lingkup') === null && $mk->lingkup === 'Fakultas');

        $data = $request->validate([
            'program_studi_id' => [$isFakultas ? 'nullable' : 'required', 'exists:program_studis,id'],
            'kode' => ['required', 'string', 'max:20', Rule::unique('mata_kuliahs', 'kode')->ignore($mk->id)],
            'nama_mk' => ['required', 'string', 'max:150'],
            'sks' => ['required', 'integer', 'min:1', 'max:20'],
            'lingkup' => ['nullable', 'in:Fakultas,Prodi'],
            'kompetensi' => ['nullable', 'string'],
            'cpls' => ['required', 'array', 'min:1'],
            'cpls.*.cpl_id' => ['required', 'exists:cpls,id'],
            'cpls.*.cpmk_deskripsi' => ['required', 'string', 'min:3'],
            'jobdesks' => ['nullable', 'array'],
            'jobdesks.*' => ['string'],
        ]);

        $response = DB::transaction(function () use ($mk, $data) {
            $mk->update([
                'program_studi_id' => array_key_exists('program_studi_id', $data) ? $data['program_studi_id'] : $mk->program_studi_id,
                'kode' => strtoupper(trim($data['kode'])),
                'nama_mk' => $data['nama_mk'],
                'sks' => $data['sks'],
                'lingkup' => $data['lingkup'] ?? $mk->lingkup,
                'kompetensi' => $data['kompetensi'] ?? $mk->kompetensi,
            ]);

            $mk->cpmks()->delete();
            $cplIds = [];
            foreach ($data['cpls'] as $idx => $cplItem) {
                $cplId = $cplItem['cpl_id'];
                $cplIds[] = $cplId;
                $cpmkKode = $cplItem['cpmk_kode'] ?? ('CPMK-'.($idx + 1));

                Cpmk::create([
                    'mata_kuliah_id' => $mk->id,
                    'cpl_id' => $cplId,
                    'kode' => $cpmkKode,
                    'deskripsi' => $cplItem['cpmk_deskripsi'],
                ]);
            }
            $mk->cpls()->sync(array_unique($cplIds));

            if (isset($data['jobdesks'])) {
                $mk->jobdesks()->delete();
                foreach ($data['jobdesks'] as $idx => $jdText) {
                    MkJobdesk::create([
                        'mata_kuliah_id' => $mk->id,
                        'urutan' => $idx + 1,
                        'deskripsi' => $jdText,
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Mata kuliah berhasil diperbarui.',
                'data' => $mk->load(['cpmks.cpl', 'cpls', 'jobdesks']),
            ]);
        });

        MasterDataCache::invalidateMataKuliah();

        return $response;
    }

    public function destroy(int $id): JsonResponse
    {
        $mk = MataKuliah::findOrFail($id);

        if ($mk->paketKonversis()->exists()) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FOREIGN_KEY_CONSTRAINT',
                'message' => 'Mata kuliah tidak dapat dihapus karena masih terdaftar dalam paket konversi.',
            ], 409);
        }

        $mk->delete();

        MasterDataCache::invalidateMataKuliah();

        return response()->json([
            'success' => true,
            'message' => 'Mata kuliah berhasil dihapus.',
        ]);
    }
}
