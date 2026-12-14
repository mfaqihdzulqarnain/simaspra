<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UsersTable
{
    /**
     * Reset sandi massal hanya untuk akun yang perannya MURNI salah satu
     * dari daftar ini (satu peran saja). Akun dengan peran campuran,
     * misalnya dosen + laboran, atau kabag/pimpinan, selalu dilewati.
     */
    public const PERAN_RESET_MASSAL = ['mahasiswa', 'dosen'];

    public static function bolehResetMassal(User $user): bool
    {
        $peran = $user->roles->pluck('name');

        return $peran->count() === 1 && in_array($peran->first(), self::PERAN_RESET_MASSAL, true);
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn(Builder $query) => $query->with([
                'unit:id,name',
                'roles:id,name',
            ]))
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn(User $record) => $record->position),

                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),

                TextColumn::make('nip')->label('NIP')->searchable()->placeholder('—')->toggleable(),

                TextColumn::make('nim')->label('NIM')->searchable()->placeholder('—')->toggleable(),

                TextColumn::make('unit.name')->label('Unit')->placeholder('—')->sortable(),

                TextColumn::make('roles.name')
                    ->label('Peran')
                    ->badge()
                    ->separator(',')
                    ->placeholder('Belum ada peran')
                    ->color(fn(?string $state) => $state ? 'primary' : 'warning'),

                TextColumn::make('last_login_at')
                    ->label('Terakhir Masuk')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Belum pernah')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')->label('Aktif')->boolean()->alignCenter(),
            ])
            ->filters([
                SelectFilter::make('roles')
                    ->label('Peran')
                    ->relationship('roles', 'name')
                    ->multiple()
                    ->preload(),

                SelectFilter::make('unit_id')
                    ->label('Unit')
                    ->relationship('unit', 'name')
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('is_active')
                    ->label('Status Akun')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->defaultSort('name')
            ->recordActions([
                Action::make('reset_sandi')
                    ->label('Reset Sandi')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading(fn(User $record) => 'Reset Sandi: ' . $record->name)
                    ->modalDescription(fn(User $record) => filled($record->nim) || filled($record->nip)
                        ? 'Kata sandi dikembalikan ke NIM/NIP. Minta pengguna segera menggantinya.'
                        : 'Akun ini tidak punya NIM maupun NIP, jadi isi kata sandi baru secara manual.')
                    ->modalSubmitActionLabel('Reset')
                    // Isian hanya muncul bila tidak ada NIM/NIP yang bisa dipakai
                    ->schema(fn(User $record) => filled($record->nim) || filled($record->nip) ? [] : [
                        TextInput::make('password')
                            ->label('Kata Sandi Baru')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->default(fn() => Str::password(12, symbols: false))
                            ->helperText('Minimal 8 karakter. Catat sebelum menyimpan.'),
                    ])
                    // Reset akun sendiri lewat menu Profil, bukan dari sini
                    ->visible(fn (User $record) => $record->getKey() !== Auth::id()
                        && Auth::user()?->hasAnyRole(['kabag_sarpras', 'super_admin'])
                        // Akun super admin hanya bisa direset oleh super admin
                        && (! $record->hasRole('super_admin') || Auth::user()?->hasRole('super_admin')))
                    ->action(function (User $record, array $data) {
                        $sandi = $record->nim ?: ($record->nip ?: ($data['password'] ?? null));

                        if (blank($sandi)) {
                            Notification::make()->danger()->title('Kata sandi baru wajib diisi')->send();

                            return;
                        }

                        $record->forceFill(['password' => Hash::make($sandi)])->save();

                        Notification::make()
                            ->success()
                            ->title('Kata sandi direset')
                            ->body(filled($record->nim) || filled($record->nip)
                                ? 'Kembali ke ' . (filled($record->nim) ? 'NIM' : 'NIP') . '. Minta pengguna segera menggantinya.'
                                : 'Kata sandi baru: ' . $sandi . ' — catat sekarang, pesan ini tidak tersimpan.')
                            ->persistent()
                            ->send();
                    }),
                EditAction::make()->label(''),
            ])
            // Kotak centang judul memilih satu halaman; lalu klik "Pilih semua N"
            // pada pita di atas tabel untuk memilih seluruh hasil lintas halaman.
            ->selectCurrentPageOnly(false)
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('reset_sandi_massal')
                        ->label('Reset Sandi ke NIM/NIP')
                        ->icon(Heroicon::OutlinedKey)
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Reset Sandi Akun Terpilih')
                        ->modalDescription(function (Collection $records) {
                            $records->loadMissing('roles:id,name');
                            $boleh = $records->filter(fn (User $u) => static::bolehResetMassal($u))->count();
                            $lewat = $records->count() - $boleh;

                            return 'Dari '.$records->count().' akun terpilih, '.$boleh.' akun berperan murni mahasiswa atau dosen '
                                .'akan dikembalikan sandinya ke NIM, atau NIP bila NIM kosong.'
                                .($lewat > 0 ? ' '.$lewat.' akun lain (peran campuran, laboran, kabag, pimpinan, dan sejenisnya) dilewati.' : '')
                                .' Akun tanpa NIM/NIP juga dilewati.';
                        })
                        ->modalSubmitActionLabel('Reset Sekarang')
                        ->visible(fn () => Auth::user()?->hasAnyRole(['super_admin', 'kabag_sarpras']))
                        ->action(function (Collection $records) {
                            $berhasil = 0;
                            $tanpaNomor = 0;
                            $bukanSasaran = 0;

                            $records->loadMissing('roles:id,name');

                            foreach ($records as $user) {
                                /** @var User $user */
                                if ($user->getKey() === Auth::id() || (int) $user->getKey() === 1) {
                                    continue;
                                }

                                // Hanya peran murni mahasiswa / dosen
                                if (! static::bolehResetMassal($user)) {
                                    $bukanSasaran++;

                                    continue;
                                }

                                $user->resetPasswordToIdentity() ? $berhasil++ : $tanpaNomor++;
                            }

                            Notification::make()
                                ->success()
                                ->title($berhasil.' kata sandi dikembalikan ke NIM/NIP')
                                ->body(collect([
                                    $bukanSasaran > 0 ? $bukanSasaran.' akun dilewati karena perannya bukan murni mahasiswa atau dosen.' : null,
                                    $tanpaNomor > 0 ? $tanpaNomor.' akun tanpa NIM/NIP dilewati. Reset satu per satu untuk mengisi sandi manual.' : null,
                                    'Minta pengguna segera mengganti kata sandinya.',
                                ])->filter()->implode(' '))
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('nonaktifkan')
                        ->label('Nonaktifkan Terpilih')
                        ->icon('heroicon-m-lock-closed')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Nonaktifkan Akun')
                        ->modalDescription('Akun tidak bisa masuk sistem, tapi seluruh riwayatnya tetap tersimpan.')
                        ->visible(fn() => Auth::user()?->hasAnyRole(['super_admin', 'kabag_sarpras']))
                        ->action(function (Collection $records) {
                            // Cegah menonaktifkan akun sendiri
                            $sasaran = $records->reject(fn (User $u) => $u->getKey() === Auth::id()
                                || ($u->hasRole('super_admin') && ! Auth::user()->hasRole('super_admin')));

                            $sasaran->each->update(['is_active' => false]);

                            Notification::make()
                                ->success()
                                ->title($sasaran->count() . ' akun dinonaktifkan')
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('aktifkan')
                        ->label('Aktifkan Terpilih')
                        ->icon('heroicon-m-lock-open')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn() => Auth::user()?->hasAnyRole(['super_admin', 'kabag_sarpras']))
                        ->action(function (Collection $records) {
                            $records->each->update(['is_active' => true]);

                            Notification::make()
                                ->success()
                                ->title($records->count() . ' akun diaktifkan')
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Belum ada pengguna')
            ->emptyStateDescription('Tambahkan pengguna dan tetapkan peran serta unitnya.');
    }
}
