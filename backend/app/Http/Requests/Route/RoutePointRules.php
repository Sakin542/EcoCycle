<?php

namespace App\Http\Requests\Route;

/** Start and end points of a route or template: a label and coordinates inside Bangladesh. */
final class RoutePointRules
{
    /** @return array<string, list<string>> */
    public static function rules(bool $sometimes = false): array
    {
        [$south, $west, $north, $east] = config('ecocycle.routes.bangladesh_bounds');
        $s = $sometimes ? ['sometimes'] : [];
        $rules = [];
        foreach (['start', 'end'] as $p) {
            $rules["{$p}_label"] = [...$s, 'nullable', 'string', 'max:150'];
            $rules["{$p}_latitude"] = [...$s, 'nullable', 'numeric', "between:{$south},{$north}", "required_with:{$p}_longitude"];
            $rules["{$p}_longitude"] = [...$s, 'nullable', 'numeric', "between:{$west},{$east}", "required_with:{$p}_latitude"];
        }

        return $rules;
    }
}
