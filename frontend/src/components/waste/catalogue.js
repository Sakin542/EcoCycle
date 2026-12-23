// Shared labels for the waste catalogue. Values match the backend enums
// (App\Enums\Recyclability, Biodegradability, CatalogStatus, WasteUnit).

export const RECYCLABLE = [
  ['yes', 'Recyclable'],
  ['conditional', 'Depends on type or condition'],
  ['specialized', 'Specialised processing only'],
  ['no', 'Not recyclable'],
]

export const BIODEGRADABLE = [
  ['yes', 'Biodegradable'],
  ['depends', 'Depends on the material'],
  ['no', 'Not biodegradable'],
]

export const UNITS = [
  ['kg', 'Kilogram (kg)'],
  ['item', 'Per item'],
  ['liter', 'Litre'],
]

export const unitLabel = (unit) => ({ kg: 'kg', item: 'item', liter: 'litre' })[unit] ?? unit

// Short chip text and colour for a recyclability value.
export const recyclableChip = {
  yes: ['Recyclable', 'bg-sage-100 text-forest'],
  conditional: ['Partly recyclable', 'bg-[#EEF0D9] text-[#55611B]'],
  specialized: ['Specialist recycling', 'bg-[#E4E3F1] text-[#433E7A]'],
  no: ['Not recyclable', 'bg-ink/[0.06] text-ink/70'],
}

export const biodegradableChip = {
  yes: ['Biodegradable', 'bg-[#E3EED8] text-[#2F6B2A]'],
  depends: ['Partly biodegradable', 'bg-[#EFE8D8] text-[#6B5426]'],
  no: null,
}

export const formatPrice = (price, unit) =>
  price == null ? 'No buying price' : `Tk ${Number(price).toLocaleString('en-BD', { maximumFractionDigits: 2 })} / ${unitLabel(unit)}`

/** Guidance text is stored one step per line. */
export const lines = (text) =>
  (text || '')
    .split('\n')
    .map((l) => l.trim())
    .filter(Boolean)

export const hasPermission = (user, permission) => !!user?.permissions?.includes(permission)
export const MANAGE_PERMISSION = 'waste-categories.manage'
