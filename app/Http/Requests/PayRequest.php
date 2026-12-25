<?php

namespace App\Http\Requests;

use App\Services\ShiftService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Shape and limits of a payment; amounts are recomputed by BillMath, request totals are never read. */
class PayRequest extends FormRequest
{
    public function rules(): array
    {
        $discount = fn (string $p) => [
            "{$p}type" => ['nullable', Rule::in(['percent', 'amount'])],
            "{$p}value" => ['required_with:'.rtrim($p, '.'), 'integer', 'min:0', 'max:'.ShiftService::MAX_CASH],
        ];

        return [
            'idempotency_key' => ['required', 'uuid'],
            'line_ids' => ['required', 'array', 'min:1', 'max:100'],
            'line_ids.*' => ['integer', 'distinct'],
            'line_discounts' => ['present', 'array', 'max:100'],
            'line_discounts.*.line_id' => ['required', 'integer', 'distinct', Rule::in($this->input('line_ids', []))],
            ...$discount('line_discounts.*.'),
            'bill_discount' => ['nullable', 'array'],
            ...$discount('bill_discount.'),
            'method' => ['nullable', Rule::in(['cash', 'qris'])],
            'received' => ['required_unless:method,qris', 'nullable', 'integer', 'min:0', 'max:'.ShiftService::MAX_CASH],
            'split' => ['nullable', 'array'], // pay as one guest of a split bill
            'split.parts' => ['required_with:split', 'integer', 'min:2', 'max:10'],
            'split.guest' => ['required_with:split', 'integer', 'min:1', 'max:10'],
            'split.name' => ['nullable', 'string', 'max:40'],
            'split.units' => ['sometimes', 'array', 'max:100'], // line id → how many of its units this guest pays; a line left out goes whole
            'split.units.*' => ['integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'line_ids.*' => 'Item :position: reload the bill and try again.',
            'line_discounts.*.line_id' => 'Discount :position: reload the bill and try again.',
            'line_discounts.*.type' => 'Discount :position: pick percent or an amount.',
            'line_discounts.*.value' => 'Discount :position: enter a whole number, 0 or more.',
            'split.units.*' => 'Split item :position: enter a whole number of 1 or more.',
        ];
    }

    /** Percent ≤ 100 and a type for any non-zero value; "≤ the amount" needs the lines, so PaymentService checks it. */
    public function after(): array
    {
        return [function (Validator $v) {
            $all = [...array_map(fn ($d, $i) => ["line_discounts.{$i}", $d], (array) $this->input('line_discounts', []), array_keys((array) $this->input('line_discounts', []))), ['bill_discount', $this->input('bill_discount')]];
            foreach ($all as [$field, $d]) {
                $value = is_array($d) ? (int) ($d['value'] ?? 0) : 0;
                if ($value > 0 && ($d['type'] ?? null) === null) {
                    $v->errors()->add("{$field}.type", 'Type 10% or an amount like 7.000');
                } elseif (($d['type'] ?? null) === 'percent' && $value > 100) {
                    $v->errors()->add("{$field}.value", 'A discount cannot be more than 100%');
                }
            }
        }];
    }

    /** @return array{guest: int, parts: int, units: array<int, int>, name: ?string}|null */
    public function split(): ?array
    {
        $s = $this->validated('split');

        return $s ? ['guest' => (int) $s['guest'], 'parts' => (int) $s['parts'], 'units' => array_map('intval', $s['units'] ?? []), 'name' => $s['name'] ?? null] : null;
    }

    /** @return array<int, array{type: ?string, value: int}> keyed by line id */
    public function lineDiscounts(): array
    {
        return collect($this->validated('line_discounts'))->mapWithKeys(fn ($d) => [(int) $d['line_id'] => ['type' => $d['type'] ?? null, 'value' => (int) $d['value']]])->all();
    }

    /** @return array{type: ?string, value: int}|null */
    public function billDiscount(): ?array
    {
        $d = $this->validated('bill_discount');

        return $d ? ['type' => $d['type'] ?? null, 'value' => (int) $d['value']] : null;
    }
}
