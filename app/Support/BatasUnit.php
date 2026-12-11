<?php

namespace App\Support;

use App\Enums\UnitType;
use App\Models\Asset;
use App\Models\Consumable;
use App\Models\Laboratory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembatasan per unit/prodi untuk peran pemakai (saat ini: mahasiswa).
 *
 * Mahasiswa hanya melihat dan meminjam:
 * - aset milik unit/prodinya, atau yang berada di ruang lab milik unitnya
 * - barang & alat massal milik unitnya, atau milik lab di bawah unitnya
 * - laboratorium milik unitnya
 *
 * Ruang yang bisa direservasi: ruang unitnya sendiri, ditambah ruang umum
 * (tanpa unit, atau milik unit yang bukan program studi, misalnya aula
 * di bawah Bagian Sarana dan Prasarana).
 *
 * Mahasiswa tanpa unit tidak melihat aset, barang, maupun lab apa pun.
 *
 * Prodi serumpun (UNIT_SERUMPUN) diperlakukan sebagai satu unit:
 * mahasiswanya saling melihat lab, alat, dan barang massal.
 */
class BatasUnit
{
    /** Peran yang dibatasi per unit. Tambahkan 'dosen' bila dosen juga perlu dibatasi. */
    public const PERAN = ['mahasiswa'];

    /** Peran yang tetap lintas unit walau juga memegang peran di atas */
    public const PERAN_BEBAS = ['super_admin', 'kabag_sarpras', 'pimpinan', 'wadir', 'laboran'];

    /**
     * Kelompok prodi serumpun, dicocokkan dari potongan nama unit
     * (tidak peka huruf besar-kecil). Satu baris = satu kelompok.
     */
    public const UNIT_SERUMPUN = [
        ['D3 Kebidanan', 'D4 Kebidanan'],
    ];

    /** @var array<int, array<int>> simpanan per permintaan */
    protected static array $cacheUnit = [];

    /** Unit pengguna ditambah unit serumpunnya */
    public static function unitIds(User $user): array
    {
        $unitId = (int) $user->unit_id;

        if (! $unitId) {
            return [];
        }

        if (isset(static::$cacheUnit[$unitId])) {
            return static::$cacheUnit[$unitId];
        }

        $ids = [$unitId];
        $nama = mb_strtolower((string) Unit::query()->whereKey($unitId)->value('name'));

        foreach (self::UNIT_SERUMPUN as $kelompok) {
            $cocok = collect($kelompok)->contains(fn ($p) => str_contains($nama, mb_strtolower($p)));

            if (! $cocok) {
                continue;
            }

            $ids = array_merge($ids, Unit::query()
                ->where(function (Builder $q) use ($kelompok) {
                    foreach ($kelompok as $p) {
                        $q->orWhere('name', 'like', '%'.$p.'%');
                    }
                })
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        return static::$cacheUnit[$unitId] = array_values(array_unique($ids));
    }

    public static function berlaku(?User $user): bool
    {
        if (! $user || ! $user->hasAnyRole(self::PERAN)) {
            return false;
        }

        if ($user->hasAnyRole(self::PERAN_BEBAS)) {
            return false;
        }

        return ! (method_exists($user, 'canSeeAllUnits') && $user->canSeeAllUnits());
    }

    /* ------------------------------- Kueri -------------------------------- */

    /** Aset milik unit pengguna, atau berada di ruang lab milik unitnya */
    public static function saringAset(Builder $query, User $user): Builder
    {
        $ids = static::unitIds($user);

        if (empty($ids)) {
            return $query->whereRaw('1 = 0');
        }

        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->whereIn($kolom, $ids)
            ->orWhereHas('room.laboratory', fn (Builder $l) => $l->whereIn('laboratories.unit_id', $ids)));
    }

    /** Barang & alat massal milik unit pengguna, atau milik lab di bawah unitnya */
    public static function saringBarang(Builder $query, User $user): Builder
    {
        $ids = static::unitIds($user);

        if (empty($ids)) {
            return $query->whereRaw('1 = 0');
        }

        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->whereIn($kolom, $ids)
            ->orWhereHas('laboratory', fn (Builder $l) => $l->whereIn('laboratories.unit_id', $ids)));
    }

    /** Ruang unit sendiri + ruang umum (tanpa unit, atau unit bukan prodi) */
    public static function saringRuang(Builder $query, User $user): Builder
    {
        $ids = static::unitIds($user);
        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->whereNull($kolom)
            ->when($ids, fn (Builder $q) => $q->orWhereIn($kolom, $ids))
            ->orWhereHas('unit', fn (Builder $u) => $u->where('type', '!=', UnitType::Prodi->value)));
    }

    /**
     * Lab yang terkait dengan unit pengguna, salah satu dari:
     * - Unit Pengelola lab = unit pengguna
     * - ada ruang lab yang dimiliki unit pengguna
     * - ada aset di lab yang dimiliki unit pengguna
     * Dibuat longgar karena Unit Pengelola lab kadang diisi unit induk
     * (misalnya Akademik), sementara ruang dan alatnya milik prodi.
     */
    public static function saringLab(Builder $query, User $user): Builder
    {
        $ids = static::unitIds($user);

        if (empty($ids)) {
            return $query->whereRaw('1 = 0');
        }

        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->whereIn($kolom, $ids)
            ->orWhereHas('rooms', fn (Builder $r) => $r->whereIn('rooms.unit_id', $ids))
            ->orWhereHas('assets', fn (Builder $a) => $a
                ->withoutGlobalScope('unit')
                ->whereIn('assets.unit_id', $ids)));
    }

    /** Pilihan laboratorium pada formulir peminjaman */
    public static function opsiLab(?User $user): array
    {
        return Laboratory::active()
            ->when(static::berlaku($user), fn (Builder $q) => static::saringLab($q, $user))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /* ------------------------------ Per barang ----------------------------- */

    public static function bolehAset(User $user, Asset $asset): bool
    {
        if (! static::berlaku($user)) {
            return true;
        }

        $ids = static::unitIds($user);

        return in_array((int) $asset->unit_id, $ids, true)
            || in_array((int) $asset->room?->laboratory?->unit_id, $ids, true);
    }

    public static function bolehBarang(User $user, Consumable $barang): bool
    {
        if (! static::berlaku($user)) {
            return true;
        }

        $ids = static::unitIds($user);

        return in_array((int) $barang->unit_id, $ids, true)
            || in_array((int) $barang->laboratory?->unit_id, $ids, true);
    }

    /** "Prodi D4 Tek. Laboratorium Medis · Lab Kimia Klinik" */
    public static function pemilik(Asset $asset): string
    {
        $lab = $asset->room?->laboratory;

        return collect([
            $asset->unit?->name ?? $lab?->unit?->name,
            $lab?->name,
        ])->filter()->unique()->implode(' · ') ?: 'unit lain';
    }
}
