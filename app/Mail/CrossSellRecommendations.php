<?php

namespace App\Mail;

use App\Support\CrossSell;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * Venta cruzada: tours recomendados al día siguiente de reservar.
 *
 * @param Collection $bookings Reservas del cliente que originan el correo.
 * @param Collection $tours    Tours a recomendar (máx. CrossSell::MAX_TOURS).
 */
class CrossSellRecommendations extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Collection $bookings,
        public readonly Collection $tours,
    ) {}

    private function lang(): string
    {
        $l = $this->bookings->first()?->locale;

        return in_array($l, ['es', 'en', 'pt'], true) ? $l : 'es';
    }

    public function unsubscribeUrl(): string
    {
        return URL::signedRoute('cross-sell.unsubscribe', [
            'locale' => $this->lang(),
            'booking' => $this->bookings->first()->id,
        ]);
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->lang()) {
            'en' => 'More experiences for your trip to Peru (Lima View Tours)',
            'pt' => 'Mais experiências para a sua viagem ao Peru (Lima View Tours)',
            default => 'Más experiencias para tu viaje por Perú (Lima View Tours)',
        };

        return new Envelope(subject: $subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl().'>']);
    }

    public function content(): Content
    {
        $locale = $this->lang();

        return new Content(
            view: 'emails.bookings.cross-sell',
            with: [
                'bookings' => $this->bookings,
                'tours' => $this->tours,
                'locale' => $locale,
                'tourUrl' => fn ($tour) => CrossSell::tourUrl($tour, $locale),
                'unsubscribeUrl' => $this->unsubscribeUrl(),
            ]
        );
    }
}
