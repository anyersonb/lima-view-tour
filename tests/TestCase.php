<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // La web solo ofrece pago al 100 % (config booking.only_full_payment, 25-nov-2026). Los tests del
        // backend de adelanto / "pagar después" / saldos lo apagan; CheckoutFinalTest lo vuelve a encender.
        config(['booking.only_full_payment' => false]);
    }
}
