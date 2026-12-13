<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_sends_guests_to_the_login_page()
    {
        $this->get('/')->assertRedirect('/generate');
        $this->get('/generate')->assertRedirect(route('login'));
    }

    public function test_home_sends_logged_in_users_to_generate()
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirect('/generate');
    }
}
