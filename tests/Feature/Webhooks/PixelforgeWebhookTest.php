<?php

use App\Actions\Generations\FailGenerationSubmission;
use App\Enums\CreditTransactionType;
use App\Enums\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Models\WebhookEvent;

const START_BALANCE = 1_000_000_000; // $1.00
const CHARGE = 211_350_000;          // docs usage example × 1.25

beforeEach(function () {
    $this->user = User::factory()->create(['balance_nano' => START_BALANCE]);
    $this->generation = Generation::factory()->submitted()->for($this->user)->create([
        'status' => GenerationStatus::Processing,
    ]);
});

describe('signature', function () {
    it('rejects a bad signature', function () {
        postWebhook(webhookEvent(succeededObject($this->generation)), secret: 'whsec_wrong')
            ->assertStatus(400);

        expect(WebhookEvent::count())->toBe(0);
    });

    it('rejects a stale timestamp', function () {
        postWebhook(webhookEvent(succeededObject($this->generation)), timestamp: time() - 301)
            ->assertStatus(400);
    });

    it('rejects a missing signature header', function () {
        $this->postJson('/webhooks/pixelforge', webhookEvent(succeededObject($this->generation)))
            ->assertStatus(400);
    });

    it('accepts a valid signature', function () {
        postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();
    });

    it('answers ping with 204', function () {
        postWebhook(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []])
            ->assertNoContent();
    });
});

it('charges a succeeded generation exactly once', function () {
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_cost_nano)->toBe(169_080_000)
        ->and($generation->charge_nano)->toBe(CHARGE)
        ->and($generation->completed_at->toIso8601ZuluString())->toBe('2026-12-13T10:00:20Z')
        ->and($this->user->fresh()->balance_nano)->toBe(START_BALANCE - CHARGE)
        ->and(CreditTransaction::sole()->amount_nano)->toBe(-CHARGE);
});

it('charges once when the same event is delivered twice', function () {
    $event = webhookEvent(succeededObject($this->generation));

    postWebhook($event)->assertNoContent();
    postWebhook($event)->assertNoContent();

    expect(WebhookEvent::count())->toBe(1)
        ->and(CreditTransaction::count())->toBe(1)
        ->and($this->user->fresh()->balance_nano)->toBe(START_BALANCE - CHARGE);
});

it('charges once when two different events both say succeeded', function () {
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();

    expect(WebhookEvent::count())->toBe(2)
        ->and(CreditTransaction::count())->toBe(1)
        ->and($this->user->fresh()->balance_nano)->toBe(START_BALANCE - CHARGE);
});

it('ignores a late processing event after succeeded', function () {
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();
    postWebhook(webhookEvent(pixelforgeObject($this->generation, ['status' => 'processing'])))->assertNoContent();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
});

it('matches by metadata when the webhook beats the POST response', function () {
    $unsent = Generation::factory()->for($this->user)->create(); // no provider_id yet

    $object = succeededObject($unsent, ['id' => 'gen_from_webhook']);
    postWebhook(webhookEvent($object))->assertNoContent();

    $unsent->refresh();
    expect($unsent->provider_id)->toBe('gen_from_webhook')
        ->and($unsent->status)->toBe(GenerationStatus::Succeeded)
        ->and($unsent->creditTransactions()->where('type', CreditTransactionType::Charge)->count())->toBe(1);
});

it('does not charge a failed generation and frees its reserved credit', function () {
    expect($this->user->fresh()->availableBalanceNano())->toBe(START_BALANCE - $this->generation->max_nano);

    postWebhook(webhookEvent(pixelforgeObject($this->generation, [
        'status' => 'failed',
        'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'],
        'completed_at' => '2026-12-13T10:00:20Z',
    ])))->assertNoContent();

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('generation_failed')
        ->and($generation->charge_nano)->toBe(0)
        ->and(CreditTransaction::count())->toBe(0)
        ->and($this->user->fresh()->availableBalanceNano())->toBe(START_BALANCE);
});

it('never turns a failed generation into a succeeded one', function () {
    postWebhook(webhookEvent(pixelforgeObject($this->generation, ['status' => 'failed'])))->assertNoContent();
    postWebhook(webhookEvent(succeededObject($this->generation)))->assertNoContent();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and(CreditTransaction::count())->toBe(0);
});

it('returns 204 and changes nothing for an unknown generation', function () {
    $stranger = Generation::factory()->make(['id' => 999, 'provider_id' => 'gen_other_env']);

    postWebhook(webhookEvent(succeededObject($stranger)))->assertNoContent();

    expect(CreditTransaction::count())->toBe(0)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Processing);
});

it('rolls the event back when applying it fails, so the retry is processed', function () {
    $broken = webhookEvent(succeededObject($this->generation, ['usage' => null]));

    postWebhook($broken)->assertServerError();
    expect(WebhookEvent::count())->toBe(0);

    // Pixelforge retries the same event id, this time readable.
    $fixed = $broken;
    $fixed['data']['object'] = succeededObject($this->generation);
    postWebhook($fixed)->assertNoContent();

    expect(CreditTransaction::count())->toBe(1);
});

it('still charges a submit_failed generation that turns out to have succeeded, even into a negative balance', function () {
    // We told the user it failed and released its hold; they spent that credit elsewhere.
    $this->generation->update([
        'provider_id' => null,
        'status' => GenerationStatus::Failed,
        'error_code' => FailGenerationSubmission::ERROR_CODE,
        'charge_nano' => 0,
    ]);
    $this->user->forceFill(['balance_nano' => 100_000_000])->save(); // $0.10 left

    postWebhook(webhookEvent(succeededObject($this->generation, ['id' => 'gen_late'])))->assertNoContent();

    // Pixelforge bills us and the user has the image, so the debt is real: charge the full cost.
    $user = $this->user->fresh();
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($user->balance_nano)->toBe(100_000_000 - 211_350_000)
        ->and($user->availableBalanceNano())->toBeLessThan(0); // so the next generation is refused until they top up
});
