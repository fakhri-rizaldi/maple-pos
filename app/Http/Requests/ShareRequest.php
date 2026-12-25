<?php

namespace App\Http\Requests;

use App\Services\ShiftService;
use Illuminate\Foundation\Http\FormRequest;

/** One equal share of a split bill: the amount is worked out by PaymentService, never read from the request. */
class ShareRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:40'],
            'parts' => ['required', 'integer', 'min:2', 'max:10'],
            'received' => ['required', 'integer', 'min:0', 'max:'.ShiftService::MAX_CASH],
        ];
    }
}
