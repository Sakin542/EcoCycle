import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { listWasteCategories, publicCenters } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import { CentersMap, Empty, Loading, MaterialsList, NextOpen, OpenBadge, OperatingBadge, RatingSummary, distanceText, selectClass, usePosition } from '../components/centers/centerKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useLiveVersion } from '../live'

/**
 * STEP 17: verified recycling centers near the resident: list + map, search, area, material,
 * "open now", minimum rating and distance (worked out on the server). Live: any center change
 * (hours, status, a new review) refreshes the list.
 */
export default function RecyclingCenters() {
  const live = useLiveVersion(['centers'], { staff: true })
  const { me, state, ask, clear } = usePosition()
  const [categories, setCategories] = useState([])
  const [filters, setFilters] = useState({ search: '', area: '', waste_category_id: '', open_now: false, min_rating: '', radius_km: '25' })
  const [typed, setTyped] = useState({ search: '', area: '' })
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState(null)
  const [view, setView] = useState('list') // phone: list | map

  useEffect(() => {
    listWasteCategories({ per_page: 100 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
  }, [])
  // Typing waits a moment before searching.
  useEffect(() => {
    const t = setTimeout(() => setFilters((f) => ({ ...f, ...typed })), 350)
    return () => clearTimeout(t)
  }, [typed])

  useEffect(() => {
    let gone = false
    publicCenters({
      search: filters.search.trim(),
      area: filters.area.trim(),
      waste_category_id: filters.waste_category_id,
      open_now: filters.open_now ? 1 : '',
      min_rating: filters.min_rating,
      ...(me ? { latitude: me.latitude, longitude: me.longitude, radius_km: filters.radius_km } : {}),
    })
      .then(({ data }) => !gone && (setRows(data), setError('')))
      .catch((e) => !gone && setError(e.message))
    return () => {
      gone = true
    }
  }, [filters, me, live])

  const set = (k, v) => setFilters((f) => ({ ...f, [k]: v }))
  const chosen = rows?.find((c) => c.id === selected)

  return (
    <DashboardShell active="Recycling Centers">
      <div className="space-y-4">
        <header>
          <h1 className="font-serif text-3xl text-forest">Recycling centers</h1>
          <p className="text-sm text-ink/65">Verified centers that take sorted waste. Times are Bangladesh time.</p>
        </header>

        <section className={`${panel} grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6`} aria-label="Filters">
          <label className="text-xs font-semibold text-ink/70 lg:col-span-2">
            Search
            <input type="search" value={typed.search} onChange={(e) => setTyped((t) => ({ ...t, search: e.target.value }))} placeholder="Name or code" className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Area
            <input value={typed.area} onChange={(e) => setTyped((t) => ({ ...t, area: e.target.value }))} placeholder="e.g. Tejgaon" className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Material
            <select value={filters.waste_category_id} onChange={(e) => set('waste_category_id', e.target.value)} className={`${selectClass()} mt-1`}>
              <option value="">Any</option>
              {categories.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Rating
            <select value={filters.min_rating} onChange={(e) => set('min_rating', e.target.value)} className={`${selectClass()} mt-1`}>
              <option value="">Any</option>
              <option value="3">3★ and up</option>
              <option value="4">4★ and up</option>
            </select>
          </label>
          <div className="flex flex-col justify-end gap-2">
            <label className="flex items-center gap-2 text-sm font-semibold text-forest">
              <input type="checkbox" checked={filters.open_now} onChange={(e) => set('open_now', e.target.checked)} className="h-4 w-4 accent-forest" />
              Open now
            </label>
          </div>
          <div className="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-6">
            {me ? (
              <>
                <span className="text-sm text-ink/70">Sorted by distance from you.</span>
                <label className="text-xs font-semibold text-ink/70">
                  Within{' '}
                  <select value={filters.radius_km} onChange={(e) => set('radius_km', e.target.value)} className={`${selectClass()} ml-1 inline-block w-28 py-1.5`}>
                    {['5', '10', '25', '50', '100'].map((r) => (
                      <option key={r} value={r}>
                        {r} km
                      </option>
                    ))}
                  </select>
                </label>
                <button type="button" onClick={clear} className="text-xs font-semibold text-forest underline">
                  Stop using my location
                </button>
              </>
            ) : (
              <button type="button" onClick={ask} className="btn-outline px-4 py-2 text-xs" disabled={state === 'asking'}>
                {state === 'asking' ? 'Finding you…' : '⌖ Near me'}
              </button>
            )}
            {state === 'denied' && <span className="text-xs text-[#8A2414]">Location is not available. Search by area instead.</span>}
            <div className="ml-auto flex gap-1 lg:hidden" role="group" aria-label="Show">
              {['list', 'map'].map((v) => (
                <button key={v} type="button" aria-pressed={view === v} onClick={() => setView(v)} className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${view === v ? 'bg-forest text-white' : 'bg-white ring-1 ring-ink/15'}`}>
                  {v === 'list' ? 'List' : 'Map'}
                </button>
              ))}
            </div>
          </div>
        </section>

        <FormError message={error} />

        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
          <section aria-label="Centers" aria-live="polite" className={`${view === 'map' ? 'hidden lg:block' : ''} space-y-3`}>
            {!rows && !error && [0, 1, 2].map((i) => <Loading key={i} h="h-32" />)}
            {rows && rows.length === 0 && (
              <Empty title="No centers match">Try another area or material, a wider distance, or turn off “Open now”.</Empty>
            )}
            {rows?.map((c) => (
              <article key={c.id} className={`${panel} p-4 transition ${selected === c.id ? 'ring-2 ring-forest' : ''}`} onMouseEnter={() => setSelected(c.id)}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <h2 className="font-serif text-xl text-forest">
                      <Link to={`/recycling-centers/${c.id}`} className="hover:underline">
                        {c.name}
                      </Link>
                    </h2>
                    <p className="text-sm text-ink/65">{c.location_text}</p>
                  </div>
                  {distanceText(c.distance_m) && <span className="shrink-0 rounded-full bg-sage-50 px-2.5 py-1 text-xs font-semibold text-forest">{distanceText(c.distance_m)}</span>}
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-2">
                  {c.operating_status !== 'open' ? <OperatingBadge status={c.operating_status} /> : <OpenBadge open={c.open} />}
                  <NextOpen open={c.open} />
                  <RatingSummary rating={c.rating} compact />
                </div>
                {c.materials?.length > 0 && (
                  <div className="mt-3">
                    <MaterialsList materials={c.materials.slice(0, 4)} />
                  </div>
                )}
                <div className="mt-3 flex flex-wrap gap-3 text-xs font-semibold">
                  <Link to={`/recycling-centers/${c.id}`} className="text-forest underline">
                    Details and reviews
                  </Link>
                  {c.phone && (
                    <a href={`tel:${c.phone.replace(/\s/g, '')}`} className="text-forest underline">
                      Call {c.phone}
                    </a>
                  )}
                  {c.navigate_url && (
                    <a href={c.navigate_url} target="_blank" rel="noopener noreferrer" className="text-forest underline">
                      Directions ↗
                    </a>
                  )}
                </div>
              </article>
            ))}
          </section>

          <section aria-label="Map" className={`${view === 'list' ? 'hidden lg:block' : ''} ${panel} h-[70vh] overflow-hidden lg:sticky lg:top-4`}>
            <CentersMap centers={rows ?? []} selectedId={selected} onSelect={setSelected} me={me} />
            {chosen && (
              <p className="sr-only" aria-live="polite">
                Selected {chosen.name}
              </p>
            )}
          </section>
        </div>
      </div>
    </DashboardShell>
  )
}
