<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrderPartialWithdrawalStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'parent_order_item_id' => ['nullable', 'integer', 'exists:order_items,id'],
            'requested_units' => ['required', 'integer', 'min:1'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'flavor_ids' => ['nullable', 'array'],
            'flavor_ids.*' => ['integer', 'exists:flavors,id'],
            'scheduled_at' => ['required', 'date'],
            'allow_schedule_exception' => ['nullable', 'boolean'],
            'allow_preparation_capacity_overflow' => ['nullable', 'boolean'],
            'generate_child_order' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('generate_child_order')) {
            $this->merge(['generate_child_order' => true]);
        }

        if (! $this->has('allow_schedule_exception')) {
            $this->merge(['allow_schedule_exception' => false]);
        }

        if (! $this->has('allow_preparation_capacity_overflow')) {
            $this->merge(['allow_preparation_capacity_overflow' => false]);
        }
    }
}
