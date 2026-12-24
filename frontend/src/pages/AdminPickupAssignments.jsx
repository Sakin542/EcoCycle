import { useEffect, useState } from 'react'
import { adminCollectionRequests, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import CollectionDrawer from '../components/collection/CollectionDrawer'
import { Badge } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate } from '../components/reports/reportKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

// Each tab is a filter on the Step 10 staff list of collection requests.
const TABS = [
  ['waiting', 'Needs a collector', { status: 'scheduled' }, 'Scheduled pickups with nobody assigned yet. Approved requests also need a date first.'],
  ['approved', 'Approved, not scheduled', { status: 'approved' }, 'Approved requests: confirm the date and assign in one go.'],
  ['assigned', 'Assigned', { status: 'assigned' }, 'Reassign if a collector is unavailable. The history keeps every assignment.'],
  ['in_progress', 'On the way', { status: 'in_progress' }, 'Collectors working on these now.'],
  ['proof', 'Proof to check', { proof: 'pending' }, 'Collected pickups whose photo and weight wait for a staff check. Automatic checks are shown in each one.'],
  ['proof_rejected', 'Proof rejected', { proof: 'rejected' }, 'Waiting for the collector to send a new photo.'],
]

/** /admin/pickup-assignments (STEP 11): waiting requests, assign, reassign and check proof. */
export default function AdminPickupAssignments() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'pickups.manage')
  const [tab, setTab] = useState('waiting')
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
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
  useEffect(() => {
    setPage(1)
    setResult(null)
  }, [tab, term])

  useEffect(() => {
    if (isDemoMode || !canManage) return
    const filter = TABS.find(([k]) => k === tab)[2]
    let live = true // ignore a late answer for a tab the user already left
    adminCollectionRequests({ search: term, ...filter, page, per_page: 15, sort: 'requested_date' })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [tab, term, page, tick, canManage, liveV])

  if (!canManage) {
    return (
      <DashboardShell active="Pickup Assignments">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Assigning pickups needs the pickup management permission.</p>
      </DashboardShell>
    )
  }

  const current = TABS.find(([k]) => k === tab)
  const rows = result?.data
  return (
    <DashboardShell active="Pickup Assignments">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Pickup assignments</h1>
        <p className="mt-1 text-sm text-ink/70">Give each pickup to a verified collector, move work when someone is unavailable, and check the proof they send back.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Pickup assignments need the EcoCycle API.</p>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap gap-1 rounded-2xl bg-ink/[0.04] p-1" role="tablist" aria-label="Which pickups">
            {TABS.map(([k, l]) => (
              <button key={k} type="button" role="tab" aria-selected={tab === k} onClick={() => setTab(k)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${tab === k ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
              </button>
            ))}
          </div>
          <div className={`${panel} flex flex-col gap-3 p-4 md:flex-row md:items-center md:justify-between`}>
            <p className="text-sm text-ink/70">{current[3]}</p>
            <div className="relative md:w-72">
              <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
              <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Reference or resident" aria-label="Search pickups" className={`${inputClass()} pl-9`} />
            </div>
          </div>

          {error ? (
            <FormError message={error} />
          ) : !rows ? (
            <div className={`${panel} h-[300px] animate-pulse`} />
          ) : rows.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>Nothing here right now.</p>
          ) : (
            <>
              <div className={`${panel} overflow-x-auto`}>
                <table className="w-full min-w-[820px] text-left text-sm">
                  <thead className="border-b border-ink/10 text-xs text-ink/55">
                    <tr>
                      {['Request', 'Resident', 'Area', 'Pickup', 'Waste', 'Collector', 'Status'].map((h, i) => (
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
                        <td className="px-3 py-3 text-xs text-ink/75">{r.resident?.name}</td>
                        <td className="px-3 py-3 text-xs text-ink/75">{[r.address?.area, r.address?.district].filter(Boolean).join(', ')}</td>
                        <td className="px-3 py-3 text-xs text-ink/75">
                          {formatDate(r.requested_date)}
                          <span className="block text-ink/50">{r.time_slot?.window}</span>
                        </td>
                        <td className="px-3 py-3 text-xs text-ink/75">
                          {r.category?.name}
                          {r.estimated_quantity != null && <span className="block text-ink/50">{r.estimated_quantity} {r.quantity_unit}</span>}
                        </td>
                        <td className="px-3 py-3 text-xs text-ink/75">
                          {r.collection?.collector?.name ?? '—'}
                          {r.collection?.actual_weight != null && <span className="block text-ink/50">{r.collection.actual_weight} kg collected</span>}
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
        </div>
      )}
      <CollectionDrawer requestId={openId} onClose={() => setOpenId(null)} onChanged={() => setTick((t) => t + 1)} />
    </DashboardShell>
  )
}
