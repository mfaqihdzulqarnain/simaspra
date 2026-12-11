<?php

namespace App\Filament\Resources\Laboratories;

use App\Filament\Resources\Laboratories\Pages\CreateLaboratory;
use App\Filament\Resources\Laboratories\Pages\EditLaboratory;
use App\Filament\Resources\Laboratories\Pages\ListLaboratories;
use App\Filament\Resources\Laboratories\Pages\ViewLaboratory;
use App\Filament\Resources\Laboratories\Schemas\LaboratoryInfolist;
use App\Filament\Resources\Laboratories\Schemas\LaboratoryForm;
use App\Filament\Resources\Laboratories\Tables\LaboratoriesTable;
use App\Models\Laboratory;
use App\Support\BatasUnit;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class LaboratoryResource extends Resource
{
    protected static ?string $model = Laboratory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = 'Data Master';

    protected static ?string $navigationLabel = 'Laboratorium';

    protected static ?string $modelLabel = 'Laboratorium';

    protected static ?string $pluralModelLabel = 'Laboratorium';

    protected static ?int $navigationSort = 35;

    protected static ?string $recordTitleAttribute = 'name';

    /** Mahasiswa: hanya lab aktif milik unit/prodinya */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (BatasUnit::berlaku($user)) {
            $query->where('is_active', true);
            BatasUnit::saringLab($query, $user);
        }

        return $query;
    }

    /**
     * Mahasiswa boleh membuka rincian lab yang tampil di daftarnya,
     * walau izin View:Laboratory belum dicentang. Lab lain tetap tertutup
     * karena halaman rincian mencari data lewat getEloquentQuery().
     */
    public static function canView(Model $record): bool
    {
        return parent::canView($record) || BatasUnit::berlaku(Auth::user());
    }

    public static function infolist(Schema $schema): Schema
    {
        return LaboratoryInfolist::configure($schema);
    }

    public static function form(Schema $schema): Schema
    {
        return LaboratoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LaboratoriesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLaboratories::route('/'),
            'create' => CreateLaboratory::route('/create'),
            'view' => ViewLaboratory::route('/{record}'),
            'edit' => EditLaboratory::route('/{record}/edit'),
        ];
    }
}
