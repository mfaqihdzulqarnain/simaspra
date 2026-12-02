<?php

namespace App\Filament\Widgets;

use App\Services\StatsService;
use Filament\Widgets\ChartWidget;

/** Baris kedua kanan, pie (bukan donat) */
class ConditionChart extends ChartWidget
{
    protected ?string $heading = 'Komposisi Kondisi Aset';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 1;

    protected ?string $pollingInterval = null;

    protected function getMaxHeight(): ?string
    {
        return '260px';
    }

    protected function getData(): array
    {
        $rows = StatsService::conditionBreakdown();

        return [
            'datasets' => [[
                'data' => array_column($rows, 'value'),
                'backgroundColor' => array_column($rows, 'color'),
                'borderColor' => '#ffffff',
                'borderWidth' => 2,
            ]],
            'labels' => array_column($rows, 'label'),
        ];
    }

    protected function getType(): string
    {
        return 'pie';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['position' => 'right']],
            'scales' => [
                'x' => ['display' => false],
                'y' => ['display' => false],
            ],
            'maintainAspectRatio' => false,
        ];
    }
}
