<?php

namespace App\Console;

use App\Support\BookingCalendar;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Recuperación de carritos abandonados (recordatorios 1h y 24h)
        $schedule->command('carts:send-recovery')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->runInBackground();

        // "Perdí mi enlace" del seguimiento (pentest 28-nov-2026, F4): el formulario encola en la
        // conexión `database`, cola `tracking`; aquí se vacía cada minuto. Prod no tiene worker
        // permanente: solo cron -> schedule:run. --stop-when-empty: termina en cuanto no hay trabajos.
        $schedule->command('queue:work database --queue=tracking --stop-when-empty --tries=1 --max-time=50')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->runInBackground();

        // Recordatorio de pago para reservas "pagar luego" (2 días antes del tour)
        $schedule->command('bookings:send-payment-reminders')
            ->dailyAt('13:00')
            ->timezone(BookingCalendar::timezone())
            ->withoutOverlapping()
            ->runInBackground();

        // Saldo de reservas con adelanto (50%): link de pago + recordatorio 3 días
        // antes del tour; el link vence 48 h antes de la salida. Marca como
        // 'expired' los links de saldo vencidos.
        $schedule->command('bookings:send-balance-reminders')
            ->dailyAt('13:30')
            ->timezone(BookingCalendar::timezone())
            ->withoutOverlapping()
            ->runInBackground();

        // Venta cruzada: correo con tours recomendados a quien reservó ayer (pagado o con adelanto).
        $schedule->command('bookings:send-cross-sell')
            ->dailyAt(config('crosssell.send_at', '13:00'))
            ->timezone(BookingCalendar::timezone())
            ->withoutOverlapping()
            ->runInBackground();

        // Cobros con tarjeta cuya respuesta se perdió: se buscan en Culqi y se resuelven. Sin casos
        // abiertos no hace ninguna llamada.
        $schedule->command('payments:reconcile-culqi')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->runInBackground();

        // Red de seguridad de medición: avisa si falta el ID de GA4/GTM (correo máx. 1 vez/24 h)
        $schedule->command('analytics:health')
            ->dailyAt('09:00')
            ->timezone(BookingCalendar::timezone());

        // Reservas de último momento (tour hoy/mañana): recordatorio ~2h tras
        // reservar, solo en horario razonable de Lima. Un solo recordatorio por
        // reserva (payment_reminder_sent_at), así que no choca con la tanda diaria.
        $schedule->command('bookings:send-payment-reminders --urgent')
            ->everyFifteenMinutes()
            ->between(
                config('cart.payment_reminder.urgent_window_start', '07:00'),
                config('cart.payment_reminder.urgent_window_end', '22:00')
            )
            ->timezone(BookingCalendar::timezone())
            ->withoutOverlapping()
            ->runInBackground();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
