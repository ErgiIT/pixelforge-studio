<?php

namespace App\Http\Controllers;

use App\Actions\Credits\PurchaseCredits;
use App\Http\Requests\BuyCreditsRequest;
use Illuminate\Http\RedirectResponse;

class CreditController extends Controller
{
    public function store(BuyCreditsRequest $request, PurchaseCredits $purchaseCredits): RedirectResponse
    {
        $purchaseCredits->execute($request->user(), (int) $request->validated('dollars'));

        return back();
    }
}
