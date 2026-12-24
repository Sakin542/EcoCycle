import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { isDemoMode, listCollectionHistory, listWasteCategories } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import { Badge, REQUEST_STATUSES, REQUEST_TYPES } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate } from '../components/reports/reportKit'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

const EMPTY = { status: '', request_type: '', waste_category_id: '', from: '', to: '', area: '' }

/** /dashboard/collection-history: the resident's own pickups, with search and filters. */
export default function CollectionHistory() {
  const navigate = useNavigate()
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState(EMPTY)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [categories, setCategories] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, filters])
  useEffect(() => {
    if (!isDemoMode) listWasteCategories({ per_page: 50 }).then(({ data }) => setCategories(data)).catch(() => {})
  }, [])

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'])
  const load = useCallback(async () => {
    try {
      setResult(await listCollectionHistory({ search: term, ...filters, page, per_page: 15 }))
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [term, filters, page, liveV])
  useEffect(() => {
    if (!isDemoMode) load()
  }, [load])

  const setFilter = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const rows = result?.data
  const select = `${inputClass()} sm:w-auto`

  return (
    <DashboardShell active="Collection History">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Collection history</h1>
          <p className="mt-1 text-sm text-ink/70">Every pickup you booked, what was collected, and where each one stands.</p>
        </div>
        <Link to="/dashboard/request-collection" className="btn-primary px-5 py-2.5 text-sm">
          Request a pickup
        </Link>
      </div>

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[200px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Reference or description" aria-label="Search pickups" className={`${inputClass()} pl-9`} />
        </div>
        {[
          ['status', 'Any status', REQUEST_STATUSES],
          ['request_type', 'All types', REQUEST_TYPES],
        ].map(([key, any, options]) => (
          <select key={key} value={filters[key]} onChange={setFilter(key)} className={select} aria-label={any}>
            <option value="">{any}</option>
            {options.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        ))}
        <select value={filters.waste_category_id} onChange={setFilter('waste_category_id')} className={select} aria-label="Waste category">
          <option value="">All categories</option>
          {categories.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </select>
        <input value={filters.area} onChange={setFilter('area')} placeholder="Area" aria-label="Area" className={`${inputClass()} lg:w-36`} />
        <div className="flex items-center gap-2 text-xs text-ink/60">
          <label htmlFor="h-from">From</label>
          <input id="h-from" type="date" value={filters.from} onChange={setFilter('from')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
          <label htmlFor="h-to">to</label>
          <input id="h-to" type="date" value={filters.to} min={filters.from || undefined} onChange={setFilter('to')} className={`${inputClass()} min-w-0 flex-1 sm:w-auto sm:flex-none`} />
        </div>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Collection history needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !rows ? (
        <div className={`${panel} h-[360px] animate-pulse`} aria-busy="true" />
      ) : rows.length === 0 ? (
        <section className={`${panel} p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">No pickups yet</h2>
          <p className="mt-2 text-sm text-ink/70">Book your first pickup and it will show up here.</p>
        </section>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[900px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  {['Pickup', 'Category', 'Address', 'Scheduled', 'Collected', 'Collector', 'Quantity', 'Status'].map((h, i) => (
                    <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {rows.map((r) => (
                  <tr key={r.id} className="cursor-pointer transition hover:bg-sage-100/40" onClick={() => navigate(`/dashboard/collections/${r.id}`)}>
                    <td className="px-5 py-3">
                      <Link to={`/dashboard/collections/${r.id}`} onClick={(e) => e.stopPropagation()} className="font-semibold text-ink hover:text-forest hover:underline">
                        {r.request_code}
                      </Link>
                      <p className="text-xs text-ink/50">{r.request_type_label}</p>
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.category?.name ?? '—'}</td>
                    <td className="max-w-[200px] truncate px-3 py-3 text-xs text-ink/75" title={r.address?.formatted_address}>
                      {r.address?.formatted_address}
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">
                      {formatDate(r.requested_date)}
                      {r.time_slot && <span className="block text-ink/50">{r.time_slot.window}</span>}
                    </td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.collection?.actual_collection_date ? formatDate(r.collection.actual_collection_date, true) : '—'}</td>
                    <td className="px-3 py-3 text-xs text-ink/75">{r.collection?.collector?.name ?? '—'}</td>
                    <td className="px-3 py-3 text-xs tabular-nums text-ink/75">
                      {r.estimated_quantity != null ? `${r.estimated_quantity} ${r.quantity_unit}` : '—'}
                      {r.collection?.actual_weight != null && <span className="block font-semibold text-forest">{r.collection.actual_weight} kg collected</span>}
                    </td>
                    <td className="px-3 py-3">
                      <Badge status={r.status} label={r.status_label} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}
