<?php

namespace App\Modules\Organization\Http\Requests;

use App\Modules\Organization\Settings\OrganizationSettingKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body: { "settings": { "<setting key>": <value>, ... } }
 */
class UpdateOrganizationSettingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = ['settings' => ['required', 'array', 'min:1']];

        foreach (OrganizationSettingKey::cases() as $key) {
            // Setting keys contain dots; escape them so they are not read as nesting.
            $rules['settings.'.str_replace('.', '\.', $key->value)] = ['sometimes', 'required', ...$key->rules()];
        }

        return $rules;
    }

    /**
     * Unknown keys are rejected rather than silently ignored. (The array:keys
     * rule cannot be used: the validator escapes dots inside data keys.)
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $settings = $this->input('settings');
            if (! is_array($settings)) {
                return;
            }

            $known = array_column(OrganizationSettingKey::cases(), 'value');
            foreach (array_keys($settings) as $key) {
                if (! in_array($key, $known, true)) {
                    $validator->errors()->add('settings', "Unknown setting '{$key}'.");
                }
            }

            // Decision B2 (docs/STAGE2_INVENTORY.md): the inventory engine refuses
            // negative stock. Accepting "true" here would be silently ignored.
            $negative = $settings[OrganizationSettingKey::AllowNegativeStock->value] ?? null;
            if ($negative !== null && filter_var($negative, FILTER_VALIDATE_BOOLEAN)) {
                $validator->errors()->add(
                    'settings.'.OrganizationSettingKey::AllowNegativeStock->value,
                    'Negative stock is not supported: stock postings never take a balance below zero.',
                );
            }
        }];
    }
}
