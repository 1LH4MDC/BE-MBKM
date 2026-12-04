<?php

namespace App\Support;

use App\Models\PeriodeAkademik;
use Illuminate\Support\Facades\Cache;

class MasterDataCache
{
    public const DOMAIN_PROGRAM_STUDI = 'program_studi';

    public const DOMAIN_PERIODE_AKADEMIK = 'periode_akademik';

    public const DOMAIN_CPL = 'cpl';

    public const DOMAIN_MATA_KULIAH = 'mata_kuliah';

    public const DOMAIN_PAKET_KONVERSI = 'paket_konversi';

    public const DOMAIN_MITRA = 'mitra';

    public const DEFAULT_TTL_SECONDS = 600;

    private const PERIODE_LOOKUP_KEY = 'master_cache:periode_akademik:lookup';

    /**
     * Cache a payload strictly as a plain PHP array (safe with serializable_classes => false).
     *
     * @param  callable(): mixed  $resolver
     * @return array<string, mixed>
     */
    public static function rememberArray(
        string $domain,
        string $suffix,
        callable $resolver,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): array {
        $version = self::getVersion($domain);
        $cacheKey = "master_cache:{$domain}:v{$version}:{$suffix}";

        /** @var array<string, mixed> $cached */
        $cached = Cache::remember($cacheKey, $ttlSeconds, static function () use ($resolver): array {
            $encoded = json_encode($resolver(), JSON_THROW_ON_ERROR);

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        });

        return $cached;
    }

    /**
     * Build a short, filesystem-safe cache key suffix from query parameters.
     *
     * @param  array<string, mixed>  $params
     */
    public static function suffixFromParams(array $params): string
    {
        ksort($params);

        return md5(json_encode($params, JSON_THROW_ON_ERROR));
    }

    public static function getVersion(string $domain): int
    {
        return (int) Cache::get(self::versionKey($domain), 1);
    }

    public static function bump(string ...$domains): void
    {
        foreach ($domains as $domain) {
            $key = self::versionKey($domain);
            $next = (int) Cache::get($key, 1) + 1;
            Cache::forever($key, $next);
        }
    }

    public static function invalidatePeriode(): void
    {
        self::bump(self::DOMAIN_PERIODE_AKADEMIK);
        Cache::forget(self::PERIODE_LOOKUP_KEY);
    }

    public static function invalidateCpl(): void
    {
        self::bump(
            self::DOMAIN_CPL,
            self::DOMAIN_MATA_KULIAH,
            self::DOMAIN_PAKET_KONVERSI,
        );
    }

    public static function invalidateMataKuliah(): void
    {
        self::bump(
            self::DOMAIN_MATA_KULIAH,
            self::DOMAIN_PAKET_KONVERSI,
        );
    }

    public static function invalidatePaketKonversi(): void
    {
        self::bump(self::DOMAIN_PAKET_KONVERSI);
    }

    public static function invalidateMitra(): void
    {
        self::bump(self::DOMAIN_MITRA);
    }

    /**
     * Cached plain-array lookup table of all periode_akademiks rows.
     *
     * @return list<array{id: int, tahun_ajaran: string, semester: string, is_aktif: bool}>
     */
    public static function getPeriodeLookup(): array
    {
        /** @var list<array{id: int, tahun_ajaran: string, semester: string, is_aktif: bool}> $rows */
        $rows = Cache::remember(self::PERIODE_LOOKUP_KEY, self::DEFAULT_TTL_SECONDS, static function (): array {
            return PeriodeAkademik::query()
                ->orderBy('id', 'asc')
                ->get(['id', 'tahun_ajaran', 'semester', 'is_aktif'])
                ->map(static fn (PeriodeAkademik $p): array => [
                    'id' => (int) $p->id,
                    'tahun_ajaran' => (string) $p->tahun_ajaran,
                    'semester' => (string) $p->semester,
                    'is_aktif' => (bool) $p->is_aktif,
                ])
                ->values()
                ->all();
        });

        return $rows;
    }

    /**
     * Return the currently active periode_akademik.id from the plain-array lookup cache.
     */
    public static function getActivePeriodeId(): ?int
    {
        foreach (self::getPeriodeLookup() as $row) {
            if ($row['is_aktif']) {
                return $row['id'];
            }
        }

        return null;
    }

    /**
     * Resolve a raw tahun_ajaran filter string (e.g. "2026/2027 Ganjil" or "2025/2026")
     * to matching periode_akademik.id values using the plain-array lookup cache.
     *
     * @return list<int>
     */
    public static function resolvePeriodeIdsFromLabel(string $rawTahun): array
    {
        $trimmed = trim($rawTahun);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split('/\s+/', $trimmed);
        $tahun = $parts[0] ?? null;
        $semester = $parts[1] ?? null;

        $ids = [];
        foreach (self::getPeriodeLookup() as $row) {
            if ($tahun && $semester) {
                if ($row['tahun_ajaran'] === $tahun && strcasecmp($row['semester'], $semester) === 0) {
                    $ids[] = $row['id'];
                }
            } elseif ($tahun) {
                if ($row['tahun_ajaran'] === $tahun) {
                    $ids[] = $row['id'];
                }
            }
        }

        return $ids;
    }

    private static function versionKey(string $domain): string
    {
        return "master_cache:v:{$domain}";
    }
}
