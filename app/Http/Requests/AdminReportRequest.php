<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdminReportRequest extends FormRequest
{
    /** Pixelforge's /v1/usage refuses longer ranges. */
    public const MAX_DAYS = 92;

    public const DEFAULT_DAYS = 30;

    public function authorize(): bool
    {
        return true; // the route's can:view-admin-report middleware already checked
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->endDate()->lt($this->startDate())) {
                    $validator->errors()->add('end_date', 'The end date must be on or after the start date.');

                    return;
                }

                if ($this->startDate()->diffInDays($this->endDate()) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('start_date', 'Pick at most '.self::MAX_DAYS.' days.');
                }
            },
        ];
    }

    /** All dates are UTC days. Default: the last 30 days, today included. */
    public function endDate(): CarbonImmutable
    {
        $end = $this->input('end_date');

        return $end ? CarbonImmutable::createFromFormat('!Y-m-d', $end, 'UTC') : CarbonImmutable::now('UTC')->startOfDay();
    }

    public function startDate(): CarbonImmutable
    {
        $start = $this->input('start_date');

        return $start
            ? CarbonImmutable::createFromFormat('!Y-m-d', $start, 'UTC')
            : $this->endDate()->subDays(self::DEFAULT_DAYS - 1);
    }
}
