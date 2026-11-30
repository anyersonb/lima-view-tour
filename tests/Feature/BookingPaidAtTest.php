<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Services\BalancePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * bookings.paid_at = momento en que entró el PRIMER dinero. Se fija en Booking::booted()
 * (evento saving), nunca se sobrescribe y un reembolso no lo borra. Backfill de la migración.
 */
class BookingPaidAtTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make(array $o = []): Booking
    {
        $tour = Tour::factory()->create(['price' => 100.00, 'is_published' => true]);

        return Booking::factory()->create(array_merge(['tour_id' => $tour->id], $o));
    }

    public function test_full_payment_sets_paid_at_on_creation(): void
    {
        Carbon::setTestNow('2026-11-30 15:00:00');
        $b = $this->make(['payment_status' => 'paid', 'status' => 'confirmed']);

        $this->assertNotNull($b->fresh()->paid_at);
        $this->assertSame('2026-11-30 15:00:00', $b->fresh()->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_deposit_sets_paid_at_on_creation_and_balance_does_not_overwrite_it(): void
    {
        Carbon::setTestNow('2026-11-30 15:00:00');
        $b = $this->make([
            'payment_status' => 'partial', 'status' => 'confirmed', 'payment_plan' => 'deposit',
            'total_price' => 200, 'amount_paid' => 100, 'balance_due' => 100,
        ]);
        $this->assertSame('2026-11-30 15:00:00', $b->fresh()->paid_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->assertTrue(app(BalancePaymentService::class)->settle($b->fresh(), 'cash', 'REF-1', 100.0));

        $fresh = $b->fresh();
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertSame('2026-12-05 10:00:00', $fresh->balance_paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 15:00:00', $fresh->paid_at->format('Y-m-d H:i:s'), 'paid_at no se sobrescribe con el saldo');
    }

    public function test_later_booking_has_no_paid_at_until_marked_paid(): void
    {
        Carbon::setTestNow('2026-11-30 15:00:00');
        $b = $this->make(['payment_status' => 'pending', 'status' => 'pending']);
        $this->assertNull($b->fresh()->paid_at);

        // Editar otras cosas no lo fija.
        $b->update(['notes' => 'x']);
        $this->assertNull($b->fresh()->paid_at);

        // El operador (o un webhook) lo marca pagado horas después, por Eloquent.
        Carbon::setTestNow('2026-11-30 18:30:00');
        $b->fresh()->update(['payment_status' => 'paid', 'status' => 'confirmed']);

        $fresh = $b->fresh();
        $this->assertSame('2026-11-30 18:30:00', $fresh->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 15:00:00', $fresh->created_at->format('Y-m-d H:i:s'), 'created_at no cambia');
    }

    public function test_paid_at_is_never_overwritten_and_refund_keeps_it(): void
    {
        Carbon::setTestNow('2026-11-30 15:00:00');
        $b = $this->make(['payment_status' => 'paid', 'status' => 'confirmed']);

        Carbon::setTestNow('2026-12-01 09:00:00');
        $b->fresh()->update(['payment_status' => 'partial']);
        $b->fresh()->update(['payment_status' => 'paid']);
        $this->assertSame('2026-11-30 15:00:00', $b->fresh()->paid_at->format('Y-m-d H:i:s'));

        $b->fresh()->update(['payment_status' => 'refunded']);
        $this->assertSame('2026-11-30 15:00:00', $b->fresh()->paid_at->format('Y-m-d H:i:s'), 'el reembolso no borra paid_at');

        // Un valor explícito (p. ej. importación) tampoco se pisa.
        $c = $this->make(['payment_status' => 'paid', 'paid_at' => '2026-10-01 08:00:00']);
        $this->assertSame('2026-10-01 08:00:00', $c->fresh()->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_failed_status_does_not_set_paid_at(): void
    {
        $b = $this->make(['payment_status' => 'failed']);
        $this->assertNull($b->fresh()->paid_at);
    }

    public function test_paid_between_scope_uses_lima_day_boundaries(): void
    {
        // 2026-12-01 03:00 UTC = 30-nov 22:00 en Lima.
        $in = $this->make(['payment_status' => 'paid', 'paid_at' => '2026-12-01 03:00:00']);
        $out = $this->make(['payment_status' => 'paid', 'paid_at' => '2026-12-01 06:00:00']); // 1-dic 01:00 Lima

        $ids = Booking::query()->paidBetween('2026-11-30', '2026-11-30')->pluck('id')->all();

        $this->assertContains($in->id, $ids);
        $this->assertNotContains($out->id, $ids);
    }

    public function test_backfill_uses_oldest_paid_link_else_created_at_and_leaves_pending_null(): void
    {
        $viaLink = $this->make(['payment_status' => 'paid']);
        $viaCreated = $this->make(['payment_status' => 'partial']);
        $pending = $this->make(['payment_status' => 'pending']);
        $alreadySet = $this->make(['payment_status' => 'paid']);

        PaymentLink::factory()->create(['booking_id' => $viaLink->id, 'status' => 'paid', 'paid_at' => '2026-11-20 12:00:00']);
        PaymentLink::factory()->create(['booking_id' => $viaLink->id, 'status' => 'paid', 'paid_at' => '2026-11-18 09:00:00']);

        // Simula el estado previo a la migración: paid_at vacío (salvo el que ya tenía valor).
        DB::table('bookings')->update(['paid_at' => null, 'created_at' => '2026-11-10 10:00:00']);
        DB::table('bookings')->where('id', $alreadySet->id)->update(['paid_at' => '2026-11-15 00:00:00']);

        $migration = require database_path('migrations/2026_11_30_100000_add_paid_at_to_bookings_table.php');
        ob_start();
        $migration->up();
        ob_end_clean();

        $this->assertSame('2026-11-18 09:00:00', Booking::find($viaLink->id)->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-10 10:00:00', Booking::find($viaCreated->id)->paid_at->format('Y-m-d H:i:s'));
        $this->assertNull(Booking::find($pending->id)->paid_at);
        $this->assertSame('2026-11-15 00:00:00', Booking::find($alreadySet->id)->paid_at->format('Y-m-d H:i:s'), 'idempotente: no pisa');
    }

    public function test_migration_down_and_up_are_reversible(): void
    {
        $migration = require database_path('migrations/2026_11_30_100000_add_paid_at_to_bookings_table.php');

        $this->assertTrue(Schema::hasColumn('bookings', 'paid_at'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('bookings', 'paid_at'));
        ob_start();
        $migration->up();
        ob_end_clean();
        $this->assertTrue(Schema::hasColumn('bookings', 'paid_at'));
    }
}
