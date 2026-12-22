<?php

namespace App\Support;

use App\Models\Booking;
use Illuminate\Support\Carbon;

/**
 * Resumen mensual de ventas por origen (panel > Reservas > Ventas por origen).
 *
 * Regla (la misma frase se muestra en pantalla, ver RULE): cuentan las reservas con pago total o con
 * adelanto, no canceladas ni reembolsadas. El mes se toma de la fecha del primer pago (paid_at) y, si
 * falta, de la fecha de la reserva (created_at), en hora de Lima.
 */
final class SalesBySourceReport
{
    /** Prefijo de los cargos reales de Culqi (las pruebas usan chr_test_). */
    public const LIVE_PREFIX = 'chr_live_';

    public const RULE = 'Solo cuentan las ventas con un cobro confirmado por Culqi (pago total o adelanto); no cuentan las pruebas, las marcadas como pagadas a mano, las canceladas ni las reembolsadas. El mes es el de la fecha de pago (si falta, la de la reserva), en hora de Lima.';

    /** Mes actual en hora de Lima ('YYYY-MM'). */
    public static function currentMonth(): string
    {
        return Carbon::now(BookingCalendar::timezone())->format('Y-m');
    }

    /** Normaliza lo que llegue del selector: un 'YYYY-MM' válido o el mes actual. */
    public static function normalizeMonth(?string $month): string
    {
        $month = trim((string) $month);

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) !== 1 || (int) $m[1] < 2020 || (int) $m[1] > 2100) {
            return self::currentMonth();
        }

        return $month;
    }

    /** @return array<string, string> 'YYYY-MM' => 'diciembre 2026' (del más reciente al más antiguo) */
    public static function monthOptions(int $months = 24): array
    {
        $options = [];
        $cursor = Carbon::now(BookingCalendar::timezone())->startOfMonth();

        for ($i = 0; $i < $months; $i++) {
            $options[$cursor->format('Y-m')] = ucfirst($cursor->copy()->locale('es')->translatedFormat('F Y'));
            $cursor = $cursor->copy()->subMonth();
        }

        return $options;
    }

    /**
     * @return array{rows: list<array{source: ?string, label: string, sales: int, sold: float, collected: float}>, totals: array{sales: int, sold: float, collected: float}}
     */
    public static function forMonth(?string $month): array
    {
        $month = self::normalizeMonth($month);
        $tz = BookingCalendar::timezone();
        $start = Carbon::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', $tz)->startOfMonth()->utc();
        $end = $start->copy()->setTimezone($tz)->endOfMonth()->utc();

        // La BD guarda las fechas en UTC: los límites del mes de Lima se convierten antes de comparar.
        $query = Booking::query()
            ->whereIn('payment_status', ['paid', 'partial'])
            ->where('status', '!=', 'cancelled');

        if (Booking::hasPaidAtColumn()) {
            $query->where(fn ($q) => $q
                ->whereBetween('paid_at', [$start, $end])
                ->orWhere(fn ($q2) => $q2->whereNull('paid_at')->whereBetween('created_at', [$start, $end])));
        } else {
            $query->whereBetween('created_at', [$start, $end]);
        }

        // Venta REAL = cobro confirmado por Culqi en producción (id de cargo chr_live_…) en la reserva o en
        // su link de pago pagado (21-dic-2026: las pruebas y lo marcado a mano inflaban el resumen).
        // Lo que no cumple se cuenta aparte ("sin cobro de Culqi") para que no desaparezca sin aviso.
        $unverified = (clone $query)->where(fn ($q) => self::whereNotVerified($q))
            ->selectRaw('COUNT(*) as sales, COALESCE(SUM(total_price), 0) as sold')
            ->first();
        $query->where(fn ($q) => self::whereVerified($q));

        $hasSource = SaleSource::hasColumn();

        $found = $query
            ->selectRaw(($hasSource ? 'sale_source' : 'NULL').' as src, COUNT(*) as sales, COALESCE(SUM(total_price), 0) as sold, COALESCE(SUM(amount_paid), 0) as collected')
            ->groupBy('src')
            ->get();

        $byKey = [];
        foreach ($found as $row) {
            // Un valor desconocido (no debería existir) cae en "Sin registrar".
            $key = in_array($row->src, SaleSource::values(), true) ? $row->src : '';
            $byKey[$key] ??= ['sales' => 0, 'sold' => 0.0, 'collected' => 0.0];
            $byKey[$key]['sales'] += (int) $row->sales;
            $byKey[$key]['sold'] += (float) $row->sold;
            $byKey[$key]['collected'] += (float) $row->collected;
        }

        $rows = [];
        $totals = ['sales' => 0, 'sold' => 0.0, 'collected' => 0.0];

        foreach ([...SaleSource::values(), ''] as $key) {
            $d = $byKey[$key] ?? ['sales' => 0, 'sold' => 0.0, 'collected' => 0.0];
            $rows[] = [
                'source' => $key === '' ? null : $key,
                'label' => SaleSource::label($key === '' ? null : $key),
                'sales' => $d['sales'],
                'sold' => round($d['sold'], 2),
                'collected' => round($d['collected'], 2),
            ];
            $totals['sales'] += $d['sales'];
            $totals['sold'] += $d['sold'];
            $totals['collected'] += $d['collected'];
        }

        $totals['sold'] = round($totals['sold'], 2);
        $totals['collected'] = round($totals['collected'], 2);

        return ['rows' => $rows, 'totals' => $totals, 'unverified' => [
            'sales' => (int) ($unverified->sales ?? 0),
            'sold' => round((float) ($unverified->sold ?? 0), 2),
        ]];
    }

    /** Cargo de Culqi en producción en la reserva o en un link de pago suyo ya pagado. */
    private static function whereVerified($q): void
    {
        $q->where('payment_reference', 'like', self::LIVE_PREFIX.'%')
            ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('payment_links')
                ->whereColumn('payment_links.booking_id', 'bookings.id')
                ->where('payment_links.status', 'paid')
                ->where('payment_links.culqi_charge_id', 'like', self::LIVE_PREFIX.'%'));
    }

    private static function whereNotVerified($q): void
    {
        $q->where(fn ($q2) => $q2->whereNull('payment_reference')->orWhere('payment_reference', 'not like', self::LIVE_PREFIX.'%'))
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('payment_links')
                ->whereColumn('payment_links.booking_id', 'bookings.id')
                ->where('payment_links.status', 'paid')
                ->where('payment_links.culqi_charge_id', 'like', self::LIVE_PREFIX.'%'));
    }
}
