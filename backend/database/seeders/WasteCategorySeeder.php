<?php

namespace Database\Seeders;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use Illuminate\Database\Seeder;

/**
 * The nine reference waste categories (STEP 07).
 *
 * Safe to re-run, and it never overwrites an admin's edits:
 *  - categories are matched by slug (archived ones included);
 *  - a missing category is created;
 *  - on an existing one, a field is only written when it is blank, or when it still
 *    holds the value an earlier version of this seeder put there (LEGACY);
 *  - status is never changed on an existing category, except that the legacy
 *    Textile category is deactivated once if nobody has edited it.
 */
class WasteCategorySeeder extends Seeder
{
    /** Old slug => [new slug, new name]: STEP 05 called E-Waste "Electronic". */
    private const RENAMED = [
        'paper-cardboard' => ['paper', 'Paper'],
        'electronic' => ['e-waste', 'E-Waste'],
    ];

    /** Values written by the STEP 03–06 seeder, safe to replace. slug => field => value. */
    private const LEGACY = [
        'plastic' => ['description' => 'PET bottles, containers, bags and other plastics.', 'recyclable' => 'yes', 'sort_order' => 10],
        'paper' => ['description' => 'Newspaper, office paper, cartons and cardboard.', 'sort_order' => 20],
        'glass' => ['description' => 'Bottles and jars, sorted by colour where possible.', 'sort_order' => 30],
        'metal' => ['description' => 'Aluminium cans, tin and scrap metal.', 'sort_order' => 40],
        'organic' => ['description' => 'Food and garden waste for composting.', 'sort_order' => 50],
        'e-waste' => ['name' => 'Electronic', 'description' => 'Phones, chargers, cables and small electronics.', 'recyclable' => 'yes', 'sort_order' => 60],
        'hazardous' => ['description' => 'Batteries, paint, chemicals and medical waste. Needs special handling.', 'recyclable' => 'no', 'sort_order' => 80],
        'general-waste' => ['description' => 'Non-recyclable household waste.', 'sort_order' => 90],
    ];

    private const TEXTILE_LEGACY_DESCRIPTION = 'Clothes, fabric offcuts and other textiles.';

    public function run(): void
    {
        $this->renameLegacySlugs();

        foreach ($this->categories() as $i => $definition) {
            $definition['sort_order'] = ($i + 1) * 10;
            $this->seedCategory($definition);
        }

        $this->retireLegacyTextile();
    }

    private function renameLegacySlugs(): void
    {
        foreach (self::RENAMED as $oldSlug => [$newSlug, $newName]) {
            if (WasteCategory::withTrashed()->where('slug', $newSlug)->exists()) {
                continue;
            }

            $old = WasteCategory::withTrashed()->where('slug', $oldSlug)->first();
            if ($old) {
                $old->slug = $newSlug;
                // Keep a name an admin chose; only replace the seeded one.
                if (in_array($old->name, [self::LEGACY[$newSlug]['name'] ?? null, 'Paper & Cardboard', 'E-Waste'], true)) {
                    $old->name = $newName;
                }
                $old->save();
            }
        }
    }

    /** @param array<string, mixed> $definition */
    private function seedCategory(array $definition): void
    {
        $slug = $definition['slug'];
        $category = WasteCategory::withTrashed()->where('slug', $slug)->first();

        if (! $category) {
            $category = new WasteCategory(collect($definition)->except('slug')->all());
            $category->slug = $slug;
            $category->forceFill(['status' => CatalogStatus::Active])->save();

            return;
        }

        $legacy = self::LEGACY[$slug] ?? [];

        foreach (collect($definition)->except('slug') as $field => $value) {
            $current = $category->getRawOriginal($field);
            $isLegacy = array_key_exists($field, $legacy) && (string) $legacy[$field] === (string) $current;

            if ($current === null || $current === '' || $isLegacy) {
                $category->{$field} = $value;
            }
        }

        if ($category->isDirty()) {
            $category->save();
        }
    }

    private function retireLegacyTextile(): void
    {
        WasteCategory::where('slug', 'textile')
            ->where('description', self::TEXTILE_LEGACY_DESCRIPTION)
            ->where('status', CatalogStatus::Active->value)
            ->update(['status' => CatalogStatus::Inactive->value, 'description' => 'Clothes and fabric. Retired in STEP 07: collect textiles under General Waste or donate wearable clothes.']);
    }

    /** @return list<array<string, mixed>> */
    private function categories(): array
    {
        return [
            [
                'slug' => 'organic', 'name' => 'Organic', 'icon' => 'leaf', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 2,
                'recyclable' => 'no', 'biodegradable' => 'yes',
                'description' => 'Food scraps, vegetable and fruit peels, tea leaves, eggshells and garden waste that break down naturally.',
                'recycling_info' => 'Organic waste is not recycled like plastic or metal, but it can be composted or turned into biogas. Composting returns nutrients to the soil and keeps methane-producing waste out of landfill.',
                'disposal_guidance' => "Keep organic waste separate from plastic and other dry waste.\nDrain liquids and use a covered bin to keep pests away.\nHand it over for collection every one or two days, or compost it at home.\nDo not add plastic bags, glass or metal to organic waste.",
                'safety_notice' => null,
            ],
            [
                'slug' => 'plastic', 'name' => 'Plastic', 'icon' => 'bottle', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 10,
                'recyclable' => 'conditional', 'biodegradable' => 'no',
                'description' => 'PET bottles, HDPE containers, plastic bags, tubs and other household plastics.',
                'recycling_info' => 'Clean PET and HDPE are widely recycled into fibre, new bottles and containers. Thin bags, wrappers and mixed or dirty plastics are harder to recycle, so recyclability depends on the type and condition.',
                'disposal_guidance' => "Empty and rinse bottles and containers.\nRemove caps and labels where you can, and flatten bottles to save space.\nKeep plastics dry and separate from food waste.\nBundle plastic bags together instead of scattering them.",
                'safety_notice' => null,
            ],
            [
                'slug' => 'paper', 'name' => 'Paper', 'icon' => 'newspaper', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 5,
                'recyclable' => 'yes', 'biodegradable' => 'yes',
                'description' => 'Newspaper, office paper, books, notebooks and cardboard boxes.',
                'recycling_info' => 'Dry, clean paper and cardboard are recycled into new paper products. Paper that is greasy, wet or plastic-coated is usually rejected.',
                'disposal_guidance' => "Keep paper dry and clean.\nFlatten cardboard boxes and tie paper into bundles.\nRemove plastic covers, tape and food residue.\nDo not include tissue, used paper plates or wax-coated paper.",
                'safety_notice' => null,
            ],
            [
                'slug' => 'glass', 'name' => 'Glass', 'icon' => 'glass-water', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 4,
                'recyclable' => 'yes', 'biodegradable' => 'no',
                'description' => 'Glass bottles and jars of any colour.',
                'recycling_info' => 'Glass can be melted and recycled again and again without losing quality. Sorting by colour helps recyclers.',
                'disposal_guidance' => "Empty and rinse bottles and jars, and remove lids.\nKeep glass separate so it does not break among other waste.\nWrap broken glass in thick paper or cardboard and label it.\nWindow glass, mirrors and ceramics are not bottle glass: keep them apart.",
                'safety_notice' => 'Wrap broken glass before handing it over so collectors are not cut.',
            ],
            [
                'slug' => 'metal', 'name' => 'Metal', 'icon' => 'can', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 15,
                'recyclable' => 'yes', 'biodegradable' => 'no',
                'description' => 'Aluminium cans, tins, scrap iron, steel utensils and copper wire.',
                'recycling_info' => 'Metals keep their value and can be recycled almost endlessly. Aluminium and copper fetch the highest prices.',
                'disposal_guidance' => "Empty and rinse cans and tins.\nSeparate aluminium, iron and copper if you can.\nPut sharp edges inward or tape them.\nGas cylinders and aerosol cans that are not empty belong under Hazardous.",
                'safety_notice' => null,
            ],
            [
                'slug' => 'e-waste', 'name' => 'E-Waste', 'icon' => 'cpu', 'unit' => WasteUnit::Item, 'points_per_unit' => 25,
                'recyclable' => 'specialized', 'biodegradable' => 'no',
                'description' => 'Old phones, laptops, chargers, cables and small electrical appliances.',
                'recycling_info' => 'Electronics contain valuable metals as well as harmful substances such as lead and mercury. They are recycled only by specialised, authorised e-waste recyclers.',
                'disposal_guidance' => "Keep devices whole and hand them to an authorised e-waste collector.\nBack up and erase your personal data before handing over phones and laptops.\nKeep cables and chargers together in a bag.\nDo not put electronics in household waste.",
                'safety_notice' => 'Do not open, dismantle, crush or burn electronic devices. Damaged batteries can catch fire, and circuit boards contain toxic materials. Leave dismantling to authorised recyclers.',
            ],
            [
                'slug' => 'hazardous', 'name' => 'Hazardous', 'icon' => 'triangle-alert', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 0,
                'recyclable' => 'specialized', 'biodegradable' => 'no',
                'description' => 'Batteries, paint, chemicals, pesticides, expired medicines, fluorescent tubes and medical waste.',
                'recycling_info' => 'Some hazardous waste, such as lead-acid batteries, can be recovered by licensed facilities. Most of it needs safe treatment rather than recycling.',
                'disposal_guidance' => "Keep products in their original, labelled containers with lids closed.\nStore them out of reach of children and away from heat.\nRequest a hazardous waste pickup instead of putting them out with other waste.\nNever pour chemicals or medicines down drains or onto soil.",
                'safety_notice' => 'Hazardous waste must be handled by authorised personnel only. Do not mix it with household waste or with other chemicals, and do not burn it.',
            ],
            [
                'slug' => 'construction', 'name' => 'Construction', 'icon' => 'brick', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 1,
                'recyclable' => 'conditional', 'biodegradable' => 'no',
                'description' => 'Bricks, concrete rubble, tiles, timber offcuts and other renovation debris.',
                'recycling_info' => 'Clean brick and concrete rubble can be crushed for reuse as filling material, and untreated timber can be reused. Mixed or contaminated debris is harder to recover.',
                'disposal_guidance' => "Separate rubble, timber, metal and other materials.\nKeep debris off roads and drains while you wait for collection.\nBook a pickup for large amounts instead of dumping them.\nPaint, asbestos and chemical containers from a site belong under Hazardous.",
                'safety_notice' => 'Wear gloves and sturdy shoes when handling debris; nails and sharp edges are common.',
            ],
            [
                'slug' => 'general-waste', 'name' => 'General Waste', 'icon' => 'trash', 'unit' => WasteUnit::Kilogram, 'points_per_unit' => 0,
                'recyclable' => 'no', 'biodegradable' => 'no',
                'description' => 'Mixed household waste that cannot be recycled or composted, such as diapers, wrappers and dirty packaging.',
                'recycling_info' => 'General waste goes to landfill or treatment. Sorting recyclables and organic waste out first keeps this category small.',
                'disposal_guidance' => "Take out recyclables and organic waste first.\nBag general waste securely and keep the bin covered.\nPut it out only on collection days.\nDo not include hazardous items or electronics.",
                'safety_notice' => null,
            ],
        ];
    }
}
