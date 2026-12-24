import { useEffect, useRef, useState } from 'react'
import {
  adminApproveCollection,
  adminAssignCollection,
  adminCollectionRequest,
  adminRejectCollection,
  adminRescheduleCollection,
  adminScheduleCollection,
  adminSchedulingOptions,
  adminSetCollectionStatus,
  adminVerifyProof,
} from '../../api'
import { FormError, inputClass } from '../AuthLayout'
import { formatDate } from '../reports/reportKit'
import { useToast } from '../ui/Toast'
import { Badge, CollectionTimeline, errorText, SlotPicker } from './collectionKit'
import { useLiveVersion } from '../../live'

function Block({ title, children }) {
  return (
    <section className="space-y-3 border-t border-ink/10 pt-5">
      <h3 className="font-semibold text-forest">{title}</h3>
      {children}
    </section>
  )
}

/** A small form that runs `onSubmit`, shows its error, and disables itself while busy. */
function Action({ label, onSubmit, children, danger = false, disabled = false }) {
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  return (
    <form
      onSubmit={async (e) => {
        e.preventDefault()
        setBusy(true)
        setError('')
        try {
          await onSubmit()
        } catch (err) {
          setError(errorText(err))
        } finally {
          setBusy(false)
        }
      }}
      className="space-y-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10"
    >
      {children}
      <FormError message={error} />
      <button type="submit" disabled={busy || disabled} className={`rounded-full px-4 py-2 text-xs font-semibold text-white disabled:opacity-50 ${danger ? 'bg-red-700 hover:bg-red-800' : 'bg-forest hover:bg-forest-700'}`}>
        {busy ? 'Saving…' : label}
      </button>
    </form>
  )
}

function AssignForm({ request, onDone }) {
  const toast = useToast()
  const [options, setOptions] = useState(null)
  const [collector, setCollector] = useState('')
  const [vehicle, setVehicle] = useState('')
  const [notes, setNotes] = useState('')

  useEffect(() => {
    adminSchedulingOptions({ date: request.requested_date, pickup_time_slot_id: request.time_slot?.id, collection_request_id: request.id })
      .then((o) => {
        setOptions(o)
        setCollector(String(request.collection?.collector?.id ?? ''))
        setVehicle(String(request.collection?.vehicle?.id ?? ''))
      })
      .catch(() => setOptions({ collectors: [], vehicles: [] }))
  }, [request.id, request.requested_date, request.time_slot?.id, request.collection?.collector?.id, request.collection?.vehicle?.id])

  if (!options) return <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
  const vehicles = options.vehicles.filter((v) => request.allowed_vehicle_types?.includes(v.vehicle_type))

  return (
    <Action
      label={request.collection?.collector ? 'Reassign' : 'Assign collector'}
      disabled={!collector || (request.requires_vehicle && !vehicle)}
      onSubmit={async () => {
        onDone(await adminAssignCollection(request.id, { collector_id: Number(collector), vehicle_id: vehicle ? Number(vehicle) : null, notes: notes || null }))
        toast('Collector assigned')
      }}
    >
      <label className="block text-xs font-semibold text-ink/70">
        Collector <span className="font-normal">(verified and available only · load that day · in this slot, limit {options.limits?.collector_max_per_slot} per slot)</span>
        <select value={collector} onChange={(e) => setCollector(e.target.value)} className={`${inputClass()} mt-1`}>
          <option value="">Choose…</option>
          {options.collectors.map((c) => (
            <option key={c.id} value={c.id} disabled={!c.available && String(c.id) !== collector}>
              {c.name}
              {c.service_area ? ` (${c.service_area})` : ''} · {c.day_load} that day · {c.slot_load} in slot · {c.open_pickups ?? 0} open{c.available ? '' : ' (full)'}
            </option>
          ))}
        </select>
      </label>
      <label className="block text-xs font-semibold text-ink/70">
        Vehicle {request.requires_vehicle ? <span className="text-[#8A4B0F]">(required for {request.request_type_label.toLowerCase()})</span> : <span className="font-normal">(optional)</span>}
        <select value={vehicle} onChange={(e) => setVehicle(e.target.value)} className={`${inputClass()} mt-1`}>
          <option value="">No vehicle</option>
          {vehicles.map((v) => (
            // STEP 12: unavailable vehicles stay visible, disabled, with the reason.
            <option key={v.id} value={v.id} disabled={v.available === false && String(v.id) !== vehicle}>
              {v.vehicle_code} · {v.vehicle_type} · {v.capacity} kg{v.available === false ? ` — ${v.unavailable_reason}` : v.warnings?.length ? ` (! ${v.warnings[0]})` : ''}
            </option>
          ))}
        </select>
      </label>
      {options.collectors.length === 0 && <p className="text-xs text-[#8A4B0F]">No verified collector is free for this slot. Verify one under Collectors, or move the pickup.</p>}
      <p className="text-xs text-ink/55">Leave the vehicle empty to use the collector's current vehicle.</p>
      <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} placeholder="Note (optional)" aria-label="Assignment note" className={inputClass()} />
    </Action>
  )
}

const CHECK_TONE = {
  pass: 'bg-[#E3EED8] text-[#2F6B2A]',
  warn: 'bg-[#FCEFD9] text-[#6E3B08]',
  failed: 'bg-red-50 text-red-800',
  skipped: 'bg-ink/[0.06] text-ink/60',
}

/** The automatic checks run when the photo was uploaded (STEP 11). */
export function AutoChecks({ auto }) {
  if (!auto?.items?.length) return null
  return (
    <div className="space-y-2">
      <p className="text-xs font-semibold text-ink/70">
        Automatic check:{' '}
        <span className={auto.result === 'passed' ? 'text-[#2F6B2A]' : 'text-[#8A4B0F]'}>{auto.result === 'passed' ? 'looks valid' : 'needs a closer look'}</span>
      </p>
      <ul className="space-y-1">
        {auto.items.map((i) => (
          <li key={i.key} className="flex items-start gap-2 text-xs">
            <span className={`shrink-0 rounded-full px-2 py-0.5 font-semibold capitalize ${CHECK_TONE[i.result] ?? CHECK_TONE.skipped}`}>{i.key}</span>
            <span className="text-ink/75">{i.message}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}

/** Staff check of the collector's proof: photo, weight, location, auto checks, verify or reject. */
function ProofBlock({ request, run, onDone }) {
  const [note, setNote] = useState('')
  const check = run.proof_check
  return (
    <Block title="Proof of collection">
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-[200px_minmax(0,1fr)]">
        {run.proof_image_url ? (
          <a href={run.proof_image_url} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-xl ring-1 ring-ink/10">
            <img src={run.proof_image_url} alt="Proof photo sent by the collector" className="h-48 w-full object-cover" />
          </a>
        ) : (
          <p className="rounded-xl bg-ink/[0.04] p-4 text-xs text-ink/60">No photo.</p>
        )}
        <div className="space-y-2 text-sm">
          <p>
            <span className="font-semibold">{run.actual_weight ?? '—'} kg</span>
            {run.actual_quantity != null && ` · ${run.actual_quantity} ${request.quantity_unit}`}
            {request.estimated_quantity != null && <span className="text-xs text-ink/55"> (estimated {request.estimated_quantity} {request.quantity_unit})</span>}
          </p>
          {run.proof_latitude != null && (
            <a href={`https://www.openstreetmap.org/?mlat=${run.proof_latitude}&mlon=${run.proof_longitude}#map=18/${run.proof_latitude}/${run.proof_longitude}`} target="_blank" rel="noreferrer" className="text-xs text-forest underline">
              Where the photo was taken
            </a>
          )}
          {run.failure_reason && <p className="text-xs text-red-800">Left behind: {run.failure_reason}</p>}
          {run.notes && <p className="text-xs text-ink/70">Collector's note: {run.notes}</p>}
          <AutoChecks auto={check?.auto} />
          {check && check.status !== 'pending' && (
            <p className="text-xs text-ink/60">
              {check.status === 'verified' ? 'Verified' : 'Rejected'}
              {check.verified_by ? ` by ${check.verified_by}` : ''} {check.verified_at ? formatDate(check.verified_at, true) : ''}
              {check.note ? `: ${check.note}` : ''}
            </p>
          )}
        </div>
      </div>
      {check?.status === 'pending' && (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Action label="Proof is valid" onSubmit={async () => onDone(await adminVerifyProof(request.id, 'verified', note), 'Proof verified')}>
            <p className="text-xs text-ink/65">The weight and photo match the pickup.</p>
          </Action>
          <Action label="Reject proof" danger disabled={!note.trim()} onSubmit={async () => onDone(await adminVerifyProof(request.id, 'rejected', note), 'Proof rejected')}>
            <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} placeholder="What is wrong (the collector sees this)" aria-label="Proof rejection note" className={inputClass()} />
          </Action>
        </div>
      )}
      {check?.status === 'rejected' && <p className="text-xs text-ink/60">Waiting for the collector to send a new photo.</p>}
    </Block>
  )
}

/** Slide-over with everything staff can do to one pickup. */
export default function CollectionDrawer({ requestId, onClose, onChanged }) {
  const toast = useToast()
  const [r, setR] = useState(null)
  const [error, setError] = useState('')
  const [reason, setReason] = useState('')
  const [date, setDate] = useState('')
  const [slot, setSlot] = useState(null)
  const [status, setStatus] = useState('')
  const [statusNotes, setStatusNotes] = useState('')
  const closeRef = useRef(null)

  useEffect(() => {
    if (!requestId) return
    setR(null)
    setError('')
    adminCollectionRequest(requestId)
      .then((data) => {
        setR(data)
        setDate(data.requested_date)
        setSlot(data.time_slot?.id ?? null)
      })
      .catch((e) => setError(e.message))
    closeRef.current?.focus()
  }, [requestId])

  // Live: someone else changed this pickup. Refresh quietly (keeps focus and the form fields).
  const liveV = useLiveVersion(['pickups'], { staff: true, id: requestId })
  useEffect(() => {
    if (!requestId || !liveV) return
    adminCollectionRequest(requestId).then(setR).catch(() => {})
  }, [liveV, requestId])

  useEffect(() => {
    if (!requestId) return
    const onKey = (e) => e.key === 'Escape' && onClose()
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [requestId, onClose])

  if (!requestId) return null
  const done = (next, message) => {
    setR(next)
    setDate(next.requested_date)
    setSlot(next.time_slot?.id ?? null)
    setReason('')
    setStatus('')
    setStatusNotes('')
    if (message) toast(message)
    onChanged?.()
  }
  const moved = r && (date !== r.requested_date || slot !== r.time_slot?.id)

  return (
    <div className="fixed inset-0 z-50 flex justify-end" role="dialog" aria-modal="true" aria-label="Collection request">
      <button type="button" className="absolute inset-0 bg-ink/40 backdrop-blur-sm" onClick={onClose} aria-label="Close" tabIndex={-1} />
      <div className="relative h-full w-full max-w-2xl overflow-y-auto bg-[#FBFAF5] p-5 shadow-2xl sm:p-6">
        <button ref={closeRef} type="button" onClick={onClose} className="absolute right-4 top-4 rounded-lg px-2 py-1 text-xl text-ink/60 hover:bg-ink/5" aria-label="Close panel">
          ×
        </button>
        {error ? (
          <FormError message={error} />
        ) : !r ? (
          <div className="h-[420px] animate-pulse rounded-2xl bg-ink/[0.04]" aria-busy="true" />
        ) : (
          <div className="space-y-5">
            <header className="space-y-2 pr-8">
              <p className="text-xs font-semibold text-ink/50">{r.request_code}</p>
              <h2 className="font-serif text-3xl leading-tight text-forest">{r.request_type_label}</h2>
              <div className="flex flex-wrap items-center gap-2">
                <Badge status={r.status} label={r.status_label} />
                {r.collection && <Badge status={r.collection.status} label={`Run: ${r.collection.status_label}`} />}
                {r.reschedule_count > 0 && <span className="text-xs text-ink/55">Rescheduled {r.reschedule_count}×</span>}
              </div>
            </header>

            <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
              {[
                ['Resident', r.resident ? `${r.resident.name}${r.resident.phone ? ` · ${r.resident.phone}` : ''}` : '—'],
                ['Address', r.address?.formatted_address],
                ['Pickup', `${formatDate(r.requested_date)} · ${r.time_slot?.name ?? ''} ${r.time_slot?.window ?? ''}`],
                ['Waste', [r.category?.name, r.item?.name].filter(Boolean).join(' · ')],
                ['Estimated', r.estimated_quantity != null ? `${r.estimated_quantity} ${r.quantity_unit}` : '—'],
                ['Collector', r.collection?.collector ? `${r.collection.collector.name}${r.collection.vehicle ? ` · ${r.collection.vehicle.vehicle_code}` : ''}` : '—'],
              ].map(([k, v]) => (
                <div key={k}>
                  <dt className="text-xs text-ink/55">{k}</dt>
                  <dd className="font-medium text-ink">{v}</dd>
                </div>
              ))}
            </dl>
            {r.waste_description && <p className="text-sm text-ink/80">{r.waste_description}</p>}
            {r.special_instructions && <p className="rounded-xl bg-white/70 p-3 text-sm text-ink/80 ring-1 ring-ink/[0.06]">Instructions: {r.special_instructions}</p>}

            {r.status === 'pending' && (
              <Block title="Approval">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <Action label="Approve" onSubmit={async () => done(await adminApproveCollection(r.id), 'Approved')}>
                    <p className="text-xs text-ink/65">Accept the request as booked. You can then schedule and assign it.</p>
                  </Action>
                  <Action label="Reject" danger disabled={reason.trim().length < 5} onSubmit={async () => done(await adminRejectCollection(r.id, reason), 'Rejected')}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} placeholder="Reason (the resident sees this)" aria-label="Rejection reason" className={inputClass()} />
                  </Action>
                </div>
              </Block>
            )}

            {['pending', 'approved', 'scheduled', 'assigned', 'missed'].includes(r.status) && (
              <Block title={['pending', 'approved'].includes(r.status) ? 'Schedule' : 'Reschedule'}>
                <SlotPicker date={date} onDate={(d) => (setDate(d), setSlot(null))} slotId={slot} onSlot={setSlot} label="Pickup date" />
                {['pending', 'approved'].includes(r.status) ? (
                  <Action label={moved ? 'Schedule for this slot' : 'Confirm schedule'} disabled={!slot} onSubmit={async () => done(await adminScheduleCollection(r.id, moved ? { requested_date: date, pickup_time_slot_id: slot } : {}), 'Pickup scheduled')}>
                    <p className="text-xs text-ink/65">The resident is told the confirmed date and time.</p>
                  </Action>
                ) : (
                  <Action label="Reschedule" disabled={!slot || (!moved && r.status !== 'missed')} onSubmit={async () => done(await adminRescheduleCollection(r.id, { requested_date: date, pickup_time_slot_id: slot, reason: reason || null }), 'Pickup rescheduled')}>
                    <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} placeholder="Reason (optional, the resident sees this)" aria-label="Reschedule reason" className={inputClass()} />
                    <p className="text-xs text-ink/65">An assigned collector keeps the job if they are free at the new time; otherwise it waits for a new collector.</p>
                  </Action>
                )}
              </Block>
            )}

            {['approved', 'scheduled', 'assigned'].includes(r.status) && (
              <Block title="Collector and vehicle">
                <AssignForm request={r} onDone={(next) => done(next, null)} />
              </Block>
            )}

            {r.collection?.proof_check && <ProofBlock request={r} run={r.collection} onDone={done} />}

            {r.staff_next_statuses?.length > 0 && (
              <Block title="Status">
                <Action label="Update status" danger={['cancelled', 'missed'].includes(status)} disabled={!status || (['cancelled', 'missed'].includes(status) && !statusNotes.trim())}
                  onSubmit={async () => done(await adminSetCollectionStatus(r.id, status, statusNotes), 'Status updated')}>
                  <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="New status" className={inputClass()}>
                    <option value="">Choose…</option>
                    {r.staff_next_statuses.map((s) => (
                      <option key={s.value} value={s.value}>
                        {s.label}
                      </option>
                    ))}
                  </select>
                  <input value={statusNotes} onChange={(e) => setStatusNotes(e.target.value)} maxLength={1000} placeholder="Notes (required to cancel or mark missed)" aria-label="Status notes" className={inputClass()} />
                </Action>
              </Block>
            )}

            {r.collections?.length > 0 && (
              <Block title="Collection runs and assignment history">
                <ol className="space-y-3">
                  {r.collections.map((c) => (
                    <li key={c.id} className="rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/10">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-semibold">
                          Run #{c.id} · {formatDate(c.scheduled_date)} {c.time_slot?.window}
                        </span>
                        <Badge status={c.status} label={c.status_label} />
                      </div>
                      {c.actual_weight != null && <p className="mt-1 text-xs text-ink/70">Collected {c.actual_weight} kg</p>}
                      {c.failure_reason && <p className="mt-1 text-xs text-red-800">{c.failure_reason}</p>}
                      <ul className="mt-2 space-y-1 text-xs text-ink/60">
                        {c.assignments?.map((a) => (
                          <li key={a.id}>
                            {a.collector}
                            {a.vehicle ? ` · ${a.vehicle}` : ''} · {a.status} · {formatDate(a.assigned_at, true)}
                            {a.assigned_by ? ` by ${a.assigned_by}` : ''}
                          </li>
                        ))}
                      </ul>
                    </li>
                  ))}
                </ol>
              </Block>
            )}

            <Block title="History">
              <CollectionTimeline history={r.status_history} staff />
            </Block>
          </div>
        )}
      </div>
    </div>
  )
}
