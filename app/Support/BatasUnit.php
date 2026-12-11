<?php

namespace App\Support;

use App\Enums\UnitType;
use App\Models\Asset;
use App\Models\Consumable;
use App\Models\Laboratory;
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
 */
class BatasUnit
{
    /** Peran yang dibatasi per unit. Tambahkan 'dosen' bila dosen juga perlu dibatasi. */
    public const PERAN = ['mahasiswa'];

    /** Peran yang tetap lintas unit walau juga memegang peran di atas */
    public const PERAN_BEBAS = ['super_admin', 'kabag_sarpras', 'pimpinan', 'wadir', 'laboran'];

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
        $unitId = $user->unit_id;

        if (! $unitId) {
            return $query->whereRaw('1 = 0');
        }

        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->where($kolom, $unitId)
            ->orWhereHas('room.laboratory', fn (Builder $l) => $l->where('unit_id', $unitId)));
    }

    /** Barang & alat massal milik unit pengguna, atau milik lab di bawah unitnya */
    public static function saringBarang(Builder $query, User $user): Builder
    {
        $unitId = $user->unit_id;

        if (! $unitId) {
            return $query->whereRaw('1 = 0');
        }

        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->where($kolom, $unitId)
            ->orWhereHas('laboratory', fn (Builder $l) => $l->where('unit_id', $unitId)));
    }

    /** Ruang unit sendiri + ruang umum (tanpa unit, atau unit bukan prodi) */
    public static function saringRuang(Builder $query, User $user): Builder
    {
        $unitId = $user->unit_id;
        $kolom = $query->getModel()->qualifyColumn('unit_id');

        return $query->where(fn (Builder $w) => $w
            ->whereNull($kolom)
            ->when($unitId, fn (Builder $q) => $q->orWhere($kolom, $unitId))
            ->orWhereHas('unit', fn (Builder $u) => $u->where('type', '!=', UnitType::Prodi->value)));
    }

    /** Pilihan laboratorium pada formulir peminjaman */
    public static function opsiLab(?User $user): array
    {
        return Laboratory::active()
            ->when(static::berlaku($user), fn (Builder $q) => $q->where('unit_id', $user->unit_id ?? 0))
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

        $unitId = $user->unit_id;

        return $unitId && (
            (int) $asset->unit_id === (int) $unitId
            || (int) $asset->room?->laboratory?->unit_id === (int) $unitId
        );
    }

    public static function bolehBarang(User $user, Consumable $barang): bool
    {
        if (! static::berlaku($user)) {
            return true;
        }

        $unitId = $user->unit_id;

        return $unitId && (
            (int) $barang->unit_id === (int) $unitId
            || (int) $barang->laboratory?->unit_id === (int) $unitId
        );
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
