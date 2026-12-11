<?php

namespace App\Filament\Pages;

use App\Services\BackupService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

/**
 * Backup & Restore: buat cadangan database / lengkap, unduh, hapus,
 * dan pulihkan dari berkas yang ada atau yang diunggah.
 * Hanya untuk Administrator dan Kabag Sarana & Prasarana.
 */
class BackupData extends Page implements HasTable
{
    use InteractsWithTable;

    /** Peran yang boleh membuka halaman ini */
    public const PERAN = ['super_admin', 'kabag_sarpras'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Backup & Restore';

    protected static ?string $title = 'Backup & Restore';

    /** Tepat setelah Pengaturan Sistem (90) */
    protected static ?int $navigationSort = 91;

    protected static ?string $slug = 'backup';

    protected string $view = 'filament.pages.backup-data';

    public static function canAccess(): bool
    {
        return Auth::user()?->hasAnyRole(self::PERAN) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /* ------------------------------ Tombol atas ----------------------------- */

    protected function getHeaderActions(): array
    {
        return [
            Action::make('buat')
                ->label('Buat Backup')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('primary')
                ->modalHeading('Buat Backup')
                ->modalDescription('Proses bisa memakan waktu beberapa menit untuk data besar. Jangan tutup halaman sampai selesai.')
                ->modalSubmitActionLabel('Buat Sekarang')
                ->schema([
                    Radio::make('jenis')
                        ->label('Jenis backup')
                        ->options([
                            'db' => 'Database saja (.sql)',
                            'lengkap' => 'Lengkap (.zip): database + berkas unggahan (foto, dokumen, logo)',
                        ])
                        ->default('lengkap')
                        ->required()
                        ->live(),

                    Toggle::make('dengan_kode')
                        ->label('Sertakan kode aplikasi')
                        ->helperText('Folder app, config, resources, routes, dan lainnya. Tanpa .env dan vendor. Ukuran zip jadi lebih besar.')
                        ->visible(fn (Get $get) => $get('jenis') === 'lengkap'),
                ])
                ->action(function (array $data) {
                    $this->pastikanBoleh();

                    try {
                        $nama = $data['jenis'] === 'db'
                            ? BackupService::buatDatabase()
                            : BackupService::buatLengkap((bool) ($data['dengan_kode'] ?? false));
                    } catch (Throwable $e) {
                        report($e);

                        Notification::make()->danger()->title('Backup gagal')->body($e->getMessage())->persistent()->send();

                        return;
                    }

                    Notification::make()->success()->title('Backup selesai')->body($nama)->send();
                }),

            Action::make('pulihkan_unggah')
                ->label('Pulihkan dari Berkas')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('danger')
                ->modalHeading('Pulihkan dari berkas backup')
                ->modalDescription('Unggah berkas .sql atau .zip hasil Backup SIMASPRA. Seluruh isi database akan diganti dengan isi berkas.')
                ->modalSubmitActionLabel('Pulihkan')
                ->schema([
                    FileUpload::make('berkas')
                        ->label('Berkas backup (.sql atau .zip)')
                        ->disk('local')
                        ->directory('backup-unggah')
                        ->preserveFilenames()
                        ->maxSize(2097152) // 2048 MB (dalam kilobyte)
                        ->required(),

                    ...$this->isianKonfirmasi(),
                ])
                ->action(function (array $data) {
                    $this->pastikanBoleh();

                    $relatif = is_array($data['berkas']) ? reset($data['berkas']) : $data['berkas'];
                    $sumber = Storage::disk('local')->path($relatif);

                    try {
                        $nama = BackupService::simpanUnggahan($sumber, basename($relatif));
                        $this->jalankanPemulihan($nama);
                    } catch (Throwable $e) {
                        report($e);
                        File::delete($sumber);

                        Notification::make()->danger()->title('Pemulihan gagal')->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }

    /* -------------------------------- Tabel -------------------------------- */

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => BackupService::daftar())
            ->columns([
                TextColumn::make('nama')
                    ->label('Nama Berkas')
                    ->weight('medium')
                    ->copyable()
                    ->description(fn (array $record) => $record['keterangan'] ? ucfirst($record['keterangan']) : null),

                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Lengkap' => 'success',
                        'Database' => 'info',
                        default => 'gray',
                    }),

                TextColumn::make('ukuran')
                    ->label('Ukuran')
                    ->formatStateUsing(fn ($state) => BackupService::ukuranTerbaca((int) $state))
                    ->alignEnd(),

                TextColumn::make('dibuat')
                    ->label('Dibuat')
                    ->formatStateUsing(fn ($state) => $state->translatedFormat('d M Y, H:i').' WIB')
                    ->description(fn (array $record) => $record['dibuat']->diffForHumans()),
            ])
            ->recordActions([
                Action::make('unduh')
                    ->label('Unduh')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->action(function (array $record): ?BinaryFileResponse {
                        $this->pastikanBoleh();
                        $path = BackupService::jalur($record['nama']);

                        return $path ? response()->download($path) : null;
                    }),

                Action::make('pulihkan')
                    ->label('Pulihkan')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('danger')
                    ->modalHeading(fn (array $record) => 'Pulihkan dari '.$record['nama'])
                    ->modalDescription('Seluruh isi database akan diganti dengan isi berkas ini.')
                    ->modalSubmitActionLabel('Pulihkan')
                    ->schema($this->isianKonfirmasi())
                    ->action(function (array $record) {
                        $this->pastikanBoleh();

                        try {
                            $this->jalankanPemulihan($record['nama']);
                        } catch (Throwable $e) {
                            report($e);

                            Notification::make()->danger()->title('Pemulihan gagal')->body($e->getMessage())->persistent()->send();
                        }
                    }),

                Action::make('hapus')
                    ->label('')
                    ->tooltip('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => 'Hapus '.$record['nama'].'?')
                    ->modalDescription('Berkas backup ini akan dihapus permanen dari server.')
                    ->action(function (array $record) {
                        $this->pastikanBoleh();
                        BackupService::hapus($record['nama']);

                        Notification::make()->success()->title('Backup dihapus')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateIcon(Heroicon::OutlinedCircleStack)
            ->emptyStateHeading('Belum ada backup')
            ->emptyStateDescription('Klik "Buat Backup" untuk membuat cadangan pertama.');
    }

    /* ------------------------------- Pembantu ------------------------------ */

    /** Konfirmasi bersama untuk dua cara pemulihan */
    protected function isianKonfirmasi(): array
    {
        return [
            Text::make('Sebelum memulihkan, sistem otomatis membuat backup database saat ini (berakhiran "sebelum-pulih"). Berkas unggahan yang sudah ada tidak dihapus. Kode aplikasi tidak ikut dipulihkan. Setelah selesai, semua pengguna perlu masuk ulang.'),

            Checkbox::make('paham')
                ->label('Saya paham seluruh data saat ini akan diganti dengan isi backup')
                ->accepted()
                ->required(),

            TextInput::make('sandi')
                ->label('Kata sandi Anda')
                ->password()
                ->revealable()
                ->currentPassword()
                ->required(),
        ];
    }

    protected function jalankanPemulihan(string $nama): void
    {
        $path = BackupService::jalur($nama);

        if (! $path) {
            throw new \RuntimeException('Berkas backup tidak ditemukan.');
        }

        $hasil = BackupService::pulihkan($path);

        Notification::make()
            ->success()
            ->title('Pemulihan selesai')
            ->body($hasil['perintah_sql'].' perintah SQL dijalankan, '.$hasil['berkas'].' berkas dikembalikan. Cadangan sebelum pulih: '.$hasil['cadangan_sebelum'].'. Silakan masuk ulang.')
            ->persistent()
            ->send();
    }

    protected function pastikanBoleh(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
