<?php

namespace App\Http\Requests\ShopifyApp;

/**
 * Per-step save of a draft funnel (ADR 0030): shape rules only, every section optional.
 * Sections that are absent are left untouched; business rules run at Save and Activate.
 * Auth: Shopify session token middleware.
 */
class FunnelDraftRequest extends FunnelRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('name')) {
            $merge['name'] = trim((string) $this->input('name'));
        }
        if ($this->has('items')) {
            $merge['items'] = array_values((array) $this->input('items'));
        }
        if ($this->has('translations')) {
            // Texts are rendered on the storefront: keep them plain.
            $merge['translations'] = collect((array) $this->input('translations'))
                ->map(fn ($v) => is_string($v) ? trim(strip_tags($v)) : $v)
                ->all();
        }
        if ($this->has('design')) {
            $design = (array) $this->input('design');
            if (isset($design['custom_css']) && is_string($design['custom_css'])) {
                // CSS only: no markup, no closing of the style element.
                $design['custom_css'] = str_ireplace(['</style', '<', '>'], '', $design['custom_css']);
            }
            $merge['design'] = $design;
        }

        $this->merge($merge);
    }

    public function rules(): array
    {
        $rules = parent::rules();

        // Drafts are always inactive, and nothing has to be complete yet.
        unset($rules['status']);

        $rules['name'] = ['nullable', 'string', 'max:255'];
        $rules['items'] = ['sometimes', 'array', 'max:'.config('bundles.funnel.max_items')];
        $rules['trigger'] = ['sometimes', 'array'];
        $rules['draft_step'] = ['nullable', 'integer', 'between:1,3'];

        return $rules;
    }

    public function messages(): array
    {
        return ['design.*.regex' => 'Colours must be hex values like #197cff.'];
    }
}
