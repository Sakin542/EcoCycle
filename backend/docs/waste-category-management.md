# Waste category management (STEP 07)

The waste catalogue tells residents what each kind of waste is, whether it can be recycled,
how to hand it over and what to be careful about. Admins keep it up to date. All descriptive
text lives in the database, so changing it never needs a frontend release.

## Data model

### `waste_categories`

| Column | Notes |
| --- | --- |
| `name` | unique, archived rows included |
| `slug` | unique, archived rows included; used in public URLs (`/waste-categories/e-waste`) |
| `description` | short summary shown on the category card |
| `icon` | one of `App\Enums\CategoryIcon` (`leaf`, `bottle`, `newspaper`, `glass-water`, `can`, `cpu`, `triangle-alert`, `brick`, `trash`, `shirt`, `recycle`, `package`) |
| `image_path` | optional image on the public disk (`waste-categories/<uuid>.<ext>`) |
| `unit` | `kg`, `item` or `liter` |
| `recyclable` | `yes`, `conditional` (depends on type or condition), `specialized` (specialised processing only), `no` |
| `biodegradable` | `yes`, `depends`, `no` |
| `recycling_info` | what happens to the waste after collection |
| `disposal_guidance` | one step per line; shown as a numbered list |
| `safety_notice` | optional; shown in a highlighted box |
| `points_per_unit` | reward points per unit |
| `status` | `active` (public) or `inactive` (hidden) |
| `sort_order` | lower first |
| `deleted_at` | set when archived |

### `waste_items`

| Column | Notes |
| --- | --- |
| `waste_category_id` | must be a category that is not archived |
| `name` | unique within its category |
| `slug` | unique across all items; generated from the name, with the category slug as a prefix if the plain slug is taken |
| `description`, `image_path` (`waste-items/…`), `unit`, `is_recyclable` | |
| `estimated_price` | guide buying price in BDT per unit; `null` = not bought |
| `status` | `active` or `inactive` |
| `deleted_at` | set when archived |

Migration `2026_12_26_000001_extend_waste_catalogue` converts the STEP 05 columns in place:
`is_recyclable` → `recyclable` (`yes`/`no`), `is_biodegradable` → `biodegradable`,
`is_active` → `status`, and gives every existing item a unique slug. Its `down()` restores the
boolean columns.

## Archive, never delete

Waste reports, smart bins, recycling transactions and waste transactions reference categories
(and transactions reference items) with `restrictOnDelete` foreign keys. The API therefore never
hard deletes: `DELETE /admin/waste-categories/{id}` and `DELETE /admin/waste-items/{id}` soft
delete (archive). Archived rows:

- disappear from every public endpoint and from the default admin list;
- keep all historical references unchanged;
- block reuse of their name and slug (restore them instead);
- cannot be edited until restored. A restored category comes back **inactive**, so an admin
  reviews it before it goes public.

The archive response includes `meta.history` with how many records still point at the category.

## Public API (no sign-in)

All lists are paginated: `meta.pagination` has `current_page`, `per_page` (default 15, max 100),
`total`, `last_page`, `from`, `to`.

### `GET /api/v1/waste-categories`

Active categories with `items_count` (active items).

| Query | Values |
| --- | --- |
| `search` | category name, description, or the name of one of its active items |
| `recyclable` | `yes`, `conditional`, `specialized`, `no`, or `any` (anything but `no`) |
| `biodegradable` | `yes`, `depends`, `no` |
| `is_recyclable` | `true`/`false`; kept for older clients |
| `sort` | `sort_order` (default), `name`, `points_per_unit`, `items_count`, `created_at`; prefix `-` for descending |
| `per_page`, `page` | |

### `GET /api/v1/waste-categories/{slug}`

One active category. Inactive, archived and unknown slugs all return `404`.

```json
{
  "id": 9, "name": "Hazardous", "slug": "hazardous",
  "description": "Batteries, paint, chemicals, ...",
  "icon": "triangle-alert", "image_url": null, "unit": "kg",
  "recyclable": "specialized", "recyclable_label": "Specialised processing only",
  "biodegradable": "no", "biodegradable_label": "Not biodegradable",
  "recycling_info": "...", "disposal_guidance": "Keep products ...\nStore them ...",
  "safety_notice": "Hazardous waste must be handled by authorised personnel only. ...",
  "points_per_unit": 0, "status": "active", "sort_order": 70, "items_count": 4,
  "archived_at": null, "is_recyclable": true, "is_biodegradable": false, "is_active": true,
  "created_at": "...", "updated_at": "..."
}
```

`is_recyclable`, `is_biodegradable` and `is_active` are derived, read-only compatibility fields.

### `GET /api/v1/waste-categories/{slug}/items`

Active items of an active category. Query: `search` (name or description), `is_recyclable`,
`sort` (`name` default, `estimated_price`, `created_at`, `-` for descending), `per_page`, `page`.

### `GET /api/v1/waste-items` and `GET /api/v1/waste-items/{id}`

Active items in active categories, across the catalogue. Same queries plus `category` (a
category slug). Item shape:

```json
{ "id": 4, "waste_category_id": 1, "name": "PET bottles", "slug": "pet-bottles",
  "description": "...", "image_url": null, "unit": "kg", "estimated_price": 35,
  "is_recyclable": true, "status": "active", "is_active": true, "archived_at": null,
  "category": { "id": 1, "name": "Plastic", "slug": "plastic", "icon": "bottle" } }
```

## Admin API

Every route below needs a Bearer token of an **active, email-verified** user with the
`waste-categories.manage` permission (Admin and Super Admin by default). Others get `401`
(no token) or `403`.

| Method and path | Purpose |
| --- | --- |
| `GET /api/v1/admin/waste-categories` | list; adds `status` = `active`, `inactive`, `archived` or `all` (default: active + inactive) and `active_items_count` |
| `POST /api/v1/admin/waste-categories` | create (`201`) |
| `GET /api/v1/admin/waste-categories/{id}` | one category, archived included; `meta.history` counts |
| `PUT /api/v1/admin/waste-categories/{id}` | update, partial allowed |
| `PATCH /api/v1/admin/waste-categories/{id}/status` | `{ "status": "active" \| "inactive" }` |
| `DELETE /api/v1/admin/waste-categories/{id}` | archive |
| `PATCH /api/v1/admin/waste-categories/{id}/restore` | restore as inactive (`409` if not archived) |
| `GET /api/v1/admin/waste-items` | list; `status` (`active`, `inactive`, `archived`, `all`), `waste_category_id`, `category`, `search` |
| `POST /api/v1/admin/waste-items` | create (`201`) |
| `PUT /api/v1/admin/waste-items/{id}` | update, partial allowed; may move the item to another category |
| `PATCH /api/v1/admin/waste-items/{id}/status` | show or hide |
| `DELETE /api/v1/admin/waste-items/{id}` | archive |
| `PATCH /api/v1/admin/waste-items/{id}/restore` | restore |

### Category fields

| Field | Rules |
| --- | --- |
| `name` | required on create, 2–100 chars, unique (archived included) |
| `slug` | optional, lowercase letters, digits and single hyphens, unique; generated from the name when omitted. On update it only changes when sent, so renaming keeps old links working |
| `unit` | required on create: `kg`, `item`, `liter` |
| `icon` | optional, one of the icon names above |
| `recyclable`, `biodegradable` | optional enum values (defaults `yes`, `no`) |
| `description` (≤1000), `recycling_info` (≤2000), `disposal_guidance` (≤2000), `safety_notice` (≤1000) | optional |
| `points_per_unit` | 0–10000 |
| `sort_order` | 0–65535 |
| `status` | `active` (default) or `inactive` |
| `image` | optional file (multipart) |
| `remove_image` | update only, boolean; cannot be combined with `image` |

### Item fields

`waste_category_id` (required on create; existing, not archived), `name` (2–120, unique in the
category), `slug` (optional, ≤140, unique), `description` (≤1000), `unit`, `estimated_price`
(nullable, ≥ 0), `is_recyclable` (boolean), `status`, `image`, `remove_image`.

### Images

JPG, PNG or WebP only (SVG is refused), up to 2 MB, between 64×64 and 4096×4096 pixels. Files
are renamed to a random UUID with an extension taken from the detected type and stored on the
`public` disk, served by Laravel at `/media/...`. A replaced or removed image is deleted only
after the database change succeeds; if saving fails the new upload is removed.

Multipart updates must be sent as `POST` with `_method=PUT`, because PHP only parses multipart
bodies on `POST`. Booleans in multipart bodies are `1`/`0`.

## Seed data

`php artisan db:seed --class=WasteCategorySeeder` then `--class=WasteItemSeeder` (both also run
from `DatabaseSeeder`). They create the nine categories (Organic, Plastic, Paper, Glass, Metal,
E-Waste, Hazardous, Construction, General Waste) with guidance and 33 common items.

Both are safe to run again and never overwrite an admin's work:

- rows are matched by slug (categories) or category + name (items), archived ones included;
- missing rows are created;
- on existing rows a field is only written when it is blank, or when it still holds the exact
  value the STEP 03–06 seeder wrote (for example the old one-line descriptions);
- an existing category's status is never changed, except that the old **Textile** category is
  set inactive once if nobody edited it (it is not one of the nine);
- the STEP 05 `electronic` category is renamed to `e-waste` / E-Waste in place, so its id
  and every record that points to it stay the same;
- the old seeder's price of `0` for items nobody buys becomes `null`.

One limitation: if an admin set a field to exactly the old seeded value (for example Plastic's
recyclable back to `yes`), the seeder cannot tell that apart from untouched data and will update
it once.

## Safety wording

E-Waste guidance tells residents to keep devices whole and hand them to authorised collectors,
and never to open, dismantle, crush or burn them. Hazardous waste guidance says it must be
handled by authorised personnel only and must not be mixed with household waste. Keep this
intent if you edit the text.

## Frontend

| Route | Who | What |
| --- | --- | --- |
| `/dashboard/waste-categories` | signed-in users | search (categories and items), recyclable and biodegradable filters, sort, pagination |
| `/dashboard/waste-categories/:slug` | signed-in users | description, safety notice, numbered disposal steps, recycling info, searchable item list with guide prices, and a **Create waste report** button (disabled until waste reporting ships in STEP 08) |
| `/admin/waste-categories` | `waste-categories.manage` | search, status tabs (current, active, inactive, archived), create and edit with icon picker and image upload, activate or deactivate, archive with confirmation, restore, and an item manager per category |

The sidebar shows **Waste Categories** to everyone and **Manage Categories** only to users whose
`permissions` include `waste-categories.manage`. The admin page also checks that permission and
shows an "Administrators only" message otherwise. That is only a convenience: the API enforces
the permission on every admin route.

Code: `frontend/src/pages/WasteCategories.jsx`, `WasteCategoryDetail.jsx`,
`AdminWasteCategories.jsx`, and `frontend/src/components/waste/`.

## Tests

`tests/Feature/Api/WasteCategoryTest.php` (public), `tests/Feature/Api/Admin/WasteCategoryManagementTest.php`,
`tests/Feature/Api/Admin/WasteItemManagementTest.php`, `tests/Feature/Database/WasteCatalogueSeederTest.php`,
plus updates to `WasteCatalogueTest`, `ConstraintsTest`, `SeederTest` and `RoleAccessTest`.
They cover listing, filters, search, sorting, pagination, details by slug, hidden and archived
categories, create and update with validation, duplicate names and slugs, non-admin and
unverified access, status changes, item create, search and move, invalid categories,
archiving with history kept, restore, image upload, replacement, removal and rejection, and
repeatable seeding that keeps admin edits.
