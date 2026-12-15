<?php

namespace App\Traits;

use Illuminate\Http\Request;

trait MergesJsonLineItems
{
    /**
     * Collapse large nested item arrays into a single JSON field payload.
     */
    protected function mergeJsonLineItems(Request $request, string $field = 'items', string $jsonField = 'items_json'): void
    {
        $items = $request->input($field, []);
        if ($request->filled($jsonField)) {
            $decoded = json_decode($request->input($jsonField), true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $items = $decoded;
            }
        }

        $normalized = [];
        foreach ((array) $items as $item) {
            if (is_array($item)) {
                $normalized[] = $item;
            }
        }

        $request->merge([$field => $normalized]);
    }

    protected function largeLineItemThreshold(?string $configKey = null, int $default = 50): int
    {
        if ($configKey) {
            return (int) config($configKey, $default);
        }

        return $default;
    }

    protected function shouldProcessLineItemsAsync(int $count, ?string $configKey = null, int $default = 50): bool
    {
        return $count >= $this->largeLineItemThreshold($configKey, $default);
    }

    /**
     * Skip per-line exists queries once a document is large enough to be queued.
     */
    protected function relaxExistsRulesForLargeBatch(array $rules, int $count, ?string $configKey = null, int $default = 50): array
    {
        if (!$this->shouldProcessLineItemsAsync($count, $configKey, $default)) {
            return $rules;
        }

        foreach ($rules as $key => $rule) {
            if (!is_string($key) || (!str_contains($key, 'items.') && !str_contains($key, 'lines.'))) {
                continue;
            }
            if (is_string($rule) && str_contains($rule, 'exists:')) {
                $rules[$key] = preg_replace('/exists:[^|]+/', 'integer', $rule);
            }
        }

        return $rules;
    }
}
