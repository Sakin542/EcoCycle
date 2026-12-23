import { useCallback, useEffect, useState } from 'react'
import { collectorCollections, isDemoMode, updateCollectorCollection } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { Badge, errorText } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const ACTION_LABEL = {
  en_route: 'On my way',
  arrived: 'I have arrived',
  collecting: 'Start collecting',
  collected: 'Collected everything',
  partially_collected: 'Collected only part',
  missed: 'Could not collect',
}

function Task({ run, onChanged }) {
  const toast = useToast()
  const [next, setNext] = useState(null)
  const [weight, setWeight] = useState('')
  const [quantity, setQuantity] = useState('')
  const [notes, setNotes] = useState('')
  const [reason, setReason] = useState('')
  const [proof, setProof] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const r = run.request
  const finishing = ['collected', 'partially_collected'].includes(next)
  const needsReason = ['partially_collected', 'missed'].includes(next)

  const send = async (status) => {
    setBusy(true)
    setError('')
    try {
      await updateCollectorCollection(
        run.id,
        {
          status,
          actual_weight: weight ? Number(weight) : null,
          actual_quantity: quantity ? Number(quantity) : null,
          notes: notes || null,
          failure_reason: reason || null,
        },
        proof,
      )
      toast(ACTION_LABEL[status])
      setNext(null)
      onChanged()
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className={`${panel} space-y-4 p-5`} aria-label={`Pickup ${r?.request_code}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-xs font-semibold text-ink/50">{r?.request_code}</p>
          <h2 className="font-serif text-2xl text-forest">{r?.request_type_label}</h2>
          <p className="text-sm text-ink/65">
            {formatDate(run.scheduled_date)} · {run.time_slot?.name} {run.time_slot?.window}
          </p>
        </div>
        <Badge status={run.status} label={run.status_label} />
      </div>
      <div className="grid gap-4 md:grid-cols-[minmax(0,1fr)_260px]">
        <div className="space-y-3 text-sm">
          <p>
            <span className="font-semibold">{r?.address?.formatted_address}</span>
            {r?.resident && (
              <span className="block text-xs text-ink/60">
                {r.resident.name}
                {r.resident.phone ? ` · ${r.resident.phone}` : ''}
              </span>
            )}
          </p>
          <p className="text-ink/80">
            {[r?.category?.name, r?.item?.name].filter(Boolean).join(' · ')}
            {r?.estimated_quantity != null && ` · about ${r.estimated_quantity} ${r.quantity_unit}`}
          </p>
          {r?.waste_description && <p className="text-ink/75">{r.waste_description}</p>}
          {r?.special_instructions && <p className="rounded-xl bg-[#FCEFD9] p-3 text-[#6E3B08]">Instructions: {r.special_instructions}</p>}
          {run.vehicle && <p className="text-xs text-ink/60">Vehicle: {run.vehicle.vehicle_code}</p>}
          {r?.address?.latitude != null && (
            <a href={`https://www.openstreetmap.org/directions?to=${r.address.latitude}%2C${r.address.longitude}`} target="_blank" rel="noreferrer" className="btn-outline inline-flex px-4 py-1.5 text-xs">
              Directions
            </a>
          )}
        </div>
        {r?.address?.latitude != null && (
          <div className="h-[180px] overflow-hidden rounded-xl ring-1 ring-ink/10">
            <ReportsMap reports={[{ id: run.id, latitude: r.address.latitude, longitude: r.address.longitude, reference_number: r.request_code }]} />
          </div>
        )}
      </div>

      {run.can.next_statuses.length > 0 && (
        <div className="space-y-3 border-t border-ink/10 pt-4">
          <div className="flex flex-wrap gap-2">
            {run.can.next_statuses.map((s) => (
              <button
                key={s.value}
                type="button"
                disabled={busy}
                aria-pressed={next === s.value}
                onClick={() => (['en_route', 'arrived', 'collecting'].includes(s.value) ? send(s.value) : setNext(s.value))}
                className={
                  s.value === 'missed'
                    ? 'rounded-full px-4 py-2 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50'
                    : s.value === 'partially_collected'
                      ? 'btn-outline px-4 py-2 text-xs'
                      : 'btn-primary px-4 py-2 text-xs'
                }
              >
                {ACTION_LABEL[s.value] ?? s.label}
              </button>
            ))}
          </div>
          {next && (
            <div className="space-y-2 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
              {finishing && (
                <div className="grid gap-2 sm:grid-cols-2">
                  <label className="text-xs font-semibold text-ink/70">
                    Weight collected (kg)
                    <input type="number" min="0.1" step="0.1" value={weight} onChange={(e) => setWeight(e.target.value)} className={`${inputClass()} mt-1`} />
                  </label>
                  {r?.quantity_unit && r.quantity_unit !== 'kg' && (
                    <label className="text-xs font-semibold text-ink/70">
                      Quantity ({r.quantity_unit})
                      <input type="number" min="0.1" step="0.1" value={quantity} onChange={(e) => setQuantity(e.target.value)} className={`${inputClass()} mt-1`} />
                    </label>
                  )}
                </div>
              )}
              {needsReason && (
                <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder={next === 'missed' ? 'Why could you not collect?' : 'What was left behind, and why?'} aria-label="Reason" className={inputClass()} />
              )}
              <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} placeholder="Notes (optional)" aria-label="Notes" className={inputClass()} />
              {finishing && (
                <label className="block text-xs font-semibold text-ink/70">
                  Photo of the collection (optional)
                  <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setProof(e.target.files?.[0] ?? null)} className="mt-1 block text-sm" />
                </label>
              )}
              <FormError message={error} />
              <div className="flex gap-2">
                <button type="button" onClick={() => setNext(null)} className="btn-outline px-4 py-2 text-xs">
                  Back
                </button>
                <button
                  type="button"
                  disabled={busy || (finishing && !weight && !quantity) || (needsReason && !reason.trim())}
                  onClick={() => send(next)}
                  className="btn-primary px-5 py-2 text-xs disabled:opacity-50"
                >
                  {busy ? 'Saving…' : 'Confirm'}
                </button>
              </div>
            </div>
          )}
          {!next && error && <FormError message={error} />}
        </div>
      )}
      {run.actual_weight != null && <p className="text-sm font-semibold text-forest">Collected {run.actual_weight} kg</p>}
    </article>
  )
}

/** /collector/collections: the signed-in collector's pickups. */
export default function CollectorCollections() {
  const { user } = useAuth()
  const canWork = hasPermission(user, 'pickups.view-assigned')
  const [scope, setScope] = useState('today')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  // Clear the old tab's list while the new one loads, so it is never shown under the wrong tab.
  useEffect(() => setResult(null), [scope])

  const load = useCallback(() => {
    collectorCollections({ scope, per_page: 50 })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [scope])
  useEffect(() => {
    if (!isDemoMode && canWork) load()
  }, [load, canWork])

  if (!canWork) {
    return (
      <DashboardShell active="My Collections">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      </DashboardShell>
    )
  }

  const runs = result?.data
  return (
    <DashboardShell active="My Collections">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">My collections</h1>
          <p className="mt-1 text-sm text-ink/70">Your pickups, with the address, instructions and what to record at each stop.</p>
        </div>
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which pickups">
          {[
            ['today', 'Today'],
            ['upcoming', 'Upcoming'],
            ['past', 'Past'],
          ].map(([v, l]) => (
            <button key={v} type="button" role="tab" aria-selected={scope === v} onClick={() => setScope(v)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${scope === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
              {l}
            </button>
          ))}
        </div>
      </div>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Collections need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !runs ? (
        <div className={`${panel} h-[320px] animate-pulse`} />
      ) : runs.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No pickups {scope === 'today' ? 'today' : scope === 'upcoming' ? 'coming up' : 'yet'}.</p>
      ) : (
        <div className="space-y-4">
          {runs.map((run) => (
            <Task key={run.id} run={run} onChanged={load} />
          ))}
        </div>
      )}
    </DashboardShell>
  )
}
