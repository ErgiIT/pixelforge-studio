<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake(['*/usage*' => Http::response(['object' => 'usage', 'data' => []])]);
    // The old email allow-list. It must grant nothing now, so an address an operator
    // never registered can't be claimed by whoever signs up with it first.
    config(['billing.admin_emails' => ['ops@example.com']]);
});

it('does not make someone admin because they registered with an operator email', function () {
    $this->post('/register', [
        'name' => 'Attacker',
        'email' => 'ops@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'is_admin' => true,
    ]);

    $this->assertAuthenticated();
    $this->get('/admin/report')->assertForbidden();
    expect(User::firstWhere('email', 'ops@example.com')->is_admin)->toBeFalse();
});

it('does not make someone admin because they changed their email to an operator email', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', ['name' => 'X', 'email' => 'ops@example.com', 'is_admin' => true]);

    expect($user->refresh()->email)->toBe('ops@example.com')
        ->and($user->is_admin)->toBeFalse();
    $this->actingAs($user)->get('/admin/report')->assertForbidden();
});

it('grants and revokes admin only through the artisan command', function () {
    $user = User::factory()->create(['email' => 'Boss@Example.com']);

    $this->artisan('users:make-admin', ['email' => 'boss@example.com'])->assertSuccessful();
    expect($user->refresh()->is_admin)->toBeTrue();
    $this->actingAs($user)->get('/admin/report')->assertOk();

    $this->artisan('users:make-admin', ['email' => 'boss@example.com', '--revoke' => true])->assertSuccessful();
    expect($user->refresh()->is_admin)->toBeFalse();
});

it('fails for an email with no account, so a typo cannot pre-approve a future signup', function () {
    $this->artisan('users:make-admin', ['email' => 'nobody@example.com'])->assertFailed();

    expect(User::count())->toBe(0);
});
