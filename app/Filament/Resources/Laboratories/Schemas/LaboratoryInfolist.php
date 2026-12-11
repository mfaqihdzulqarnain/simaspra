<?php

namespace App\Filament\Resources\Laboratories\Schemas;

use App\Models\Laboratory;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LaboratoryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Laboratorium')
                ->icon('heroicon-o-beaker')
                ->columns(2)
                ->schema([
                    TextEntry::make('name')
                        ->label('Nama Laboratorium')
                        ->weight('semibold'),

                    TextEntry::make('code')
                        ->label('Kode'),

                    TextEntry::make('unit.name')
                        ->label('Unit / Prodi')
                        ->placeholder('—'),

                    TextEntry::make('head.name')
                        ->label('Penanggung Jawab (Kepala Lab)')
                        ->placeholder('Belum ditetapkan'),

                    TextEntry::make('staff.name')
                        ->label('Laboran Bertugas')
                        ->badge()
                        ->placeholder('Belum ditugaskan')
                        ->columnSpanFull(),
                ]),

            Section::make('Jam & Aturan Peminjaman')
                ->icon('heroicon-o-clock')
                ->columns(2)
                ->schema([
                    TextEntry::make('jam_operasional')
                        ->label('Jam Operasional')
                        ->state(fn (Laboratory $record) => static::jam($record)),

                    TextEntry::make('requires_approval')
                        ->label('Persetujuan')
                        ->formatStateUsing(fn ($state) => $state
                            ? 'Perlu persetujuan laboran'
                            : 'Langsung diproses tanpa persetujuan')
                        ->badge()
                        ->color(fn ($state) => $state ? 'warning' : 'success'),

                    TextEntry::make('student_max_hours')
                        ->label('Batas Pinjam Mahasiswa')
                        ->formatStateUsing(fn ($state) => static::durasi($state))
                        ->placeholder('Tidak dibatasi'),

                    TextEntry::make('lecturer_max_hours')
                        ->label('Batas Pinjam Dosen')
                        ->formatStateUsing(fn ($state) => static::durasi($state))
                        ->placeholder('Tidak dibatasi'),
                ]),

            Section::make('Tata Tertib')
                ->icon('heroicon-o-clipboard-document-list')
                ->schema([
                    TextEntry::make('rules')
                        ->hiddenLabel()
                        ->placeholder('Belum ada tata tertib.')
                        ->prose()
                        ->formatStateUsing(fn (?string $state) => $state ? nl2br(e($state)) : null)
                        ->html(),
                ]),
        ]);
    }

    protected static function jam(Laboratory $lab): string
    {
        if (blank($lab->opens_at) || blank($lab->closes_at)) {
            return 'Mengikuti jam kerja kampus';
        }

        return substr((string) $lab->opens_at, 0, 5).' – '.substr((string) $lab->closes_at, 0, 5).' WIB';
    }

    protected static function durasi(mixed $jam): ?string
    {
        $jam = (int) $jam;

        if ($jam <= 0) {
            return null;
        }

        if ($jam % 24 === 0) {
            return $jam.' jam ('.($jam / 24).' hari)';
        }

        return $jam.' jam';
    }
}
