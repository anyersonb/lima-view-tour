<x-filament-panels::page>

    <x-filament::section>
        <x-slot name="heading">Ventas del mes según de dónde llegó el cliente</x-slot>
        <x-slot name="description">{{ $rule }}</x-slot>

        <div class="mb-4 max-w-xs">
            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300" for="sales-month">Mes</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="sales-month" wire:model.live="month">
                    @foreach ($months as $value => $label)
                        <option value="{{ $value }}" @selected($value === $selectedMonth)>{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <th class="px-3 py-2 font-semibold">Origen</th>
                        <th class="px-3 py-2 text-right font-semibold">Ventas</th>
                        <th class="px-3 py-2 text-right font-semibold">Total vendido</th>
                        <th class="px-3 py-2 text-right font-semibold">Total cobrado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['rows'] as $row)
                        <tr class="border-b border-gray-100 dark:border-white/5" data-source="{{ $row['source'] ?? 'none' }}">
                            <td class="px-3 py-2">{{ $row['label'] }}</td>
                            <td class="px-3 py-2 text-right">{{ $row['sales'] }}</td>
                            <td class="px-3 py-2 text-right">US$ {{ number_format($row['sold'], 2) }}</td>
                            <td class="px-3 py-2 text-right">US$ {{ number_format($row['collected'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold">
                        <td class="px-3 py-2">Total del mes</td>
                        <td class="px-3 py-2 text-right" data-total="sales">{{ $report['totals']['sales'] }}</td>
                        <td class="px-3 py-2 text-right" data-total="sold">US$ {{ number_format($report['totals']['sold'], 2) }}</td>
                        <td class="px-3 py-2 text-right" data-total="collected">US$ {{ number_format($report['totals']['collected'], 2) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if (($report['unverified']['sales'] ?? 0) > 0)
            <p class="mt-3 text-sm text-amber-700 dark:text-amber-400" data-unverified>No se cuentan {{ $report['unverified']['sales'] }} reserva(s) marcadas como pagadas sin un cobro de Culqi (pruebas, efectivo, transferencia o pagos marcados a mano), por US$ {{ number_format($report['unverified']['sold'], 2) }}.</p>
        @endif
        <p class="mt-3 text-xs text-gray-500">"Sin registrar" son las reservas antiguas y las creadas desde un link de pago suelto: no sabemos de dónde llegaron.</p>
    </x-filament::section>

</x-filament-panels::page>
