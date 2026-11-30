<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `paid_at`: momento en que entró el PRIMER dinero de la reserva (adelanto o pago total).
     * Distinto de `created_at` (cuándo reservó) y de `balance_paid_at` (cuándo pagó el saldo).
     * Aditiva y nullable. El poblado en adelante lo hace Booking::booted() (evento saving).
     *
     * Backfill (solo filas con paid_at NULL, idempotente, sin tocar otras columnas):
     *  - paid/partial/refunded con link de cobro INICIAL pagado (purpose <> 'balance') -> menor paid_at de esos links
     *    (los links de SALDO nunca cuentan: su fecha es la del saldo, no la del primer dinero)
     *  - paid/partial/refunded sin ese link  -> created_at (en la web full/deposit se crean al cobrar)
     *  - pending/failed                      -> NULL
     */
    public function up(): void
    {
        if (! Schema::hasColumn('bookings', 'paid_at')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable()->index();
            });
        }

        // 1) Con link de pago pagado: la fecha más antigua.
        $viaLink = 0;
        if (Schema::hasTable('payment_links') && Schema::hasColumn('payment_links', 'booking_id')) {
            $notBalance = Schema::hasColumn('payment_links', 'purpose') ? " AND {ALIAS}.purpose <> 'balance'" : '';
            $viaLink = DB::update(
                "UPDATE bookings
                 SET paid_at = (SELECT MIN(pl.paid_at) FROM payment_links pl
                                WHERE pl.booking_id = bookings.id AND pl.paid_at IS NOT NULL".str_replace('{ALIAS}', 'pl', $notBalance).")
                 WHERE paid_at IS NULL AND payment_status IN ('paid', 'partial', 'refunded')
                   AND EXISTS (SELECT 1 FROM payment_links pl2
                               WHERE pl2.booking_id = bookings.id AND pl2.paid_at IS NOT NULL".str_replace('{ALIAS}', 'pl2', $notBalance).")"
            );
        }

        // 2) El resto de pagadas/adelanto: created_at.
        $viaCreated = DB::update(
            "UPDATE bookings SET paid_at = created_at
             WHERE paid_at IS NULL AND payment_status IN ('paid', 'partial', 'refunded') AND created_at IS NOT NULL"
        );

        Log::info('bookings.paid_at.backfill', ['via_payment_link' => $viaLink, 'via_created_at' => $viaCreated]);
        if (! app()->runningUnitTests()) echo "  backfill paid_at: via payment_link={$viaLink}, via created_at={$viaCreated}\n";
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'paid_at')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropIndex(['paid_at']);
                $table->dropColumn('paid_at');
            });
        }
    }
};
