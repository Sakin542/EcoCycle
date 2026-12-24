import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { addSubmissionPhoto, createSubmission, listAddresses, recyclingMaterials, sendSubmission, suggestRecyclingCenters } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import { SlotPicker, isoDate } from '../components/collection/collectionKit'
import { usePosition } from '../components/centers/centerKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Empty, GuideList, Loading, UNITS, firstError, selectClass } from '../components/recycling/recyclingKit'
import { useToast } from '../components/ui/Toast'

const STEPS = ['Materials and photos', 'Center and day', 'Check and send']
const blank = () => ({ key: Math.random().toString(36).slice(2), waste_category_id: '', waste_item_id: '', estimated_quantity: '', estimated_unit: 'kg', note: '', photos: [] })

/**
 * STEP 18: submit recyclable waste, step by step: materials (with up to 3 photos each), the
 * center and day (nearest centers that accept everything and are open that day), then check and
 * send. Photos are sent after the draft is saved, then the submission goes to the center.
 */
export default function RecyclingSubmit() {
  const toast = useToast()
  const navigate = useNavigate()
  const { me, state: geo, ask } = usePosition()
  const [step, setStep] = useState(0)
  const [catalog, setCatalog] = useState(null)
  const [addresses, setAddresses] = useState([])
  const [loadError, setLoadError] = useState('')
  const [rows, setRows] = useState([blank()])
  const [plan, setPlan] = useState({ method: 'drop_off', planned_date: isoDate(1), address_id: '', pickup_time_slot_id: '', recycling_center_id: '', notes: '', origin: 'address', area: '' })
  const [suggestions, setSuggestions] = useState(null)
  const [error, setError] = useState('')
  const [fields, setFields] = useState({})
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    recyclingMaterials()
      .then(setCatalog)
      .catch((e) => setLoadError(e.message))
    listAddresses()
      .then(({ data }) => {
        setAddresses(data)
        const def = data.find((a) => a.is_default) ?? data[0]
        if (def) setPlan((p) => ({ ...p, address_id: String(def.id) }))
      })
      .catch(() => {})
  }, [])

  const categories = catalog?.materials ?? []
  const limits = catalog?.limits
  const items = useMemo(
    () => rows.filter((r) => r.waste_category_id).map((r) => ({ waste_category_id: Number(r.waste_category_id), waste_item_id: r.waste_item_id ? Number(r.waste_item_id) : null, estimated_quantity: Number(r.estimated_quantity) || null, estimated_unit: r.estimated_unit })),
    [rows],
  )
  const set = (key, k, v) => setRows((rs) => rs.map((r) => (r.key === key ? { ...r, [k]: v, ...(k === 'waste_category_id' ? { waste_item_id: '' } : {}) } : r)))

  // Step 2: suggestions, live as the day, place or materials change.
  useEffect(() => {
    if (step !== 1 || !items.length) return undefined
    const origin =
      plan.origin === 'location' && me ? { latitude: me.latitude, longitude: me.longitude } : plan.origin === 'area' ? { area: plan.area.trim() } : { address_id: plan.address_id || null }
    if (plan.origin === 'area' && !plan.area.trim()) return undefined
    if (plan.origin === 'address' && !plan.address_id) return undefined
    let gone = false
    const t = setTimeout(() => {
      setSuggestions(null)
      suggestRecyclingCenters({ ...origin, planned_date: plan.planned_date, items })
        .then((r) => !gone && (setSuggestions(r), setError('')))
        .catch((e) => !gone && (setSuggestions({ suggestions: [], by_material: [] }), setError(firstError(e))))
    }, 350)
    return () => {
      gone = true
      clearTimeout(t)
    }
  }, [step, items, plan.origin, plan.area, plan.address_id, plan.planned_date, me])

  const validateMaterials = () => {
    if (!items.length) return 'Add at least one material.'
    if (rows.some((r) => r.waste_category_id && !(Number(r.estimated_quantity) > 0))) return 'Enter a quantity for every material.'
    return ''
  }

  const send = async () => {
    setBusy(true)
    setError('')
    setFields({})
    try {
      const body = {
        recycling_center_id: Number(plan.recycling_center_id), method: plan.method, planned_date: plan.planned_date, notes: plan.notes || null,
        address_id: plan.method === 'pickup' ? Number(plan.address_id) || null : null, pickup_time_slot_id: plan.method === 'pickup' ? Number(plan.pickup_time_slot_id) || null : null,
        items: rows.filter((r) => r.waste_category_id).map((r) => ({ waste_category_id: Number(r.waste_category_id), waste_item_id: r.waste_item_id ? Number(r.waste_item_id) : null, estimated_quantity: Number(r.estimated_quantity), estimated_unit: r.estimated_unit, note: r.note || null })),
        submit: false,
      }
      const draft = await createSubmission(body)
      const withPhotos = rows.filter((r) => r.waste_category_id)
      for (const [i, r] of withPhotos.entries()) {
        for (const file of r.photos) {
          await addSubmissionPhoto(draft.id, draft.items[i].id, file)
        }
      }
      const sent = await sendSubmission(draft.id)
      toast(`Sent: ${sent.submission_code}`)
      navigate(`/dashboard/recycling/${sent.id}`)
    } catch (err) {
      setFields(err.fields || {})
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  const chosen = suggestions?.suggestions?.find((c) => String(c.id) === String(plan.recycling_center_id))

  return (
    <DashboardShell active="Submit Recyclables">
      <div className="mx-auto max-w-4xl space-y-4">
        <header>
          <h1 className="font-serif text-3xl text-forest">Submit recyclables</h1>
          <p className="text-sm text-ink/65">Sorted, clean materials go to a verified recycling center. The center weighs and grades them.</p>
        </header>
        <ol className="flex flex-wrap gap-2 text-sm" aria-label="Steps">
          {STEPS.map((label, i) => (
            <li key={label} aria-current={i === step ? 'step' : undefined} className={`flex items-center gap-2 rounded-full px-3 py-1.5 font-semibold ${i === step ? 'bg-forest text-white' : i < step ? 'bg-sage-50 text-forest' : 'bg-ink/5 text-ink/50'}`}>
              <span aria-hidden="true">{i < step ? '✓' : i + 1}</span>
              {label}
            </li>
          ))}
        </ol>

        {loadError && <FormError message={loadError} />}
        {!catalog && !loadError && <Loading h="h-72" />}

        {catalog && step === 0 && (
          <section className={`${panel} space-y-4 p-5`} aria-labelledby="mat-h">
            <h2 id="mat-h" className="font-serif text-xl text-forest">
              What are you bringing?
            </h2>
            {catalog.materials.length === 0 && <Empty title="No recyclable materials yet">An admin has to set up the waste categories first.</Empty>}
            <ul className="space-y-3">
              {rows.map((r, idx) => {
                const cat = categories.find((c) => String(c.id) === String(r.waste_category_id))
                return (
                  <li key={r.key} className="rounded-xl p-3 ring-1 ring-ink/10">
                    <div className="grid gap-3 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1.2fr)_110px_110px_auto]">
                      <label className="text-xs font-semibold text-ink/70">
                        Material {idx + 1}
                        <select value={r.waste_category_id} onChange={(e) => set(r.key, 'waste_category_id', e.target.value)} className={`${selectClass()} mt-1`}>
                          <option value="">Choose…</option>
                          {categories.map((c) => (
                            <option key={c.id} value={c.id}>
                              {c.name}
                            </option>
                          ))}
                        </select>
                      </label>
                      <label className="text-xs font-semibold text-ink/70">
                        Item (optional)
                        <select value={r.waste_item_id} onChange={(e) => set(r.key, 'waste_item_id', e.target.value)} className={`${selectClass()} mt-1`} disabled={!cat?.items?.length}>
                          <option value="">Any {cat?.name?.toLowerCase() ?? ''}</option>
                          {cat?.items?.map((i) => (
                            <option key={i.id} value={i.id}>
                              {i.name}
                            </option>
                          ))}
                        </select>
                      </label>
                      <label className="text-xs font-semibold text-ink/70">
                        Quantity
                        <input type="number" min="0.01" step="0.01" value={r.estimated_quantity} onChange={(e) => set(r.key, 'estimated_quantity', e.target.value)} className={`${inputClass()} mt-1`} />
                      </label>
                      <label className="text-xs font-semibold text-ink/70">
                        Unit
                        <select value={r.estimated_unit} onChange={(e) => set(r.key, 'estimated_unit', e.target.value)} className={`${selectClass()} mt-1`}>
                          {UNITS.map((u) => (
                            <option key={u.value} value={u.value}>
                              {u.label}
                            </option>
                          ))}
                        </select>
                      </label>
                      <div className="flex items-end">
                        {rows.length > 1 && (
                          <button type="button" onClick={() => setRows((rs) => rs.filter((x) => x.key !== r.key))} className="pb-2.5 text-xs font-semibold text-red-700 underline">
                            Remove<span className="sr-only">{` material ${idx + 1}`}</span>
                          </button>
                        )}
                      </div>
                    </div>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                      <label className="btn-outline cursor-pointer px-3 py-1.5 text-xs">
                        + Photo ({r.photos.length}/{limits?.max_photos_per_item ?? 3})
                        <input
                          type="file"
                          accept="image/jpeg,image/png,image/webp"
                          className="sr-only"
                          disabled={r.photos.length >= (limits?.max_photos_per_item ?? 3)}
                          onChange={(e) => {
                            const f = e.target.files?.[0]
                            if (f) set(r.key, 'photos', [...r.photos, f])
                            e.target.value = ''
                          }}
                        />
                      </label>
                      {r.photos.map((f, i) => (
                        <span key={i} className="flex items-center gap-1 rounded-full bg-sage-50 px-2 py-1 text-[11px]">
                          {f.name.slice(0, 18)}
                          <button type="button" className="font-bold text-red-700" aria-label={`Remove photo ${f.name}`} onClick={() => set(r.key, 'photos', r.photos.filter((_, j) => j !== i))}>
                            ×
                          </button>
                        </span>
                      ))}
                      <span className="text-[11px] text-ink/55">Optional. Items and litres are weighed at the center.</span>
                    </div>
                    {cat && (
                      <details className="mt-2">
                        <summary className="cursor-pointer text-xs font-semibold text-forest">How {cat.name.toLowerCase()} is graded</summary>
                        <div className="mt-2">
                          <GuideList guides={catalog.grading_guides} categoryId={cat.id} compact />
                        </div>
                      </details>
                    )}
                  </li>
                )
              })}
            </ul>
            {rows.length < (limits?.max_items ?? 10) && (
              <button type="button" onClick={() => setRows((rs) => [...rs, blank()])} className="btn-outline px-4 py-2 text-xs">
                + Add another material
              </button>
            )}
            {catalog.not_here?.length > 0 && (
              <div className="rounded-xl bg-[#FDF3E1] p-3 text-xs text-[#7A4A05]" role="note">
                <p className="font-semibold">
                  <span aria-hidden="true">▲ </span>Not accepted here yet
                </p>
                <ul className="mt-1 space-y-1">
                  {catalog.not_here.map((c) => (
                    <li key={c.id}>
                      <span className="font-semibold">{c.name}:</span> {c.message} {c.safety_notice}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            <FormError message={error} />
            <div className="flex justify-end">
              <button type="button" className="btn-primary px-6 py-2.5 text-sm" onClick={() => (validateMaterials() ? setError(validateMaterials()) : (setError(''), setStep(1)))}>
                Next: center and day
              </button>
            </div>
          </section>
        )}

        {catalog && step === 1 && (
          <section className={`${panel} space-y-4 p-5`} aria-labelledby="ctr-h">
            <h2 id="ctr-h" className="font-serif text-xl text-forest">
              Where and when?
            </h2>
            <fieldset className="grid gap-2 sm:grid-cols-2">
              <legend className="mb-1 text-sm font-semibold text-ink">How does it reach the center?</legend>
              {[
                ['drop_off', 'I bring it', 'Show your code at the counter.'],
                ['pickup', 'EcoCycle picks it up', 'A normal pickup at your address.'],
              ].map(([v, label, hint]) => (
                <label key={v} className={`flex cursor-pointer gap-2 rounded-xl p-3 text-sm ring-1 ${plan.method === v ? 'bg-sage-50 ring-forest' : 'ring-ink/15'}`}>
                  <input type="radio" name="method" value={v} checked={plan.method === v} onChange={() => setPlan((p) => ({ ...p, method: v }))} className="mt-1 accent-forest" />
                  <span>
                    <span className="font-semibold text-forest">{label}</span>
                    <span className="block text-xs text-ink/60">{hint}</span>
                  </span>
                </label>
              ))}
            </fieldset>

            {plan.method === 'drop_off' ? (
              <label className="block text-sm font-semibold text-ink">
                Day
                <input type="date" min={isoDate(0)} max={isoDate(limits?.max_days_ahead ?? 30)} value={plan.planned_date} onChange={(e) => setPlan((p) => ({ ...p, planned_date: e.target.value, recycling_center_id: '' }))} className={`${inputClass()} mt-1 w-full sm:w-60`} />
              </label>
            ) : (
              <div className="space-y-3">
                <label className="block text-sm font-semibold text-ink">
                  Pickup address
                  <select value={plan.address_id} onChange={(e) => setPlan((p) => ({ ...p, address_id: e.target.value }))} className={`${selectClass(fields.address_id)} mt-1`}>
                    <option value="">Choose…</option>
                    {addresses.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.display_label ?? a.label ?? 'Address'}: {a.formatted_address ?? a.street_address}
                      </option>
                    ))}
                  </select>
                </label>
                {!addresses.length && (
                  <p className="text-xs text-ink/60">
                    Add an address first:{' '}
                    <Link to="/dashboard/addresses" className="font-semibold text-forest underline">
                      My addresses
                    </Link>
                  </p>
                )}
                <SlotPicker date={plan.planned_date} onDate={(d) => setPlan((p) => ({ ...p, planned_date: d, recycling_center_id: '' }))} slotId={plan.pickup_time_slot_id} onSlot={(id) => setPlan((p) => ({ ...p, pickup_time_slot_id: id }))} addressId={plan.address_id || undefined} error={fields.pickup_time_slot_id} />
              </div>
            )}

            <fieldset className="space-y-2">
              <legend className="text-sm font-semibold text-ink">Find centers near</legend>
              <div className="flex flex-wrap gap-2">
                {[
                  ['address', 'A saved address'],
                  ['location', 'My location now'],
                  ['area', 'An area'],
                ].map(([v, label]) => (
                  <button
                    key={v}
                    type="button"
                    aria-pressed={plan.origin === v}
                    onClick={() => (setPlan((p) => ({ ...p, origin: v })), v === 'location' && !me && ask())}
                    className={`rounded-xl px-3 py-1.5 text-xs font-semibold ${plan.origin === v ? 'bg-forest text-white' : 'bg-white ring-1 ring-ink/15'}`}
                  >
                    {label}
                  </button>
                ))}
              </div>
              {plan.origin === 'address' && plan.method === 'drop_off' && (
                <select value={plan.address_id} onChange={(e) => setPlan((p) => ({ ...p, address_id: e.target.value }))} className={`${selectClass()} max-w-md`} aria-label="Saved address">
                  <option value="">Choose…</option>
                  {addresses.map((a) => (
                    <option key={a.id} value={a.id}>
                      {a.display_label ?? 'Address'}: {a.formatted_address ?? a.street_address}
                    </option>
                  ))}
                </select>
              )}
              {plan.origin === 'location' && <p className="text-xs text-ink/60">{geo === 'asking' ? 'Finding you…' : geo === 'denied' ? 'Location is not available. Choose an address or area.' : me ? 'Using your location for this search only. It is not saved.' : ''}</p>}
              {plan.origin === 'area' && <input value={plan.area} onChange={(e) => setPlan((p) => ({ ...p, area: e.target.value }))} placeholder="e.g. Tejgaon or Gazipur" className={`${inputClass()} max-w-md`} aria-label="Area" />}
            </fieldset>

            <div aria-live="polite">
              {!suggestions ? (
                <Loading h="h-28" />
              ) : suggestions.suggestions?.length ? (
                <fieldset className="space-y-2">
                  <legend className="text-sm font-semibold text-ink">Centers that accept everything and are open that day</legend>
                  {suggestions.suggestions.map((c) => (
                    <label key={c.id} className={`flex cursor-pointer gap-3 rounded-xl p-3 text-sm ring-1 ${String(plan.recycling_center_id) === String(c.id) ? 'bg-sage-50 ring-forest' : 'ring-ink/15'}`}>
                      <input type="radio" name="center" value={c.id} checked={String(plan.recycling_center_id) === String(c.id)} onChange={() => setPlan((p) => ({ ...p, recycling_center_id: c.id }))} className="mt-1 accent-forest" />
                      <span className="min-w-0">
                        <span className="font-semibold text-forest">{c.name}</span>
                        <span className="block text-xs text-ink/65">{c.location_text}</span>
                        <span className="block text-xs text-ink/75">{c.reason}</span>
                      </span>
                    </label>
                  ))}
                  <p className="text-[11px] text-ink/50">{suggestions.note}</p>
                </fieldset>
              ) : (
                <div className="space-y-2 rounded-xl bg-[#FDF3E1] p-3 text-sm text-[#7A4A05]">
                  <p className="font-semibold">No center takes all of these on that day.</p>
                  {suggestions.by_material?.length > 0 && (
                    <ul className="space-y-1 text-xs">
                      {suggestions.by_material.map((m) => (
                        <li key={m.index}>
                          <span className="font-semibold">{m.material}:</span> {m.center ? `${m.center.name} (${m.center.reason})` : 'no open center nearby'}
                        </li>
                      ))}
                    </ul>
                  )}
                  {suggestions.can_split && <p className="text-xs">Try another day, or send the materials in separate submissions (one per center).</p>}
                </div>
              )}
            </div>
            <FormError message={error} />
            <div className="flex flex-wrap justify-between gap-2">
              <button type="button" className="btn-outline px-5 py-2.5 text-sm" onClick={() => setStep(0)}>
                Back
              </button>
              <button type="button" className="btn-primary px-6 py-2.5 text-sm" disabled={!plan.recycling_center_id || (plan.method === 'pickup' && (!plan.address_id || !plan.pickup_time_slot_id))} onClick={() => setStep(2)}>
                Next: check and send
              </button>
            </div>
          </section>
        )}

        {catalog && step === 2 && (
          <section className={`${panel} space-y-4 p-5`} aria-labelledby="chk-h">
            <h2 id="chk-h" className="font-serif text-xl text-forest">
              Check and send
            </h2>
            <dl className="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[160px_minmax(0,1fr)]">
              <dt className="text-ink/55">Center</dt>
              <dd className="font-semibold">{chosen?.name ?? 'Chosen center'}</dd>
              <dt className="text-ink/55">How</dt>
              <dd>{plan.method === 'pickup' ? 'EcoCycle picks it up' : 'I bring it to the center'}</dd>
              <dt className="text-ink/55">Day</dt>
              <dd>{plan.planned_date}</dd>
            </dl>
            <ul className="divide-y divide-ink/10 text-sm">
              {rows
                .filter((r) => r.waste_category_id)
                .map((r) => {
                  const cat = categories.find((c) => String(c.id) === String(r.waste_category_id))
                  const item = cat?.items?.find((i) => String(i.id) === String(r.waste_item_id))
                  return (
                    <li key={r.key} className="flex flex-wrap justify-between gap-2 py-2">
                      <span className="font-semibold">{item ? `${cat.name} · ${item.name}` : cat?.name}</span>
                      <span className="text-ink/70">
                        {r.estimated_quantity} {UNITS.find((u) => u.value === r.estimated_unit)?.label} · {r.photos.length} photo(s)
                      </span>
                    </li>
                  )
                })}
            </ul>
            <label className="block text-sm font-semibold text-ink">
              Note for the center (optional)
              <textarea rows={2} maxLength={1000} value={plan.notes} onChange={(e) => setPlan((p) => ({ ...p, notes: e.target.value }))} className={`${inputClass()} mt-1`} />
            </label>
            <p className="text-xs text-ink/60">Your quantities are estimates. The center weighs everything and decides the grade. You can change or cancel until the center accepts it.</p>
            <FormError message={error} />
            <div className="flex flex-wrap justify-between gap-2">
              <button type="button" className="btn-outline px-5 py-2.5 text-sm" onClick={() => setStep(1)}>
                Back
              </button>
              <button type="button" className="btn-primary px-6 py-2.5 text-sm" disabled={busy} onClick={send}>
                {busy ? 'Sending…' : 'Send to the center'}
              </button>
            </div>
          </section>
        )}
      </div>
    </DashboardShell>
  )
}
