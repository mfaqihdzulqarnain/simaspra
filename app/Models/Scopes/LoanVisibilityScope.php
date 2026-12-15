<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Siapa melihat pinjaman siapa.
 *
 *   Sarpras, Wadir, Pimpinan, Super Admin  → seluruh pinjaman
 *   Laboran                                → pinjaman di lab-nya + pinjamannya sendiri
 *                                            + pinjaman "Umum" (tanpa lab) yang berisi
 *                                              alat/barang massal milik lab-nya
 *   Selain itu                             → hanya pinjaman miliknya
 *
 * Console, scheduler, dan antrean berjalan tanpa login sehingga tidak disaring.
 */
class LoanVisibilityScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if (! $user || $user->canSeeAllUnits()) {
            return;
        }

        $table = $model->getTable();

        if ($user->hasRole('laboran')) {
            $labIds = $user->laboratoryIds();

            $builder->where(function (Builder $q) use ($table, $labIds, $user) {
                $q->where("{$table}.user_id", $user->getKey());

                if (! empty($labIds)) {
                    $q->orWhereIn("{$table}.laboratory_id", $labIds)
                        // Pinjaman tanpa lab tetapi isinya milik lab laboran
                        ->orWhere(fn (Builder $umum) => $umum
                            ->whereNull("{$table}.laboratory_id")
                            ->where(fn (Builder $isi) => $isi
                                ->whereHas('consumableItems.consumable', fn (Builder $c) => $c
                                    ->whereIn('consumables.laboratory_id', $labIds))
                                ->orWhereHas('items.asset', fn (Builder $a) => $a
                                    ->withoutGlobalScopes()
                                    ->whereHas('room', fn (Builder $r) => $r->whereIn('rooms.laboratory_id', $labIds)))));
                }
            });

            return;
        }

        $builder->where("{$table}.user_id", $user->getKey());
    }
}