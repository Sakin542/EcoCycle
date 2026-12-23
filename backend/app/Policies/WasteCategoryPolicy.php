<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\User;
use App\Models\WasteCategory;

class WasteCategoryPolicy
{
    /** Anyone may browse the public catalogue; inactive and archived categories need waste-categories.manage. */
    public function viewAny(User $actor): bool
    {
        return true;
    }

    public function view(User $actor, WasteCategory $category): bool
    {
        return ($category->isActive() && ! $category->trashed()) || $this->manage($actor);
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
