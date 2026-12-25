import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import {
  createMarketplaceListing, getBangladeshLocations, listAddresses, marketplaceListing, marketplaceMaterials, marketplaceMe, marketplaceReferencePrice, updateMarketplaceListing,
} from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Loading, MONEY_RE, SafetyNote, bdt, firstError, inputCls, labelCls, useBusy } from '../components/marketplace/mkKit'
import { useToast } from '../components/ui/Toast'

const KG_RE = /^\d{1,6}(\.\d{1,2})?$/
const MAX_PHOTOS = 6

/** "12.5" -> 1250n paisa. Whole numbers only, so a warning never depends on float rounding. */
function paisa(v) {
  const [a, b = ''] = String(v).split('.')
  return BigInt(a || '0') * 100n + BigInt((b + '00').slice(0, 2))
}

const todayPlus = (days) => {
  const d = new Date()
  d.setDate(d.getDate() + days)
  return d.toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' })
}

/**
 * /dashboard/marketplace/new and /dashboard/marketplace/listings/:id/edit (STEP 20). A sell listing
 * needs at least one photo (up to 6, cleaned on the server). Buy requests are only for verified
 * buyers (checked by the server too). The grade is the seller's estimate. Today's EcoCycle center
 * price is shown as a reference, with a warning (never a block) when the price is far above it.
 * The exact place never leaves the server: only the area and a point rounded to about 1 km.
 */
export default function MarketplaceListingForm() {
  const { id } = useParams()
  const editing = Boolean(id)
  const nav = useNavigate()
  const toast = useToast()
  const [me, setMe] = useState(null)
  const [materials, setMaterials] = useState([])
  const [tree, setTree] = useState([])
  const [addresses, setAddresses] = useState([])
  const [loaded, setLoaded] = useState(!editing)
  const [error, setError] = useState('')
  const [errors, setErrors] = useState({})
  const [photos, setPhotos] = useState([])
  const [ref, setRef] = useState(null)
  const [busy, run] = useBusy()
  const [f, setF] = useState({
    kind: 'sell', buy_as: '', waste_category_id: '', waste_item_id: '', expected_grade: '', title: '', description: '', quantity_kg: '', minimum_kg: '',
    price_per_kg: '', negotiable: true, place: 'pick', address_id: '', division: '', district: '', upazila: '', area: '', available_until: todayPlus(30),
  })

  useEffect(() => {
    marketplaceMe().then(setMe).catch(() => setMe({ can_post: false }))
    marketplaceMaterials().then(setMaterials).catch(() => {})
    getBangladeshLocations().then((t) => setTree(t.divisions ?? [])).catch(() => {})
    listAddresses().then((r) => setAddresses(r.data ?? r ?? [])).catch(() => {})
  }, [])
  useEffect(() => {
    if (!editing) return
    marketplaceListing(id).then((l) => {
      if (!l.is_own) return setError('You can only edit your own listings.')
      setF((x) => ({
        ...x, kind: l.kind, waste_category_id: String(l.category?.id ?? ''), waste_item_id: String(l.item?.id ?? ''), expected_grade: l.expected_grade ?? '', title: l.title,
        description: l.description ?? '', quantity_kg: l.quantity_kg, minimum_kg: l.minimum_kg ?? '', price_per_kg: l.price_per_kg ?? '', negotiable: l.negotiable,
        division: l.location.division ?? '', district: l.location.district ?? '', upazila: l.location.upazila ?? '', area: l.location.area ?? '', available_until: l.available_until ?? x.available_until,
      }))
      setLoaded(true)
    }).catch((e) => setError(e.status === 404 ? 'This listing is not available.' : firstError(e)))
  }, [editing, id])

  // Today's reference price for the chosen material and grade.
  useEffect(() => {
    if (!f.waste_category_id) return setRef(null)
    let on = true
    marketplaceReferencePrice({ waste_category_id: f.waste_category_id, waste_item_id: f.waste_item_id || undefined, grade: f.expected_grade || undefined })
      .then((r) => on && setRef(r)).catch(() => on && setRef(null))
    return () => {
      on = false
    }
  }, [f.waste_category_id, f.waste_item_id, f.expected_grade])

  const items = materials.find((m) => String(m.id) === f.waste_category_id)?.items ?? []
  const districts = tree.find((d) => d.name === f.division)?.districts ?? []
  const upazilas = districts.find((d) => d.name === f.district)?.upazilas ?? []
  const buyAs = useMemo(() => [
    ...(me?.buy_as?.organizations ?? []).map((o) => [`o:${o.id}`, o.name]),
    ...(me?.buy_as?.centers ?? []).map((c) => [`c:${c.id}`, `${c.name} (center)`]),
  ], [me])
  useEffect(() => {
    if (f.kind === 'buy' && !f.buy_as && buyAs.length) setF((x) => ({ ...x, buy_as: buyAs[0][0] }))
  }, [f.kind, f.buy_as, buyAs])

  const priceWarn = useMemo(() => {
    if (!ref?.price_per_kg || !MONEY_RE.test(f.price_per_kg) || f.kind !== 'sell') return false
    return paisa(f.price_per_kg) * 100n > paisa(ref.price_per_kg) * 150n
  }, [ref, f.price_per_kg, f.kind])

  const set = (k) => (e) => setF({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value })
  const err = (k) => errors[k]

  const validate = () => {
    const e = {}
    if (!f.waste_category_id) e.waste_category_id = 'Choose the material.'
    if (f.title.trim().length < 4) e.title = 'Write a short title (at least 4 characters).'
    if (!KG_RE.test(f.quantity_kg) || paisa(f.quantity_kg) === 0n) e.quantity_kg = 'Enter kg as a number with at most 2 decimals.'
    if (f.minimum_kg && !KG_RE.test(f.minimum_kg)) e.minimum_kg = 'Enter kg as a number with at most 2 decimals.'
    if (f.price_per_kg && !MONEY_RE.test(f.price_per_kg)) e.price_per_kg = 'Enter the price per kg in BDT with at most 2 decimals.'
    if (f.place === 'address' ? !f.address_id : !f.division || !f.district) e.district = 'Choose the division and district (or one of your addresses).'
    if (!editing && f.kind === 'sell' && photos.length === 0) e.photos = 'A sell listing needs at least one photo.'
    if (f.kind === 'buy' && !f.buy_as) e.buy_as = 'Only verified recyclers and centers can post buyer requests.'
    return e
  }

  const submit = (publish) => (ev) => {
    ev.preventDefault()
    const e = validate()
    setErrors(e)
    if (Object.keys(e).length) return
    const body = {
      waste_category_id: f.waste_category_id, waste_item_id: f.waste_item_id || null, expected_grade: f.expected_grade || null, title: f.title.trim(),
      description: f.description.trim() || null, quantity_kg: f.quantity_kg, minimum_kg: f.minimum_kg || null, price_per_kg: f.price_per_kg || null,
      negotiable: f.negotiable, available_until: f.available_until || undefined,
    }
    if (f.place === 'address') body.address_id = f.address_id
    else Object.assign(body, { division: f.division, district: f.district, upazila: f.upazila || null, area: f.area.trim() || null })
    if (!editing) {
      body.kind = f.kind
      body.publish = publish
      if (f.kind === 'buy') {
        const [t, v] = f.buy_as.split(':')
        body[t === 'o' ? 'organization_id' : 'recycling_center_id'] = v
      }
    }
    run(() => (editing ? updateMarketplaceListing(id, body) : createMarketplaceListing(body, photos))
      .then((l) => {
        toast(l.status === 'in_review' ? 'We are checking your post. It becomes visible once it is checked.' : editing ? 'Saved.' : publish ? 'Published.' : 'Saved as a draft.')
        nav(`/dashboard/marketplace/listings/${l.id}`)
      })
      .catch((x) => {
        setErrors(x.fields ?? {})
        toast(firstError(x), 'error')
      }))
  }

  const addPhotos = (e) => {
    const list = [...e.target.files].filter((p) => /^image\/(jpeg|png|webp)$/.test(p.type))
    setPhotos((p) => [...p, ...list].slice(0, MAX_PHOTOS))
    e.target.value = ''
  }

  if (me && me.can_post === false) {
    return <DashboardShell active="Marketplace"><p className={`${panel} p-6 text-sm`}>You cannot post right now{me.suspended_until ? ' because your marketplace access is paused' : ''}. <Link to="/dashboard/marketplace" className="text-forest underline">Back to the marketplace</Link></p></DashboardShell>
  }

  return (
    <DashboardShell active="Marketplace">
      <Link to={editing ? `/dashboard/marketplace/listings/${id}` : '/dashboard/marketplace'} className="text-sm text-forest underline">← {editing ? 'Back to the listing' : 'Marketplace'}</Link>
      <h1 className="mt-2 font-serif text-4xl text-forest">{editing ? 'Edit listing' : 'Post a listing'}</h1>
      {error ? <div className="mt-4"><FormError message={error} /></div> : !loaded || !me ? <div className="mt-4"><Loading h="h-96" /></div> : (
        <form onSubmit={submit(true)} noValidate className="mt-4 grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            {!editing && (
              <fieldset className={`${panel} p-5`}>
                <legend className="sr-only">What are you posting?</legend>
                <p className={labelCls}>What are you posting?</p>
                <div className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                  {[['sell', 'Material for sale', 'Anyone can sell sorted recyclables.'], ['buy', 'Buyer request', me.can_buy ? 'Ask sellers for a material you buy.' : 'For verified recyclers and centers only.']].map(([k, t, d]) => (
                    <label key={k} className={`flex cursor-pointer gap-3 rounded-xl p-3 ring-1 ${f.kind === k ? 'bg-sage-50 ring-forest' : 'ring-ink/10'} ${k === 'buy' && !me.can_buy ? 'cursor-not-allowed opacity-60' : ''}`}>
                      <input type="radio" name="kind" value={k} checked={f.kind === k} disabled={k === 'buy' && !me.can_buy} onChange={set('kind')} className="mt-1" />
                      <span><span className="block font-semibold">{t}</span><span className="text-xs text-ink/60">{d}</span></span>
                    </label>
                  ))}
                </div>
                {!me.can_buy && <p className="mt-2 text-xs text-ink/60">Want to post buyer requests? <Link to="/dashboard/marketplace/organization" className="text-forest underline">Apply to become a verified buyer</Link>.</p>}
                {f.kind === 'buy' && buyAs.length > 0 && (
                  <label className={`${labelCls} mt-3`}>Buying as
                    <select value={f.buy_as} onChange={set('buy_as')} className={inputCls}>{buyAs.map(([v, n]) => <option key={v} value={v}>{n}</option>)}</select>
                  </label>
                )}
                {err('buy_as') && <p className="mt-1 text-xs text-[#8A2414]">{err('buy_as')}</p>}
              </fieldset>
            )}

            <section className={`${panel} space-y-4 p-5`} aria-label="Material">
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label className={labelCls}>Material
                  <select value={f.waste_category_id} onChange={(e) => setF({ ...f, waste_category_id: e.target.value, waste_item_id: '' })} className={inputCls} aria-invalid={!!err('waste_category_id')}>
                    <option value="">Choose…</option>{materials.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
                  </select>
                  {err('waste_category_id') && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{err('waste_category_id')}</span>}
                </label>
                <label className={labelCls}>Item (optional)
                  <select value={f.waste_item_id} onChange={set('waste_item_id')} disabled={!items.length} className={inputCls}><option value="">Any</option>{items.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}</select>
                </label>
                <label className={labelCls}>Grade (your estimate)
                  <select value={f.expected_grade} onChange={set('expected_grade')} className={inputCls}><option value="">Not sure</option><option>A</option><option>B</option><option>C</option></select>
                </label>
              </div>
              <p className="text-xs text-ink/55">Hazardous, medical and electronic waste cannot be listed. The grade is only your estimate, not an official grade.</p>
              <label className={labelCls}>Title
                <input value={f.title} onChange={set('title')} maxLength={120} className={inputCls} placeholder="Clean PET bottles, sorted" aria-invalid={!!err('title')} />
                {err('title') && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{err('title')}</span>}
              </label>
              <label className={labelCls}>Description (optional)
                <textarea value={f.description} onChange={set('description')} maxLength={2000} rows={4} className={inputCls} placeholder="How it is sorted, packed and stored." />
                <span className="mt-1 block text-right text-xs font-normal text-ink/50">{f.description.length}/2000</span>
              </label>
              <p className="text-xs text-ink/55">Do not write phone numbers, emails, links or payment requests. Posts are checked automatically before they are shown.</p>
            </section>

            <section className={`${panel} space-y-4 p-5`} aria-label="Quantity and price">
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label className={labelCls}>{f.kind === 'buy' ? 'Kg wanted' : 'Kg available'}
                  <input inputMode="decimal" value={f.quantity_kg} onChange={set('quantity_kg')} className={inputCls} aria-invalid={!!err('quantity_kg')} />
                  {err('quantity_kg') && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{err('quantity_kg')}</span>}
                </label>
                <label className={labelCls}>Minimum per order (kg)
                  <input inputMode="decimal" value={f.minimum_kg} onChange={set('minimum_kg')} className={inputCls} placeholder="Optional" />
                  {err('minimum_kg') && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{err('minimum_kg')}</span>}
                </label>
                <label className={labelCls}>Price per kg (৳)
                  <input inputMode="decimal" value={f.price_per_kg} onChange={set('price_per_kg')} className={inputCls} placeholder="Empty = open to offers" aria-describedby="ref-price" />
                  {err('price_per_kg') && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{err('price_per_kg')}</span>}
                </label>
              </div>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.negotiable} onChange={set('negotiable')} />The price can be discussed</label>
              <div id="ref-price" aria-live="polite">
                {ref ? <p className="text-xs text-ink/60">Today&apos;s EcoCycle center price: {bdt(ref.price_per_kg)}/kg for grade {ref.grade}{ref.is_sample ? ' (example price)' : ''}. A reference only; you choose your price.</p>
                  : f.waste_category_id && <p className="text-xs text-ink/50">No EcoCycle center price for this material today.</p>}
                {priceWarn && <p className="mt-2 rounded-lg bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]"><span aria-hidden="true">⚠ </span>Your price is more than 50% above today&apos;s center price. You can still post it, but buyers may skip it.</p>}
              </div>
              <label className={`${labelCls} sm:w-1/2`}>Available until
                <input type="date" value={f.available_until} min={todayPlus(0)} max={todayPlus(30)} onChange={set('available_until')} className={inputCls} />
                <span className="mt-1 block text-xs font-normal text-ink/55">At most 30 days. You can renew it later.</span>
              </label>
            </section>

            <fieldset className={`${panel} space-y-3 p-5`}>
              <legend className="sr-only">Where</legend>
              <p className={labelCls}>Where is it?</p>
              <div className="flex flex-wrap gap-4 text-sm">
                <label className="flex items-center gap-2"><input type="radio" name="place" value="pick" checked={f.place === 'pick'} onChange={set('place')} />Choose the area</label>
                <label className="flex items-center gap-2"><input type="radio" name="place" value="address" checked={f.place === 'address'} onChange={set('place')} disabled={!addresses.length} />Use one of my addresses</label>
              </div>
              {f.place === 'address' ? (
                <label className={labelCls}>Address
                  <select value={f.address_id} onChange={set('address_id')} className={inputCls}><option value="">Choose…</option>{addresses.map((a) => <option key={a.id} value={a.id}>{a.display_label ?? a.label ?? 'Address'} · {[a.area, a.district].filter(Boolean).join(', ')}</option>)}</select>
                </label>
              ) : (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <label className={labelCls}>Division
                    <select value={f.division} onChange={(e) => setF({ ...f, division: e.target.value, district: '', upazila: '' })} className={inputCls}><option value="">Choose…</option>{tree.map((d) => <option key={d.name}>{d.name}</option>)}</select>
                  </label>
                  <label className={labelCls}>District
                    <select value={f.district} onChange={(e) => setF({ ...f, district: e.target.value, upazila: '' })} disabled={!f.division} className={inputCls}><option value="">Choose…</option>{districts.map((d) => <option key={d.name}>{d.name}</option>)}</select>
                  </label>
                  <label className={labelCls}>Upazila (optional)
                    <select value={f.upazila} onChange={set('upazila')} disabled={!upazilas.length} className={inputCls}><option value="">Any</option>{upazilas.map((u) => <option key={u.name}>{u.name}</option>)}</select>
                  </label>
                  <label className={labelCls}>Area (optional)<input value={f.area} onChange={set('area')} maxLength={120} className={inputCls} placeholder="Mirpur 10" /></label>
                </div>
              )}
              {err('district') && <p className="text-xs text-[#8A2414]">{err('district')}</p>}
              <p className="text-xs text-ink/55">Others see only the area and a point about 1 km away. The exact address is shared only after an order is accepted.</p>
            </fieldset>
          </div>

          <aside className="space-y-4">
            {!editing && (
              <section className={`${panel} p-5`} aria-label="Photos">
                <p className={labelCls}>Photos {f.kind === 'sell' ? '(at least 1)' : '(optional)'}</p>
                <p className="text-xs text-ink/55">Up to {MAX_PHOTOS}. Location data is removed from photos. Only signed-in members can see them.</p>
                <ul className="mt-3 grid grid-cols-3 gap-2">
                  {photos.map((p, i) => (
                    <li key={`${p.name}-${i}`} className="relative">
                      <img src={URL.createObjectURL(p)} alt={`New photo ${i + 1}`} className="aspect-square w-full rounded-lg object-cover" onLoad={(e) => URL.revokeObjectURL(e.currentTarget.src)} />
                      <button type="button" onClick={() => setPhotos(photos.filter((_, j) => j !== i))} aria-label={`Remove photo ${i + 1}`} className="absolute -right-1 -top-1 grid h-6 w-6 place-items-center rounded-full bg-white text-sm shadow ring-1 ring-ink/10">×</button>
                    </li>
                  ))}
                  {photos.length < MAX_PHOTOS && (
                    <li><label className="grid aspect-square cursor-pointer place-items-center rounded-lg border-2 border-dashed border-ink/15 text-center text-xs text-ink/60 hover:border-forest focus-within:ring-2 focus-within:ring-forest">
                      <span><span aria-hidden="true" className="block text-2xl">＋</span>Add photo</span>
                      <input type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={addPhotos} className="sr-only" />
                    </label></li>
                  )}
                </ul>
                {err('photos') && <p className="mt-2 text-xs text-[#8A2414]">{err('photos')}</p>}
              </section>
            )}
            {editing && <p className={`${panel} p-4 text-xs text-ink/60`}>Add or remove photos on the listing page.</p>}
            <SafetyNote />
            <div className={`${panel} space-y-2 p-5`}>
              <button type="submit" disabled={busy} className="btn-primary w-full py-2.5 text-sm">{busy ? 'Saving…' : editing ? 'Save changes' : 'Publish'}</button>
              {!editing && <button type="button" disabled={busy} onClick={submit(false)} className="btn-outline w-full py-2.5 text-sm">Save as draft</button>}
              <p className="text-xs text-ink/55">Buyer and seller pay each other directly. EcoCycle does not handle this payment.</p>
            </div>
          </aside>
        </form>
      )}
    </DashboardShell>
  )
}
