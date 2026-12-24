import { useEffect, useState } from 'react'
import { adminCollectionHistory, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import CollectionDrawer from '../components/collection/CollectionDrawer'
import { Badge, REQUEST_STATUSES, REQUEST_TYPES } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate } from '../components/reports/reportKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

/** /admin/collection-history: every pickup, with search, filters, pagination and totals. */
export default function AdminCollectionHistory() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'pickups.manage')
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ status: '', request_type: '', area: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [openId, setOpenId] = useState(null)
  const [tick, setTick] = useState(0)
  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'], { staff: true })

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, filters])
  useEffect(() => {
    if (isDemoMode || !canManage) return
    adminCollectionHistory({ search: term, ...filters, page, per_page: 20 })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [term, filters, page, canManage, tick, liveV])

  if (!canManage) {
    return (
      <DashboardShell active="Collection Records">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Collection records need the pickup management permission.</p>
      </DashboardShell>
    )
  }

  const set = (key) => (e) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const summary = result?.meta?.summary
  const rows = result?.data

  return (
    <DashboardShell active="Collection Records">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Collection records</h1>
        <p className="mt-1 text-sm text-ink/70">Every pickup and what happened to it.</p>
      </div>
      {summary && (
        <dl className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
          {[
            ['Matching records', result.meta.pagination.total],
            ['Completed', summary.completed],
            ['Missed', summary.by_status?.missed ?? 0],
            ['Waste collected', `${Math.round(summary.collected_kg)} kg`],
          ].map(([k, v]) => (
            <div key={k} className={`${panel} p-3`}>
              <dd className="font-serif text-3xl text-forest tabular-nums">{v}</dd>
              <dt className="text-xs text-ink/60">{k}</dt>
            </div>
          ))}
        </dl>
      )}
      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 lg:flex-row lg:flex-wrap lg:items-center`} role="search">
        <div className="relative flex-1 lg:min-w-[200px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Reference, resident or description" aria-label="Search records" className={`${inputClass()} pl-9`} />
        </div>
        {[
          ['status', 'Any status', REQUEST_STATUSES],
          ['request_type', 'All types', REQUEST_TYPES],
        ].map(([key, any, options]) => (
          <select key={key} value={filters[key]} onChange={set(key)} aria-label={any} className={`${inputClass()} lg:w-auto`}>
            <option value="">{any}</option>
            {options.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        ))}
        <input value={filters.area} onChange={set('area')} placeholder="Area / district" aria-label="Area" className={`${inputClass()} lg:w-40`} />
        <input type="date" value={filters.from} onChange={set('from')} aria-label="From date" className={`${inputClass()} sm:w-auto`} />
        <input type="date" value={filters.to} onChange={set('to')} aria-label="To date" className={`${inputClass()} sm:w-auto`} />
      </div>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Collection records need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !rows ? (
        <div className={`${panel} h-[360px] animate-pulse`} />
      ) : rows.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No records match.</p>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[960px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  {['Pickup', 'Resident', 'Category', 'Area', 'Scheduled', 'Collected', 'Collector', 'Quantity', 'Status'].map((h, i) => (
                    <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {rows.map((r) => (
                  <tr key={r.id} className="cursor-pointer hover:bg-sage-100/40" onClick={() => setOpenId(r.id)}>
                    <td className="px-5 py-3">
                      <button type="button" className="font-semibold text-ink hover:text-forest hover:underline">
                        {r.request_code}
                      </button>
                      <p className="text-xs text-ink/50">{r.request_type_label}</p>
                    </td>
                    <td className="px-3 py-3 text-xs">{r.resident?.name}</td>
                    <td className="px-3 py-3 text-xs">{r.category?.name}</td>
                    <td className="px-3 py-3 text-xs">{[r.address?.area, r.address?.district].filter(Boolean).join(', ')}</td>
                    <td className="px-3 py-3 text-xs">
                      {formatDate(r.requested_date)} <span className="block text-ink/50">{r.time_slot?.window}</span>
                    </td>
                    <td className="px-3 py-3 text-xs">{r.collection?.actual_collection_date ? formatDate(r.collection.actual_collection_date, true) : '—'}</td>
                    <td className="px-3 py-3 text-xs">{r.collection?.collector?.name ?? '—'}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">
                      {r.estimated_quantity != null ? `${r.estimated_quantity} ${r.quantity_unit} est.` : '—'}
                      {r.collection?.actual_weight != null && <span className="block font-semibold text-forest">{r.collection.actual_weight} kg</span>}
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
      <CollectionDrawer requestId={openId} onClose={() => setOpenId(null)} onChanged={() => setTick((t) => t + 1)} />
    </DashboardShell>
  )
}
