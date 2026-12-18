<?php

namespace App\Modules\Pricing\Http\Requests;

use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SetProductPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $product = $this->route('product');
        if ($product instanceof Product) {
            Gate::authorize('updatePrices', $product);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $types = array_map(fn (PriceType $type) => $type->value, PriceType::cases());
        $rules = [
            /** New prices by type (decimal strings); at least one. */
            'prices' => ['required', 'array:'.implode(',', $types), 'min:1'],
            /** YYYY-MM-DD; defaults to today. Future dates schedule the price. */
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];

        foreach ($types as $type) {
            $rules["prices.{$type}"] = ['sometimes', 'required', 'string', 'regex:'.Amounts::REGEX];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prices.*.regex' => Amounts::MESSAGE,
            'prices.array' => 'Unknown price type. Use wholesale_credit, wholesale_cash or retail_cash.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function prices(): array
    {
        /** @var array<string, string> $prices */
        $prices = $this->validated('prices');

        return $prices;
    }
}
