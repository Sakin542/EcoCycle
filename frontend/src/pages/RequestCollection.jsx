import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { createCollectionRequest, isDemoMode, listAddresses, listCategoryItems, listWasteCategories, listWasteReports } from '../api'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { errorText, isoDate, REQUEST_TYPES, SlotPicker, UNITS } from '../components/collection/collectionKit'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'

/** /dashboard/request-collection: book a pickup at a saved address, in an available slot. */
export default function RequestCollection() {
  const navigate = useNavigate()
  const toast = useToast()
  const [addresses, setAddresses] = useState(null)
  const [categories, setCategories] = useState([])
  const [items, setItems] = useState([])
  const [reports, setReports] = useState([])
  const [form, setForm] = useState({
    address_id: '',
    request_type: 'regular_household',
    waste_category_id: '',
    waste_item_id: '',
    waste_report_id: '',
    estimated_quantity: '',
    quantity_unit: 'kg',
    waste_description: '',
    requested_date: isoDate(1),
    pickup_time_slot_id: null,
    special_instructions: '',
  })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  useEffect(() => {
    if (isDemoMode) return
    listAddresses()
      .then(({ data }) => {
        setAddresses(data)
        const preferred = data.find((a) => a.is_default) ?? data[0]
        if (preferred) setForm((f) => ({ ...f, address_id: String(preferred.id) }))
      })
      .catch((e) => setFormError(e.message))
    listWasteCategories({ per_page: 50 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
    listWasteReports({ per_page: 50 })
      .then(({ data }) => setReports(data))
      .catch(() => {})
  }, [])

  // Items of the chosen category; the unit follows the category.
  useEffect(() => {
    const category = categories.find((c) => String(c.id) === form.waste_category_id)
    setItems([])
    setForm((f) => ({ ...f, waste_item_id: '', quantity_unit: category?.unit ?? f.quantity_unit }))
    if (category) {
      listCategoryItems(category.slug, { per_page: 100 })
        .then(({ data }) => setItems(data))
        .catch(() => {})
    }
  }, [form.waste_category_id, categories])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setFormError('')
    try {
      const created = await createCollectionRequest({
        ...form,
        address_id: Number(form.address_id),
        waste_category_id: Number(form.waste_category_id) || null,
        waste_item_id: form.waste_item_id ? Number(form.waste_item_id) : null,
        waste_report_id: form.request_type === 'report_cleanup' && form.waste_report_id ? Number(form.waste_report_id) : null,
        estimated_quantity: form.estimated_quantity ? Number(form.estimated_quantity) : null,
        waste_description: form.waste_description || null,
        special_instructions: form.special_instructions || null,
      })
      toast(`Pickup ${created.request_code} requested`)
      navigate(`/dashboard/collections/${created.id}`)
    } catch (err) {
      setErrors(err.fields || {})
      setFormError(Object.keys(err.fields || {}).length ? 'Please check the highlighted fields.' : errorText(err))
      setBusy(false)
    }
  }

  return (
    <DashboardShell active="Schedule Pickup">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Request a pickup</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Tell us what to collect, where and when. We confirm every request before a collector is sent.</p>
        </div>
        <Link to="/dashboard/recurring-pickups" className="btn-outline px-4 py-2 text-xs">
          Set up a regular pickup
        </Link>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Booking pickups needs the EcoCycle API.</p>
      ) : addresses && addresses.length === 0 ? (
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">Add an address first</h2>
          <p className="mt-2 text-sm text-ink/70">Pickups go to one of your saved addresses.</p>
          <Link to="/dashboard/addresses" className="btn-primary mt-5 px-6 py-2.5 text-sm">
            Add an address
          </Link>
        </section>
      ) : (
        <form onSubmit={submit} className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_320px]" noValidate>
          <div className={`space-y-5 ${fillColumn}`}>
            <section className={`${panel} space-y-4 p-5 sm:p-6`} aria-labelledby="what-title">
              <h2 id="what-title" className="font-serif text-2xl text-forest">
                What to collect
              </h2>
              <Field label="Type of pickup" id="r-type" error={errors.request_type}>
                <select id="r-type" value={form.request_type} onChange={set('request_type')} className={inputClass(errors.request_type)}>
                  {REQUEST_TYPES.map(([v, l]) => (
                    <option key={v} value={v}>
                      {l}
                    </option>
                  ))}
                </select>
              </Field>
              {form.request_type === 'report_cleanup' && (
                <Field label="Waste report" id="r-report" error={errors.waste_report_id} hint="The report this cleanup is for.">
                  <select id="r-report" value={form.waste_report_id} onChange={set('waste_report_id')} className={inputClass(errors.waste_report_id)}>
                    <option value="">Choose a report…</option>
                    {reports.map((r) => (
                      <option key={r.id} value={r.id}>
                        {r.reference_number} · {r.title}
                      </option>
                    ))}
                  </select>
                </Field>
              )}
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Waste category" id="r-cat" error={errors.waste_category_id}>
                  <select id="r-cat" value={form.waste_category_id} onChange={set('waste_category_id')} className={inputClass(errors.waste_category_id)} required>
                    <option value="">Choose…</option>
                    {categories.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Waste item (optional)" id="r-item" error={errors.waste_item_id}>
                  <select id="r-item" value={form.waste_item_id} onChange={set('waste_item_id')} disabled={!items.length} className={inputClass(errors.waste_item_id)}>
                    <option value="">{items.length ? 'Any item in the category' : 'No items listed'}</option>
                    {items.map((i) => (
                      <option key={i.id} value={i.id}>
                        {i.name}
                      </option>
                    ))}
                  </select>
                </Field>
              </div>
              <div className="grid grid-cols-[1fr_auto] gap-3">
                <Field label="Estimated quantity" id="r-qty" error={errors.estimated_quantity}>
                  <input id="r-qty" type="number" min="0.1" step="0.1" value={form.estimated_quantity} onChange={set('estimated_quantity')} className={inputClass(errors.estimated_quantity)} />
                </Field>
                <Field label="Unit" id="r-unit" error={errors.quantity_unit}>
                  <select id="r-unit" value={form.quantity_unit} onChange={set('quantity_unit')} className={inputClass(errors.quantity_unit)}>
                    {UNITS.map(([v, l]) => (
                      <option key={v} value={v}>
                        {l}
                      </option>
                    ))}
                  </select>
                </Field>
              </div>
              <Field label="Describe the waste" id="r-desc" error={errors.waste_description} hint="For example: 3 bags of sorted plastic, one broken chair.">
                <textarea id="r-desc" value={form.waste_description} onChange={set('waste_description')} maxLength={2000} className={`${inputClass(errors.waste_description)} min-h-[80px]`} />
              </Field>
            </section>

            <section className={`${panel} space-y-4 p-5 sm:p-6`} aria-labelledby="when-title">
              <h2 id="when-title" className="font-serif text-2xl text-forest">
                When
              </h2>
              <SlotPicker
                date={form.requested_date}
                onDate={(v) => setForm((f) => ({ ...f, requested_date: v, pickup_time_slot_id: null }))}
                slotId={form.pickup_time_slot_id}
                onSlot={(id) => setForm((f) => ({ ...f, pickup_time_slot_id: id }))}
                addressId={form.address_id}
                error={errors.pickup_time_slot_id || errors.requested_date}
              />
            </section>
          </div>

          <aside className="space-y-5">
            <section className={`${panel} space-y-4 p-5`} aria-labelledby="where-title">
              <h2 id="where-title" className="font-serif text-2xl text-forest">
                Where
              </h2>
              {!addresses ? (
                <div className="h-20 animate-pulse rounded-xl bg-ink/[0.04]" />
              ) : (
                <fieldset className="space-y-2">
                  <legend className="sr-only">Pickup address</legend>
                  {addresses.map((a) => (
                    <label key={a.id} className={`flex cursor-pointer gap-3 rounded-xl p-3 text-sm ring-1 ${form.address_id === String(a.id) ? 'bg-sage-100 ring-2 ring-forest' : 'bg-white ring-ink/15'}`}>
                      <input type="radio" name="address" value={a.id} checked={form.address_id === String(a.id)} onChange={set('address_id')} className="mt-0.5 accent-[#1F4A2E]" />
                      <span>
                        <span className="block font-semibold text-ink">{a.display_label}</span>
                        <span className="block text-xs text-ink/60">{a.formatted_address}</span>
                      </span>
                    </label>
                  ))}
                  {errors.address_id && <p className="text-xs font-medium text-red-700">{errors.address_id}</p>}
                </fieldset>
              )}
              <Field label="Instructions for the collector" id="r-notes" error={errors.special_instructions} hint="Gate code, where the bags are…">
                <textarea id="r-notes" value={form.special_instructions} onChange={set('special_instructions')} maxLength={1000} className={`${inputClass(errors.special_instructions)} min-h-[70px]`} />
              </Field>
            </section>
            <FormError message={formError} />
            <button type="submit" disabled={busy || !form.pickup_time_slot_id || !form.address_id || !form.waste_category_id} className="btn-primary w-full px-6 py-3 text-sm disabled:opacity-50">
              {busy ? 'Requesting…' : 'Request pickup'}
            </button>
            <p className="text-xs text-ink/55">You can change or cancel the request until a collector is on the way.</p>
          </aside>
        </form>
      )}
    </DashboardShell>
  )
}
