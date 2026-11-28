<?php

namespace App\Mail;

use App\Models\Customer;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Password;

/**
 * Correo de cuenta del invitado. YA NO lleva la contraseña en claro (27-nov-2026):
 * trae un enlace "Crea tu contraseña" (token del broker de customers, caduca) y
 * el enlace de seguimiento de la compra.
 */
class AccountCredentials extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * NOTA: el parámetro de idioma se llama $mailLocale (no $locale) porque
     * Illuminate\Mail\Mailable ya define $locale y no se puede redeclarar readonly.
     *
     * @param Customer    $customer     Cuenta de invitado recién creada
     * @param string      $mailLocale   es | en | pt
     * @param string|null $trackingUrl  Enlace de seguimiento de la compra (opcional)
     */
    public function __construct(
        public readonly Customer $customer,
        public readonly string $mailLocale,
        public readonly ?string $trackingUrl = null
    ) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->mailLocale) {
            'en'    => 'Your Lima View Tours account',
            'pt'    => 'Sua conta na Lima View Tours',
            default => 'Tu cuenta en Lima View Tours',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $locale = in_array($this->mailLocale, ['es', 'en', 'pt'], true) ? $this->mailLocale : 'es';

        // Token de restablecimiento (se guarda hasheado en customer_password_reset_tokens).
        $token = Password::broker('customers')->createToken($this->customer);
        $setPasswordUrl = route('customer.password.reset', [
            'locale' => $locale,
            'token'  => $token,
            'email'  => $this->customer->email,
        ]);

        return new Content(
            view: 'emails.account-credentials',
            with: [
                'customer'       => $this->customer,
                'locale'         => $locale,
                'setPasswordUrl' => $setPasswordUrl,
                'expireMinutes'  => (int) config('auth.passwords.customers.expire', 60),
                'trackingUrl'    => $this->trackingUrl,
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
