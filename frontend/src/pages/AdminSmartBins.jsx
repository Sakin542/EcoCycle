import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { adminCreateSmartBin, adminSmartBinMap, adminSmartBinNearbyCheck, adminSmartBins, adminSmartBinSummary, adminUpdateSmartBin, isDemoMode, listWasteCategories } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BIN_STATUSES, BIN_TYPES, BinsMap, BinStatusBadge, CONDITIONS, ConditionBadge, LastUpdated, LevelBar, patchBins, useBinLive } from '../components/bins/binKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import LocationPicker from '../components/map/LocationPicker'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

const errorList = (err) => {
  const fields = Object.values(err?.fields || {})
  return fields.length ? fields : [err?.message || 'Something went wrong.']
}

/** Add or edit a bin: details, capacity and its own location picked on the map (inside Bangladesh). */
export function BinForm({ bin, categories, onSaved, onCancel }) {
  const toast = useToast()
  const [f, setF] = useState(() => ({
    bin_code: bin?.bin_code ?? '',
    name: bin?.name ?? '',
    bin_type: bin?.bin_type ?? 'street',
    waste_category_id: bin?.category?.id ?? '',
    capacity: bin?.capacity_litres ?? '',
    division: bin?.division ?? '',
    district: bin?.district ?? '',
    upazila: bin?.upazila ?? '',
    area: bin?.area ?? '',
    location_note: bin?.location_note ?? '',
    manufacturer: bin?.manufacturer ?? '',
    model: bin?.model ?? '',
    serial_number: bin?.serial_number ?? '',
    installed_at: bin?.installed_at ?? '',
    notes: bin?.notes ?? '',
  }))
  const [point, setPoint] = useState(bin ? { lat: bin.latitude, lng: bin.longitude } : null)
  const [photo, setPhoto] = useState(null)
  const [nearby, setNearby] = useState([])
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }))

  // The 20 m warning while choosing the place (never blocks).
  useEffect(() => {
    if (!point) return setNearby([])
    let live = true
    const t = setTimeout(() => {
      adminSmartBinNearbyCheck({ latitude: point.lat, longitude: point.lng, ignore_id: bin?.id })
        .then((d) => live && setNearby(d.warnings))
        .catch(() => live && setNearby([]))
    }, 300)
    return () => {
      live = false
      clearTimeout(t)
    }
  }, [point, bin?.id])

  const submit = async (e) => {
    e.preventDefault()
    if (!point) return setErrors(['Pick the bin’s place on the map.'])
    setBusy(true)
    setErrors([])
    try {
      const fields = Object.fromEntries(Object.entries({ ...f, latitude: point.lat, longitude: point.lng }).map(([k, v]) => [k, v === '' ? null : v]))
      const res = bin ? await adminUpdateSmartBin(bin.id, fields, photo) : await adminCreateSmartBin(fields, photo)
      toast(bin ? 'Bin updated' : `Bin ${res.data.bin_code} registered`)
      ;(res.meta?.warnings ?? []).forEach((w) => toast(w))
      onSaved(res.data)
    } catch (err) {
      setErrors(errorList(err))
    } finally {
      setBusy(false)
    }
  }

  const field = (k, label, props = {}) => (
    <label className="block text-xs font-semibold text-ink/70">
      {label}
      <input value={f[k]} onChange={(e) => set(k, e.target.value)} className={`${inputClass()} mt-1`} {...props} />
    </label>
  )

  return (
    <form onSubmit={submit} className={`${panel} grid grid-cols-1 gap-4 p-4 sm:p-5 lg:grid-cols-2`} aria-label={bin ? `Edit ${bin.bin_code}` : 'Register a bin'}>
      <div className="space-y-3">
        <h2 className="font-serif text-2xl text-forest">{bin ? `Edit ${bin.bin_code}` : 'Register a bin'}</h2>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          {field('bin_code', 'Bin code', { placeholder: 'Empty = next free code', maxLength: 30 })}
          {field('name', 'Name', { placeholder: 'e.g. Road 27 market bin', maxLength: 120 })}
          <label className="block text-xs font-semibold text-ink/70">
            Type *
            <select value={f.bin_type} onChange={(e) => set('bin_type', e.target.value)} className={`${inputClass()} mt-1`}>
              {BIN_TYPES.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
          </label>
          <label className="block text-xs font-semibold text-ink/70">
            Waste category
            <select value={f.waste_category_id} onChange={(e) => set('waste_category_id', e.target.value)} className={`${inputClass()} mt-1`}>
              <option value="">Mixed</option>
              {categories.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          {field('capacity', 'Capacity (litres) *', { type: 'number', min: 1, step: 1, required: true })}
          {field('installed_at', 'Installed on', { type: 'date' })}
        </div>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          {field('division', 'Division')}
          {field('district', 'District *', { required: true })}
          {field('upazila', 'Upazila')}
          {field('area', 'Area')}
        </div>
        {field('location_note', 'Where exactly', { placeholder: 'e.g. by the mosque gate', maxLength: 255 })}
        <details className="rounded-xl bg-ink/[0.03] p-3 text-sm">
          <summary className="cursor-pointer text-xs font-semibold text-ink/70">Make, model, serial number, photo and notes</summary>
          <div className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
            {field('manufacturer', 'Manufacturer')}
            {field('model', 'Model')}
            {field('serial_number', 'Serial number')}
          </div>
          <label className="mt-2 block text-xs font-semibold text-ink/70">
            Photo
            <input type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
          </label>
          <label className="mt-2 block text-xs font-semibold text-ink/70">
            Notes
            <textarea value={f.notes} onChange={(e) => set('notes', e.target.value)} rows={2} maxLength={2000} className={`${inputClass()} mt-1`} />
          </label>
        </details>
      </div>
      <div className="space-y-2">
        <p className="text-xs font-semibold text-ink/70">Location * (click the map or drag the pin)</p>
        <LocationPicker value={point} onChange={setPoint} height={320} />
        <p className="text-xs text-ink/55">{point ? `${point.lat.toFixed(6)}, ${point.lng.toFixed(6)}` : 'No place chosen yet.'} The bin’s own location; never a resident’s address.</p>
        {nearby.length > 0 && (
          <ul className="space-y-1 rounded-xl bg-[#FCEFD9] p-3 text-xs text-[#6E3B08]" role="status">
            {nearby.map((w) => (
              <li key={w}>⚠ {w}</li>
            ))}
          </ul>
        )}
        {errors.length > 0 && (
          <ul className="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
            {errors.map((x) => (
              <li key={x}>{x}</li>
            ))}
          </ul>
        )}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
            Cancel
          </button>
          <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
            {busy ? 'Saving…' : bin ? 'Save changes' : 'Register bin'}
          </button>
        </div>
      </div>
    </form>
  )
}

const CARDS = [
  ['total', 'Bins', null],
  ['needs_emptying', 'Need emptying', { needs_emptying: 1 }],
  ['overflowing', 'Overflowing', { condition: 'overflowing' }],
  ['almost_full', 'Almost full', { condition: 'almost_full' }],
  ['open_problems', 'Open problems', { open_problems: 1 }],
  ['maintenance', 'In maintenance', { status: 'maintenance' }],
  ['no_reading', 'No reading yet', null],
  ['archived', 'Archived', { archived: 'only' }],
]

const emptyFilters = { search: '', status: '', condition: '', bin_type: '', waste_category_id: '', area: '', needs_emptying: '', open_problems: '', archived: '' }

/** /admin/smart-bins (STEP 14): summary, list and map, filters, register and edit. */
export default function AdminSmartBins() {
  const { user } = useAuth()
  const navigate = useNavigate()
  const canManage = hasPermission(user, 'smart-bins.manage')
  const [view, setView] = useState('list')
  const [filters, setFilters] = useState(emptyFilters)
  const [term, setTerm] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [mapBins, setMapBins] = useState(null)
  const [summary, setSummary] = useState(null)
  const [categories, setCategories] = useState([])
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null) // null | 'new' | bin
  const [tick, setTick] = useState(0)
  const setFilter = (k, v) => setFilters((x) => ({ ...x, [k]: v }))

  useEffect(() => {
    const t = setTimeout(() => setTerm(filters.search.trim()), 300)
    return () => clearTimeout(t)
  }, [filters.search])
  const params = { ...filters, search: term }
  const key = JSON.stringify(params)
  useEffect(() => setPage(1), [key])

  useEffect(() => {
    if (isDemoMode || !canManage) return
    listWasteCategories({ per_page: 100 })
      .then((r) => setCategories(r.data ?? []))
      .catch(() => setCategories([]))
  }, [canManage])
  const loadSummary = useCallback(() => adminSmartBinSummary().then(setSummary).catch(() => {}), [])
  useEffect(() => {
    if (!isDemoMode && canManage) loadSummary()
  }, [canManage, loadSummary, tick])

  useEffect(() => {
    if (isDemoMode || !canManage) return
    let live = true
    const p = JSON.parse(key)
    const req = view === 'map' ? adminSmartBinMap(p).then((d) => live && setMapBins(d)) : adminSmartBins({ ...p, page, per_page: 15 }).then((r) => live && setResult(r))
    req.then(() => live && setError('')).catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [key, page, view, canManage, tick])

  // Live: patch rows at once; reload the cards (and the list when a bin appears or leaves).
  useBinLive((e) => {
    setResult((r) => (r ? { ...r, data: patchBins(r.data, e) } : r))
    setMapBins((m) => patchBins(m, e))
    loadSummary()
    if (e.parts.includes('archive') || !(result?.data ?? []).some((b) => b.id === e.bin_id)) setTick((t) => t + 1)
  })

  if (!canManage) {
    return (
      <DashboardShell active="Smart Bins">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the smart bin management permission for this page.</p>
      </DashboardShell>
    )
  }

  const bins = result?.data
  return (
    <DashboardShell active="Smart Bins">
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Smart bins</h1>
          <p className="mt-1 text-sm text-ink/70">Fill levels entered by collectors and staff, updated live. No sensors.</p>
        </div>
        {!editing && (
          <button type="button" onClick={() => setEditing('new')} className="btn-primary px-4 py-2 text-xs">
            Register a bin
          </button>
        )}
      </div>

      {editing && (
        <div className="mb-5">
          <BinForm
            key={editing === 'new' ? 'new' : editing.id}
            bin={editing === 'new' ? null : editing}
            categories={categories}
            onCancel={() => setEditing(null)}
            onSaved={() => {
              setEditing(null)
              setTick((t) => t + 1)
            }}
          />
        </div>
      )}

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Smart bins need the EcoCycle API.</p>
      ) : (
        <>
          <dl className="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-8">
            {CARDS.map(([k, label, filter]) => (
              <button
                key={k}
                type="button"
                disabled={!filter}
                onClick={() => filter && setFilters({ ...emptyFilters, ...Object.fromEntries(Object.entries(filter).map(([a, b]) => [a, String(b)])) })}
                className={`${panel} p-3 text-left transition enabled:hover:ring-forest/30`}
              >
                <dd className="font-serif text-2xl tabular-nums text-forest">{summary ? summary[k] : '–'}</dd>
                <dt className="text-[11px] text-ink/60">{label}</dt>
              </button>
            ))}
          </dl>

          <div className={`${panel} mb-4 grid grid-cols-2 gap-2 p-3 md:grid-cols-4 xl:grid-cols-[1.4fr_repeat(6,1fr)_auto]`}>
            <input value={filters.search} onChange={(e) => setFilter('search', e.target.value)} placeholder="Code, name or place" aria-label="Search" className={`${inputClass()} col-span-2 md:col-span-1`} />
            <input value={filters.area} onChange={(e) => setFilter('area', e.target.value)} placeholder="District or area" aria-label="Area" className={inputClass()} />
            <select value={filters.condition} onChange={(e) => setFilter('condition', e.target.value)} aria-label="Condition" className={inputClass()}>
              <option value="">Any condition</option>
              {Object.entries(CONDITIONS).map(([v, c]) => (
                <option key={v} value={v}>
                  {c.label}
                </option>
              ))}
            </select>
            <select value={filters.status} onChange={(e) => setFilter('status', e.target.value)} aria-label="Status" className={inputClass()}>
              <option value="">Any status</option>
              {BIN_STATUSES.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
            <select value={filters.bin_type} onChange={(e) => setFilter('bin_type', e.target.value)} aria-label="Type" className={inputClass()}>
              <option value="">Any type</option>
              {BIN_TYPES.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
            <select value={filters.waste_category_id} onChange={(e) => setFilter('waste_category_id', e.target.value)} aria-label="Category" className={inputClass()}>
              <option value="">Any category</option>
              {categories.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
            <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
              <input type="checkbox" checked={filters.needs_emptying === '1'} onChange={(e) => setFilter('needs_emptying', e.target.checked ? '1' : '')} /> Needs emptying
            </label>
            <div className="col-span-2 flex items-center justify-end gap-1 rounded-full bg-ink/[0.04] p-1 md:col-span-1" role="tablist" aria-label="View">
              {[
                ['list', 'List'],
                ['map', 'Map'],
              ].map(([v, l]) => (
                <button key={v} type="button" role="tab" aria-selected={view === v} onClick={() => setView(v)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${view === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                  {l}
                </button>
              ))}
            </div>
          </div>
          {JSON.stringify(filters) !== JSON.stringify(emptyFilters) && (
            <button type="button" onClick={() => setFilters(emptyFilters)} className="mb-3 text-xs font-semibold text-forest underline">
              Clear filters
            </button>
          )}

          {error ? (
            <FormError message={error} />
          ) : view === 'map' ? (
            !mapBins ? (
              <div className={`${panel} h-[480px] animate-pulse`} aria-busy="true" />
            ) : (
              <section className={`${panel} overflow-hidden`} aria-label="Map of bins">
                <div className="h-[520px]">
                  <BinsMap bins={mapBins} onSelect={(id) => navigate(`/admin/smart-bins/${id}`)} />
                </div>
                <p className="p-3 text-xs text-ink/60">
                  {mapBins.length} bins. Pins show the condition with a symbol: ✓ normal · ◔ almost full · ◕ full · ⚠ overflowing · grey = maintenance or inactive.
                </p>
              </section>
            )
          ) : !bins ? (
            <div className={`${panel} h-[320px] animate-pulse`} aria-busy="true" />
          ) : bins.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No bins match these filters.</p>
          ) : (
            <>
              <ul className="space-y-2">
                {bins.map((b) => (
                  <li key={b.id} className={`${panel} grid grid-cols-1 gap-3 p-4 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,330px)] md:items-center`}>
                    <Link to={`/admin/smart-bins/${b.id}`} className="min-w-0">
                      <p className="text-xs font-semibold text-ink/50">
                        {b.bin_code} · {b.bin_type_label}
                        {b.category && ` · ${b.category.name}`}
                      </p>
                      <p className="truncate font-semibold text-forest">{b.name || b.bin_code}</p>
                      <p className="truncate text-xs text-ink/60">{b.location_text || '—'}</p>
                    </Link>
                    <div>
                      <LevelBar bin={b} />
                      <LastUpdated bin={b} className="mt-1 text-[11px] text-ink/55" />
                    </div>
                    <div className="flex flex-wrap items-center gap-2 md:justify-end">
                      <ConditionBadge condition={b.condition} />
                      <BinStatusBadge status={b.status} label={b.status_label} />
                      {b.open_problems_count > 0 && <span className="rounded-full bg-red-50 px-2 py-1 text-[11px] font-semibold text-red-800 ring-1 ring-red-200">⚑ {b.open_problems_count} problem{b.open_problems_count > 1 ? 's' : ''}</span>}
                      {b.archived && <span className="rounded-full bg-ink/[0.08] px-2 py-1 text-[11px] font-semibold text-ink/60">Archived</span>}
                      <button type="button" onClick={() => setEditing(b)} className="btn-outline px-3 py-1 text-[11px]">
                        Edit
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
              {result.meta?.pagination && <Pager pagination={result.meta.pagination} onPage={setPage} />}
            </>
          )}
        </>
      )}
    </DashboardShell>
  )
}
