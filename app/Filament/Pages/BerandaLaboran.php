<?php

namespace App\Filament\Pages;

use App\Enums\LoanStatus;
use App\Models\Asset;
use App\Models\Consumable;
use App\Models\DamageReport;
use App\Models\Laboratory;
use App\Models\Loan;
use App\Services\ReminderService;
use App\Support\Sapra;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BerandaLaboran extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = 'Laboratorium';

    protected static ?string $navigationLabel = 'Beranda Lab';

    protected static ?string $title = 'Beranda Laboratorium';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.beranda-laboran';

    /** Lab yang sedang dilihat; null = semua lab yang boleh dilihat */
    public ?int $labId = null;

    /** Rentang grafik tren: bulan | 3bulan | 6bulan */
    public string $periode = '6bulan';

    /** Simpanan per permintaan agar daftar lab tidak dihitung berulang */
    protected ?array $opsiLab = null;

    /** Hanya tampil bagi yang mengurus lab */
    public static function canAccess(): bool
    {
        return Auth::user()?->hasAnyRole(['laboran', 'kabag_sarpras', 'super_admin']) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $opsi = $this->labOptions();

        // Laboran yang memegang satu lab langsung terpilih
        if (count($opsi) === 1) {
            $this->labId = (int) array_key_first($opsi);
        }

        $this->form->fill([
            'labId' => $this->labId,
            'periode' => $this->periode,
        ]);
    }

    /* ------------------------------ Penyaring ------------------------------ */

    /** Pilihan lab (bisa dicari) + periode tren, langsung memuat ulang data */
    public function form(Schema $schema): Schema
    {
        $semua = $this->bisaPilihSemua();
        $jumlah = count($this->labOptions());

        return $schema->components([
            Grid::make(['default' => 1, 'md' => 3])->schema([
                Select::make('labId')
                    ->label('Laboratorium')
                    ->options(fn (): array => $this->labOptions())
                    ->searchable()
                    ->native(false)
                    ->placeholder($semua ? 'Semua laboratorium ('.$jumlah.')' : 'Pilih laboratorium')
                    ->selectablePlaceholder($semua)
                    ->noSearchResultsMessage('Laboratorium tidak ditemukan.')
                    ->live()
                    ->columnSpan(['md' => 2]),

                Select::make('periode')
                    ->label('Periode tren')
                    ->options(fn (): array => $this->periodeOptions())
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->live(),
            ]),
        ]);
    }

    public function periodeOptions(): array
    {
        return [
            'bulan' => 'Bulan ini',
            '3bulan' => '3 bulan terakhir',
            '6bulan' => '6 bulan terakhir',
        ];
    }

    /** Nama lab terpilih, atau null bila melihat semua */
    public function namaLab(): ?string
    {
        return $this->labId ? ($this->labOptions()[$this->labId] ?? null) : null;
    }

    /* ----------------------------- Pilihan lab ----------------------------- */

    /**
     * Admin & Kabag Sarpras: semua lab aktif.
     * Laboran: hanya lab yang ditugaskan kepadanya.
     *
     * @return array<int, string>  [id => nama]
     */
    public function labOptions(): array
    {
        if ($this->opsiLab !== null) {
            return $this->opsiLab;
        }

        $user = Auth::user();

        if ($user->hasRole('laboran') && ! $user->canSeeAllUnits()) {
            return $this->opsiLab = $user->laboratories()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'laboratories.id')
                ->all();
        }

        return $this->opsiLab = Laboratory::active()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Pilihan "Semua laboratorium" hanya bila ada lebih dari satu lab */
    public function bisaPilihSemua(): bool
    {
        return count($this->labOptions()) > 1;
    }

    /**
     * Lab yang sedang dilihat:
     * - [id]          : satu lab terpilih
     * - [id, id, ...] : laboran memilih "semua" (hanya lab miliknya)
     * - null          : admin memilih "semua" (seluruh lab)
     */
    protected function labIds(): ?array
    {
        $opsi = array_keys($this->labOptions());

        if ($this->labId && in_array($this->labId, $opsi, true)) {
            return [$this->labId];
        }

        $user = Auth::user();

        if ($user->hasRole('laboran') && ! $user->canSeeAllUnits()) {
            return $opsi;
        }

        return null;
    }

    /** Saring kolom laboratory_id sesuai lab yang dilihat */
    protected function saringLab(Builder $query, string $kolom = 'laboratory_id'): Builder
    {
        $ids = $this->labIds();

        return $ids === null
            ? $query->whereNotNull($kolom)
            : $query->whereIn($kolom, $ids);
    }

    /* -------------------------------- Angka -------------------------------- */

    public function stats(): array
    {
        $hariIni = $this->query()
            ->where('status', LoanStatus::Dipinjam)
            ->whereDate('end_at', today())
            ->where('end_at', '>=', now())
            ->count();

        return [
            'total_aset' => $this->assetQuery()->count(),
            'massal' => $this->consumableQuery()->count(),
            'massal_menipis' => $this->consumableQuery()->lowStock()->count(),
            'menunggu' => $this->query()->where('status', LoanStatus::Diajukan)->count(),
            'siap_ambil' => $this->query()->where('status', LoanStatus::Disetujui)->count(),
            'dipinjam' => $this->query()->ongoing()->count(),
            'hari_ini' => $hariIni,
            'terlambat' => $this->overdueQuery()->count(),
            'kerusakan' => $this->damageQuery()->where('is_processed', false)->count(),
        ];
    }

    /* ------------------------------ Grafik tren ----------------------------- */

    /**
     * Jumlah peminjaman per batang:
     * - Bulan ini       : per hari
     * - 3 bulan terakhir: per minggu
     * - 6 bulan terakhir: per bulan
     *
     * @return array{data: array<int, array{label: string, jumlah: int}>, keterangan: string, warna: string}
     */
    public function tren(): array
    {
        $sampai = now()->endOfDay();

        [$dari, $langkah, $keterangan] = match ($this->periode) {
            'bulan' => [now()->startOfMonth(), 'hari', 'Per hari · '.now()->locale('id')->translatedFormat('F Y')],
            '3bulan' => [now()->subMonths(3)->startOfWeek(), 'minggu', 'Per minggu · 3 bulan terakhir'],
            default => [now()->subMonths(5)->startOfMonth(), 'bulan', 'Per bulan · 6 bulan terakhir'],
        };

        $kunci = fn (Carbon $t): string => match ($langkah) {
            'hari' => $t->format('Y-m-d'),
            'minggu' => $t->copy()->startOfWeek()->format('Y-m-d'),
            default => $t->format('Y-m'),
        };

        $hitung = $this->query()
            ->whereBetween('start_at', [$dari, $sampai])
            ->pluck('start_at')
            ->countBy(fn ($t) => $kunci(Carbon::parse($t)));

        $data = [];
        $cursor = $dari->copy();

        while ($cursor <= $sampai) {
            $data[] = [
                'label' => match ($langkah) {
                    'hari' => $cursor->format('j'),
                    'minggu' => $cursor->locale('id')->translatedFormat('j M'),
                    default => $cursor->locale('id')->translatedFormat('M y'),
                },
                'jumlah' => (int) ($hitung[$kunci($cursor)] ?? 0),
            ];

            match ($langkah) {
                'hari' => $cursor->addDay(),
                'minggu' => $cursor->addWeek(),
                default => $cursor->addMonthNoOverflow(),
            };
        }

        return [
            'data' => $data,
            'keterangan' => $keterangan.' · '.($this->namaLab() ?? 'Seluruh laboratorium'),
            'warna' => Sapra::themeColor('primary'),
        ];
    }

    /* -------------------------------- Daftar ------------------------------- */

    public function menungguList()
    {
        return $this->query()
            ->where('status', LoanStatus::Diajukan)
            ->with(['laboratory:id,name', 'items.asset:id,code,name'])
            ->orderBy('start_at')
            ->limit(10)
            ->get();
    }

    public function siapAmbilList()
    {
        return $this->query()
            ->where('status', LoanStatus::Disetujui)
            ->with(['laboratory:id,name', 'items.asset:id,code,name'])
            ->orderBy('start_at')
            ->limit(10)
            ->get();
    }

    public function terlambatList()
    {
        return $this->overdueQuery()
            ->with(['laboratory:id,name', 'items.asset:id,code,name'])
            ->withCount('reminders')
            ->orderBy('end_at')
            ->limit(15)
            ->get();
    }

    public function jatuhTempoList()
    {
        return $this->query()
            ->where('status', LoanStatus::Dipinjam)
            ->whereDate('end_at', today())
            ->where('end_at', '>=', now())
            ->with(['laboratory:id,name', 'items.asset:id,code,name'])
            ->orderBy('end_at')
            ->limit(10)
            ->get();
    }

    /* ------------------------------ Pembantu ------------------------------ */

    /** Scope visibilitas pada model Loan tetap berlaku, lalu disaring per lab */
    protected function query(): Builder
    {
        $ids = $this->labIds();

        return Loan::query()
            ->when($ids !== null, fn (Builder $q) => $q->whereIn('laboratory_id', $ids));
    }

    protected function overdueQuery(): Builder
    {
        return $this->query()
            ->whereIn('status', [
                LoanStatus::Dipinjam->value,
                LoanStatus::Terlambat->value,
            ])
            ->where('end_at', '<', now());
    }

    /** Aset aktif yang ruangnya terhubung ke lab */
    protected function assetQuery(): Builder
    {
        return Asset::query()
            ->allUnits()
            ->active()
            ->whereHas('room', fn (Builder $q) => $this->saringLab($q));
    }

    /** Barang & alat massal milik lab */
    protected function consumableQuery(): Builder
    {
        return $this->saringLab(Consumable::query()->active());
    }

    /** Laporan kerusakan atas aset di ruang lab */
    protected function damageQuery(): Builder
    {
        return DamageReport::query()
            ->whereHas('asset', fn (Builder $a) => $a
                ->allUnits()
                ->whereHas('room', fn (Builder $q) => $this->saringLab($q)));
    }

    /** Dipanggil saat tombol WA di beranda diklik */
    public function catatPengingat(int $loanId): void
    {
        $loan = Loan::find($loanId);

        if (! $loan) {
            return;
        }

        ReminderService::log($loan, ReminderService::compose($loan));

        Notification::make()
            ->success()
            ->title('Pengingat dicatat')
            ->send();
    }
}
