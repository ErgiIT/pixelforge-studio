<?php

namespace App\Http\Requests;

use App\Actions\Credits\PurchaseCredits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BuyCreditsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dollars' => ['required', 'integer', Rule::in(PurchaseCredits::PACKAGES_IN_DOLLARS)],
        ];
    }
}
