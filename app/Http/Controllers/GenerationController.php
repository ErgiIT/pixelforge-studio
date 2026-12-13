<?php

namespace App\Http\Controllers;

use App\Actions\Credits\PurchaseCredits;
use App\Actions\Generations\CreateGeneration;
use App\Actions\Pricing\GetPricingTable;
use App\Data\EstimatorConfig;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Support\Nanodollars;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('generations/Index', [
            'generations' => fn () => GenerationResource::collection(
                $user->generations()->latest('id')->paginate(20),
            ),
            'hasUnfinished' => fn (): bool => $user->generations()
                ->whereIn('status', GenerationStatus::unfinished())
                ->exists(),
        ]);
    }

    public function create(Request $request, GetPricingTable $getPricingTable): Response
    {
        $user = $request->user();
        $available = $user->availableBalanceNano();

        try {
            $estimator = EstimatorConfig::fromPricing($getPricingTable->execute());
        } catch (ConnectionException|RequestException) {
            $estimator = null;
        }

        return Inertia::render('generations/Create', [
            'estimator' => $estimator,
            'balance' => Nanodollars::forDisplay($user->balance_nano),
            'available' => Nanodollars::forDisplay($available),
            'reserved' => Nanodollars::forDisplay($user->balance_nano - $available),
            'creditPackages' => PurchaseCredits::PACKAGES_IN_DOLLARS,
            'sizes' => array_column(GenerationSize::cases(), 'value'),
            'qualities' => array_column(GenerationQuality::cases(), 'value'),
            'maxPromptLength' => StoreGenerationRequest::MAX_PROMPT_LENGTH,
            'maxReferenceImages' => StoreGenerationRequest::MAX_REFERENCE_IMAGES,
        ]);
    }

    public function store(StoreGenerationRequest $request, CreateGeneration $createGeneration): RedirectResponse
    {
        try {
            $createGeneration->execute(
                $request->user(),
                $request->validated('prompt'),
                GenerationSize::from($request->validated('size')),
                GenerationQuality::from($request->validated('quality')),
                $request->referenceImages(),
            );
        } catch (ConnectionException|RequestException) {
            return back()->withErrors(['pricing' => "We couldn't load Pixelforge's prices. Please try again in a minute."]);
        }

        return to_route('generations.index');
    }
}
