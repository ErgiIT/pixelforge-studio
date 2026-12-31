<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered()
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register()
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_one_network_can_only_create_five_accounts_an_hour()
    {
        $register = function (int $number) {
            $response = $this->post('/register', [
                'name' => 'Test User',
                'email' => "test{$number}@example.com",
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);
            auth()->logout();

            return $response;
        };

        foreach (range(1, 5) as $number) {
            $register($number)->assertSessionHasNoErrors();
        }

        $register(6)->assertSessionHasErrors('email');
        $this->assertDatabaseCount('users', 5);

        $this->travel(61)->minutes();
        $register(6)->assertSessionHasNoErrors();
    }
}
