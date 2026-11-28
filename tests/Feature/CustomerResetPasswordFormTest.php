<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** El enlace "Crea tu contraseña" del correo de cuenta debe llevar el token real (no el idioma) al formulario. */
class CustomerResetPasswordFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_formulario_recibe_el_token_y_no_el_locale(): void
    {
        $customer = Customer::create(['name' => 'Ana Gómez', 'email' => 'ana@example.com', 'password' => 'secreto-azar-123']);
        $token = Password::broker('customers')->createToken($customer);

        $html = $this->get("/en/recuperar/{$token}?email=".urlencode($customer->email))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('name="token" value="'.$token.'"', $html);
        $this->assertStringNotContainsString('name="token" value="en"', $html);
    }
}
