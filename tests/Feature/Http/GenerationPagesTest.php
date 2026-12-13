<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    Http::fake(['*/pricing' => Http::response(pricingResponse())]);
    $this->user = User::factory()->create(['balance_nano' => 1_000_000_000]);
});

$validInput = fn (array $overrides = []): array => array_merge([
    'prompt' => 'A lighthouse at dusk',
    'size' => '1024x1024',
    'quality' => 'medium',
    'reference_images' => [],
], $overrides);

it('sends guests to the login page', function () {
    $this->get('/generate')->assertRedirect('/login');
    $this->get('/generations')->assertRedirect('/login');
});

describe('generate page', function () {
    it('gives the browser integer pricing and the available balance', function () {
        $this->actingAs($this->user)->get('/generate')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Create')
                ->where('estimator.nano_per_token.reasoning_tokens', '12500')
                ->where('estimator.nano_per_token.input_text_tokens', '5000')
                ->where('estimator.text_token_variance_percent', 15)
                ->where('estimator.markup_percent', 25)
                ->where('estimator.output.high.1536x1024', 6450)
                ->where('available.formatted', '$1.00')
                ->where('available.nano', '1000000000'));
    });

    it('still renders when Pixelforge prices are unavailable', function () {
        Http::fake(['*/pricing' => fn () => throw new ConnectionException('down')]);

        $this->actingAs($this->user)->get('/generate')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('estimator', null));
    });
});

describe('submitting', function () use ($validInput) {
    it('creates a queued generation and goes to History', function () use ($validInput) {
        $this->actingAs($this->user)
            ->post('/generations', $validInput(['reference_images' => ['https://example.com/a.png']]))
            ->assertRedirect('/generations');

        $generation = Generation::sole();
        expect($generation->status)->toBe(GenerationStatus::Queued)
            ->and($generation->reference_images)->toBe(['https://example.com/a.png']);
        Queue::assertPushed(SubmitGenerationJob::class);
    });

    it('returns 422 and creates nothing when the user cannot afford the maximum', function () use ($validInput) {
        $this->user->forceFill(['balance_nano' => 1_000])->save();

        $this->actingAs($this->user)
            ->postJson('/generations', $validInput())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['balance' => 'This could cost up to $0.0862875; you have $0.000001 available.']);

        expect(Generation::count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('validates the input like Pixelforge does', function (array $input, string $field) use ($validInput) {
        $this->actingAs($this->user)
            ->postJson('/generations', $validInput($input))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        expect(Generation::count())->toBe(0);
    })->with([
        'missing prompt' => [['prompt' => ''], 'prompt'],
        'prompt over 4000 characters' => [['prompt' => str_repeat('é', 4001)], 'prompt'],
        'unknown size' => [['size' => '512x512'], 'size'],
        'unknown quality' => [['quality' => 'ultra'], 'quality'],
        'five reference images' => [['reference_images' => array_fill(0, 5, 'https://example.com/a.png')], 'reference_images'],
        'non-http reference image' => [['reference_images' => ['ftp://example.com/a.png']], 'reference_images.0'],
    ]);

    it('accepts a 4000-character prompt counted in Unicode characters', function () use ($validInput) {
        $this->actingAs($this->user)
            ->postJson('/generations', $validInput(['prompt' => str_repeat('é', 4000), 'quality' => 'low']))
            ->assertRedirect('/generations');
    });
});

describe('history page', function () {
    it('lists only my generations, newest first, with estimated and actual cost', function () {
        $older = Generation::factory()->for($this->user)->create([
            'status' => GenerationStatus::Succeeded,
            'charge_nano' => 63_412_500,
        ]);
        $newer = Generation::factory()->for($this->user)->create();
        Generation::factory()->create(); // someone else's

        $this->actingAs($this->user)->get('/generations')
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Index')
                ->has('generations.data', 2)
                ->where('generations.data.0.id', $newer->id)
                ->where('generations.data.1.id', $older->id)
                ->where('generations.data.1.charged.formatted', '$0.0634125')
                ->where('generations.data.1.estimated.formatted', '$0.07')
                ->where('hasUnfinished', true));
    });

    it('hides expired image links', function () {
        Generation::factory()->for($this->user)->create([
            'status' => GenerationStatus::Succeeded,
            'image_url' => 'https://cdn.pixelforge.test/img.png',
            'image_url_expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->user)->get('/generations')
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.image_url', null)
                ->where('generations.data.0.image_expired', true)
                ->where('hasUnfinished', false));
    });

    it('explains failures in plain words', function () {
        Generation::factory()->for($this->user)->create([
            'status' => GenerationStatus::Failed,
            'error_code' => 'generation_failed',
            'error_message' => 'raw provider text',
            'charge_nano' => 0,
        ]);

        $this->actingAs($this->user)->get('/generations')
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.error', "Pixelforge couldn't create an image for this prompt."));
    });
});
