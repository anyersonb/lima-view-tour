{{--
    Hora de salida de la ficha final (botones "9:00 a. m. · Mañana").
    Todo el dato sale de BookingCalendar::availability() (hora de Lima, calculado en servidor):
    el navegador solo compara strings 'Y-m-d' y no calcula fechas.
    Variables de la vista padre: $slotsAll (HH:MM), $slotLabels, $slotPart (closure).
    - 2 o más horarios: un botón por horario; si el día elegido es HOY, solo se habilitan los de today_slots.
    - 1 horario: se muestra fijo (no hay nada que elegir) y el store lo asigna solo.
    Estado en Alpine.store('booking'): slot, slotList(), slotEnabled(), ensureSlot().
    El campo que viaja al servidor es <input name="departure_slot"> de #form-reservar.
--}}
@if (! empty($slotsAll))
@php
    // Espacio no separable: "7:00 p. m." no se parte en dos líneas.
    $nb = fn (string $t) => str_replace(' ', "\u{00A0}", $t);
@endphp
<div data-slot-picker x-data x-effect="$store.booking.ensureSlot()">
    <div class="label" id="fi-slot-label">{{ __('ficha_final.book.time_label') }} <small>{{ __('ficha_final.book.time_tz') }}</small></div>
    @if (count($slotsAll) === 1)
        @php $only = $slotsAll[0]; @endphp
        <div class="time-list time-list--one" role="group" aria-labelledby="fi-slot-label">
            <div class="time time--fixed" aria-pressed="true">{{ $nb($slotLabels[$only] ?? $only) }} · {{ $slotPart($only) }}</div>
        </div>
    @else
        <div class="time-list" role="group" aria-labelledby="fi-slot-label">
            @foreach ($slotsAll as $s)
                <button type="button" class="time" data-booking-slot="{{ $s }}"
                        :aria-pressed="$store.booking.slot === '{{ $s }}' ? 'true' : 'false'"
                        :disabled="! $store.booking.slotEnabled('{{ $s }}')"
                        @click="$store.booking.slot = '{{ $s }}'">{{ $nb($slotLabels[$s] ?? $s) }} · {{ $slotPart($s) }}</button>
            @endforeach
        </div>
        <p class="booking-foot" id="slotStatus" role="status" x-show="$store.booking.noSlotsToday()" x-cloak>{{ __('ficha_final.book.no_slots') }}</p>
    @endif
    @error('departure_slot')
        <p class="fi-error" role="alert" data-date-server-error>{{ $message }}</p>
    @enderror
</div>
@endif
