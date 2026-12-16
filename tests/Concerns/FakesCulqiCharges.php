<?php

namespace Tests\Concerns;

use App\Models\Booking;
use App\Models\PaymentLink;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * GET /v2/charges/{id} de Culqi: el webhook confirma ahí cada cargo antes de actuar. Sin monto
 * explícito responde el que corresponde a la reserva o al link de ese cargo.
 */
trait FakesCulqiCharges
{
    protected function fakeCulqiLookup(array $overrides = []): void
    {
        // Sin los Http::fake() anteriores del test: gana siempre el primero que coincide.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['api.culqi.com/v2/charges/*' => function (Request $r) use ($overrides) {
            $id = basename(parse_url($r->url(), PHP_URL_PATH));

            return Http::response($this->culqiCharge($id, array_merge(['amount' => $this->expectedCents($id)], $overrides)), 200);
        }]);
    }

    protected function culqiCharge(string $id, array $overrides = []): array
    {
        return array_merge([
            'object' => 'charge',
            'id' => $id,
            'creation_date' => now()->getTimestamp() * 1000,
            'amount' => 15000,
            'amount_refunded' => 0,
            'currency_code' => 'USD',
            'email' => 'juan@example.com',
            'outcome' => ['type' => 'venta_exitosa'],
            'metadata' => [],
        ], $overrides);
    }

    private function expectedCents(string $id): int
    {
        if ($link = PaymentLink::where('culqi_charge_id', $id)->first()) {
            return (int) round($link->amount * 100);
        }

        return (int) round(100 * Booking::where('payment_reference', $id)->get()
            ->sum(fn (Booking $b) => (float) $b->amount_paid ?: (float) $b->total_price - (float) $b->balance_due));
    }
}
