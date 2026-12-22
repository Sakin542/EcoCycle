<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\User;
use App\Models\WasteCategory;

class WasteCategoryPolicy
{
    /** Any signed-in user may list categories (inactive ones are filtered for non-managers). */
    public function viewAny(User $actor): bool
    {
        return true;
    }

    public function view(User $actor, WasteCategory $category): bool
    {
        return $category->is_active || $this->manage($actor);
    }

    public function create(User $actor): bool
    {
        return $this->manage($actor);
    }

    public function update(User $actor, WasteCategory $category): bool
    {
        return $this->manage($actor);
    }

    public function delete(User $actor, WasteCategory $category): bool
    {
        return $this->manage($actor);
    }

    public function manage(User $actor): bool
    {
        return $actor->hasPermission(PermissionSlug::WasteCategoriesManage);
    }
}
