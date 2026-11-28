<?php

namespace Tests\Feature;

use App\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Ver la página de seguimiento varias veces no debe agotar el límite de guardar el recojo (contadores independientes). */
class TrackingThrottleIndependentTest extends TestCase
{
    use RefreshDatabase;

    public function test_ver_la_pagina_no_consume_el_limite_del_recojo(): void
    {
        $b = Booking::factory()->paid()->create([
            'tracking_token' => Str::random(48),
            'customer_email' => 'maria.perez@gmail.com',
            'travel_date' => now()->addDays(10)->toDateString(),
            'pickup_point' => 'Recojo pendiente de coordinar',
        ]);
        $base = "/es/mi-reserva/{$b->tracking_token}";

        for ($i = 0; $i < 8; $i++) {
            $this->get($base)->assertOk();
        }

        $this->post("{$base}/recojo/{$b->reference}", ['pickup_point' => 'Hotel Tarde'])
            ->assertRedirect($base);

        $this->assertSame('Hotel Tarde', $b->fresh()->pickup_point);
    }
}
