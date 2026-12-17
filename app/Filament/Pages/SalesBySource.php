<?php

namespace App\Filament\Pages;

use App\Support\SaleSource;
use App\Support\SalesBySourceReport;
use Filament\Pages\Page;

class SalesBySource extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Marketing';

    protected static ?string $navigationLabel = 'Ventas por origen';

    protected static ?string $title = 'Ventas por origen';

    protected static ?string $slug = 'ventas-por-origen';

    protected static ?int $navigationSort = 8;

    protected static string $view = 'filament.pages.sales-by-source';

    /** Mes elegido ('YYYY-MM', hora de Lima). */
    public string $month = '';

    /** Sin la columna (código desplegado antes de la migración) la página no se ofrece. */
    public static function shouldRegisterNavigation(): bool
    {
        return SaleSource::hasColumn();
    }

    public static function canAccess(): bool
    {
        return auth()->check() && SaleSource::hasColumn();
    }

    public function mount(): void
    {
        $this->month = SalesBySourceReport::normalizeMonth(request()->query('mes'));
    }

    /** Un mes inventado a mano (petición manipulada) vuelve al mes actual. */
    public function updatedMonth(): void
    {
        $this->month = SalesBySourceReport::normalizeMonth($this->month);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $month = SalesBySourceReport::normalizeMonth($this->month);

        return [
            'months' => SalesBySourceReport::monthOptions(),
            'report' => SalesBySourceReport::forMonth($month),
            'selectedMonth' => $month,
            'rule' => SalesBySourceReport::RULE,
        ];
    }
}
