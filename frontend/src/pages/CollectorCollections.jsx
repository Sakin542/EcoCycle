import { useCallback, useEffect, useState } from 'react'
import { collectorCollections, collectorProfile, collectorStats, completeCollectorPickup, isDemoMode, updateCollectorCollection, updateCollectorProfile } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { AutoChecks } from '../components/collection/CollectionDrawer'
import { Badge, errorText, isoDate } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { useLiveVersion } from '../live'

const ACTION_LABEL = {
  en_route: 'Start: on my way',
  arrived: 'I have arrived',
  collecting: 'Start collecting',
  delivered: 'Delivered to the centre',
  missed: 'Could not collect',
}
const AVAILABILITY = [
  ['available', 'Available'],
  ['on_duty', 'On duty'],
  ['off_duty', 'Off duty'],
  ['on_leave', 'On leave'],
]
const PROOF_TEXT = {
  pending: ['Proof sent: staff will check it.', 'bg-[#DCEBF0] text-[#1E5B6E]'],
  verified: ['Proof verified by staff.', 'bg-[#E3EED8] text-[#2F6B2A]'],
  rejected: ['Proof rejected: send a new photo.', 'bg-red-50 text-red-800'],
}

/** Ask the browser for the current position; resolves to null when it is refused or unavailable. */
const currentPosition = () =>
  new Promise((resolve) => {
    if (!navigator.geolocation) return resolve(null)
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ latitude: Number(p.coords.latitude.toFixed(7)), longitude: Number(p.coords.longitude.toFixed(7)) }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    )
  })

// ------------------------------------------------------------------ profile

function ProfileBar({ profile, onSaved }) {
  const toast = useToast()
  const [editing, setEditing] = useState(false)
  const [form, setForm] = useState({ emergency_contact_name: profile.emergency_contact_name ?? '', emergency_contact_phone: profile.emergency_contact_phone ?? '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const verified = profile.verification_status === 'verified'

  const save = async (fields, message) => {
    setBusy(true)
    setError('')
    try {
      onSaved(await updateCollectorProfile(fields))
      toast(message)
      setEditing(false)
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className={`${panel} space-y-3 p-4`} aria-label="My collector profile">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="text-sm">
          <span className="font-semibold">{profile.employee_code}</span>
          {profile.service_area && <span className="text-ink/60"> · {profile.service_area}</span>}
          {profile.current_vehicle && <span className="text-ink/60"> · Vehicle {profile.current_vehicle.vehicle_code}</span>}
          {!verified && <p className="mt-1 text-xs text-[#8A4B0F]">Your profile is {profile.verification_status}. An administrator must verify you before you can take pickups.</p>}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
            Availability
            <select
              value={profile.availability_status}
              disabled={busy}
              onChange={(e) => save({ availability_status: e.target.value }, 'Availability updated')}
              className={`${inputClass()} w-auto py-1.5`}
            >
              {AVAILABILITY.map(([v, l]) => (
                <option key={v} value={v} disabled={!verified && ['available', 'on_duty'].includes(v)}>
                  {l}
                </option>
              ))}
            </select>
          </label>
          <button type="button" onClick={() => setEditing((x) => !x)} className="btn-outline px-3 py-1.5 text-xs">
            Emergency contact
          </button>
        </div>
      </div>
      {editing && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            save({ emergency_contact_name: form.emergency_contact_name || null, emergency_contact_phone: form.emergency_contact_phone || null }, 'Emergency contact saved')
          }}
          className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1fr_auto]"
        >
          <input value={form.emergency_contact_name} onChange={(e) => setForm((f) => ({ ...f, emergency_contact_name: e.target.value }))} placeholder="Name" aria-label="Emergency contact name" className={inputClass()} />
          <input value={form.emergency_contact_phone} onChange={(e) => setForm((f) => ({ ...f, emergency_contact_phone: e.target.value }))} placeholder="Phone" aria-label="Emergency contact phone" className={inputClass()} />
          <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
            Save
          </button>
        </form>
      )}
      <FormError message={error} />
    </section>
  )
}

function TodayStats({ refresh }) {
  const [stats, setStats] = useState(null)
  useEffect(() => {
    collectorStats().then(setStats).catch(() => setStats(null))
  }, [refresh])
  if (!stats) return null
  const d = stats.day
  return (
    <dl className="grid grid-cols-3 gap-2 sm:grid-cols-6" aria-label={`Today, ${formatDate(stats.date)}`}>
      {[
        ['Today', d.due],
        ['Still open', d.open],
        ['Collected', d.completed],
        ['Failed', d.failed],
        ['Weight', `${d.weight_kg} kg`],
        ['Proof verified', d.verified],
      ].map(([k, v]) => (
        <div key={k} className={`${panel} p-3`}>
          <dd className="font-serif text-2xl tabular-nums text-forest">{v}</dd>
          <dt className="text-[11px] text-ink/60">{k}</dt>
        </div>
      ))}
    </dl>
  )
}

// --------------------------------------------------------------------- task

/** Weight + photo (+ location) for marking collected, or for sending a new proof after a rejection. */
function CompleteForm({ run, resubmit, onDone, onCancel }) {
  const toast = useToast()
  const r = run.request
  const [weight, setWeight] = useState(resubmit && run.actual_weight != null ? String(run.actual_weight) : '')
  const [quantity, setQuantity] = useState('')
  const [partial, setPartial] = useState(false)
  const [reason, setReason] = useState('')
  const [notes, setNotes] = useState('')
  const [photo, setPhoto] = useState(null)
  const [preview, setPreview] = useState('')
  const [position, setPosition] = useState(undefined) // undefined = asking, null = not available
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    currentPosition().then(setPosition)
  }, [])
  useEffect(() => {
    if (!photo) return setPreview('')
    const url = URL.createObjectURL(photo)
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [photo])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const fields = {
        actual_weight: Number(weight),
        actual_quantity: quantity ? Number(quantity) : null,
        notes: notes || null,
        ...(resubmit ? {} : { partial, failure_reason: partial ? reason : null }),
        ...(position || {}),
      }
      await completeCollectorPickup(run.id, fields, photo)
      toast(resubmit ? 'New proof sent' : 'Pickup recorded. Staff will check the proof.')
      onDone()
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10" aria-label={resubmit ? 'Send a new proof' : 'Record the collection'}>
      <p className="text-sm font-semibold text-forest">{resubmit ? 'Send a new proof' : 'Record the collection'}</p>
      <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
        <label className="text-xs font-semibold text-ink/70">
          Weight collected (kg) *
          <input type="number" inputMode="decimal" min="0.1" step="0.1" required value={weight} onChange={(e) => setWeight(e.target.value)} className={`${inputClass()} mt-1`} />
        </label>
        {r?.quantity_unit && r.quantity_unit !== 'kg' && (
          <label className="text-xs font-semibold text-ink/70">
            Quantity ({r.quantity_unit})
            <input type="number" inputMode="decimal" min="0.1" step="0.1" value={quantity} onChange={(e) => setQuantity(e.target.value)} className={`${inputClass()} mt-1`} />
          </label>
        )}
      </div>
      <label className="block text-xs font-semibold text-ink/70">
        Photo of the collected waste *
        <input type="file" required accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
      </label>
      {preview && <img src={preview} alt="Photo to send" className="h-40 w-full rounded-xl object-cover ring-1 ring-ink/10 sm:w-64" />}
      <p className="text-xs text-ink/60">
        {position === undefined
          ? 'Getting your location…'
          : position
            ? 'Your location will be sent with the photo so staff can confirm you were at the address.'
            : 'Location is off. The photo is still accepted, but staff will check it more closely.'}
        {' '}The photo is checked automatically when you send it.
      </p>
      {!resubmit && (
        <>
          <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
            <input type="checkbox" checked={partial} onChange={(e) => setPartial(e.target.checked)} />
            I could collect only part of it
          </label>
          {partial && <input value={reason} onChange={(e) => setReason(e.target.value)} required maxLength={255} placeholder="What was left behind, and why?" aria-label="What was left behind" className={inputClass()} />}
        </>
      )}
      <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} placeholder="Notes (optional)" aria-label="Notes" className={inputClass()} />
      <FormError message={error} />
      <div className="flex gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Back
        </button>
        <button type="submit" disabled={busy || !weight || !photo || (partial && !reason.trim())} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Sending…' : resubmit ? 'Send new proof' : 'Confirm collected'}
        </button>
      </div>
    </form>
  )
}

function Task({ run, onChanged }) {
  const toast = useToast()
  const [mode, setMode] = useState(null) // null | 'complete' | 'resubmit' | 'missed'
  const [reason, setReason] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const r = run.request
  const proof = run.proof_check
  // Collected / partly collected go through the weight + photo form instead.
  const steps = run.can.next_statuses.filter((s) => !['collected', 'partially_collected'].includes(s.value))
  const overdue = ['scheduled', 'assigned', 'en_route', 'arrived', 'collecting'].includes(run.status) && run.scheduled_date < isoDate(0)

  const send = async (status, extra = {}) => {
    setBusy(true)
    setError('')
    try {
      await updateCollectorCollection(run.id, { status, ...extra })
      toast(ACTION_LABEL[status] ?? 'Updated')
      setMode(null)
      onChanged()
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }
  const done = () => {
    setMode(null)
    onChanged()
  }

  return (
    <article className={`${panel} space-y-4 p-4 sm:p-5`} aria-label={`Pickup ${r?.request_code}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-xs font-semibold text-ink/50">{r?.request_code}</p>
          <h2 className="font-serif text-2xl text-forest">{r?.request_type_label}</h2>
          <p className="text-sm text-ink/65">
            {formatDate(run.scheduled_date)} · {run.time_slot?.name} {run.time_slot?.window}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {overdue && <span className="rounded-full bg-red-50 px-2.5 py-1 text-[11px] font-semibold text-red-800 ring-1 ring-red-200">Overdue</span>}
          <Badge status={run.status} label={run.status_label} />
        </div>
      </div>
      <div className="grid grid-cols-1 gap-4 md:grid-cols-[minmax(0,1fr)_260px]">
        <div className="space-y-3 text-sm">
          <p>
            <span className="font-semibold">{r?.address?.formatted_address}</span>
            {r?.resident && (
              <span className="block text-xs text-ink/60">
                {r.resident.name}
                {r.resident.phone && (
                  <>
                    {' · '}
                    <a href={`tel:${r.resident.phone}`} className="text-forest underline">
                      {r.resident.phone}
                    </a>
                  </>
                )}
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

      {(run.actual_weight != null || proof) && (
        <div className="space-y-2 border-t border-ink/10 pt-4">
          {run.actual_weight != null && <p className="text-sm font-semibold text-forest">Collected {run.actual_weight} kg</p>}
          {run.failure_reason && <p className="text-xs text-red-800">{run.failure_reason}</p>}
          {proof && (
            <>
              <p className={`inline-flex rounded-full px-3 py-1 text-xs font-semibold ${PROOF_TEXT[proof.status]?.[1]}`}>{PROOF_TEXT[proof.status]?.[0]}</p>
              {proof.status === 'rejected' && proof.note && <p className="text-sm text-red-800">Staff: {proof.note}</p>}
              <AutoChecks auto={proof.auto} />
            </>
          )}
        </div>
      )}

      {(steps.length > 0 || run.can.complete || run.can.resubmit_proof) && (
        <div className="space-y-3 border-t border-ink/10 pt-4">
          {!mode && (
            <div className="flex flex-wrap gap-2">
              {steps.map((s) => {
                const blocked = s.value === 'en_route' && !run.can.start
                return (
                  <button
                    key={s.value}
                    type="button"
                    disabled={busy || blocked}
                    title={blocked ? 'You can start on the pickup day.' : undefined}
                    onClick={() => (s.value === 'missed' ? setMode('missed') : send(s.value))}
                    className={s.value === 'missed' ? 'rounded-full px-4 py-2 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50' : 'btn-primary px-4 py-2 text-xs disabled:opacity-50'}
                  >
                    {ACTION_LABEL[s.value] ?? s.label}
                  </button>
                )
              })}
              {run.can.complete && (
                <button type="button" onClick={() => setMode('complete')} className="btn-primary px-4 py-2 text-xs">
                  Collected: add weight and photo
                </button>
              )}
              {run.can.resubmit_proof && (
                <button type="button" onClick={() => setMode('resubmit')} className="btn-primary px-4 py-2 text-xs">
                  Send a new proof
                </button>
              )}
            </div>
          )}
          {steps.some((s) => s.value === 'en_route') && !run.can.start && <p className="text-xs text-ink/55">You can start this pickup on {formatDate(run.scheduled_date)}.</p>}
          {mode === 'complete' && <CompleteForm run={run} onDone={done} onCancel={() => setMode(null)} />}
          {mode === 'resubmit' && <CompleteForm run={run} resubmit onDone={done} onCancel={() => setMode(null)} />}
          {mode === 'missed' && (
            <div className="space-y-2 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
              <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Why could you not collect? (the resident is told)" aria-label="Reason" className={inputClass()} />
              <div className="flex gap-2">
                <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
                  Back
                </button>
                <button type="button" disabled={busy || !reason.trim()} onClick={() => send('missed', { failure_reason: reason })} className="rounded-full bg-red-700 px-5 py-2 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-50">
                  {busy ? 'Saving…' : 'Report failed pickup'}
                </button>
              </div>
            </div>
          )}
          {error && <FormError message={error} />}
        </div>
      )}
    </article>
  )
}

// --------------------------------------------------------------------- page

/** /collector/pickups (also /collector/collections): the signed-in collector's pickups. */
export default function CollectorCollections() {
  const { user } = useAuth()
  const canWork = hasPermission(user, 'pickups.view-assigned')
  const [profile, setProfile] = useState(undefined) // undefined = loading, null = no profile
  const [noProfile, setNoProfile] = useState('')
  const [scope, setScope] = useState('today')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [tick, setTick] = useState(0)
  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'])

  useEffect(() => {
    if (isDemoMode || !canWork) return
    collectorProfile()
      .then(setProfile)
      .catch((e) => {
        setProfile(null)
        setNoProfile(e.status === 404 ? e.message : '')
        if (e.status !== 404) setError(e.message)
      })
  }, [canWork])

  // Clear the old tab's list while the new one loads, so it is never shown under the wrong tab.
  useEffect(() => setResult(null), [scope])

  const load = useCallback(() => {
    collectorCollections({ scope, per_page: 50 })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [scope])
  useEffect(() => {
    if (!isDemoMode && canWork && profile) load()
  }, [load, canWork, profile, liveV])

  if (!canWork) {
    return (
      <DashboardShell active="My Pickups">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      </DashboardShell>
    )
  }

  const runs = result?.data
  const changed = () => {
    load()
    setTick((t) => t + 1)
  }
  return (
    <DashboardShell active="My Pickups">
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">My pickups</h1>
          <p className="mt-1 text-sm text-ink/70">Your pickups, with the address, instructions and what to record at each stop.</p>
        </div>
        {profile && (
          <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which pickups">
            {[
              ['today', 'Today'],
              ['upcoming', 'Upcoming'],
              ['history', 'History'],
            ].map(([v, l]) => (
              <button key={v} type="button" role="tab" aria-selected={scope === v} onClick={() => setScope(v)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${scope === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
              </button>
            ))}
          </div>
        )}
      </div>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Pickups need the EcoCycle API.</p>
      ) : profile === undefined ? (
        <div className={`${panel} h-[320px] animate-pulse`} />
      ) : profile === null ? (
        noProfile ? <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>{noProfile}</p> : <FormError message={error} />
      ) : (
        <div className="space-y-4">
          <ProfileBar profile={profile} onSaved={setProfile} />
          <TodayStats refresh={tick} />
          {error ? (
            <FormError message={error} />
          ) : !runs ? (
            <div className={`${panel} h-[320px] animate-pulse`} />
          ) : runs.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No pickups {scope === 'today' ? 'today' : scope === 'upcoming' ? 'coming up' : 'yet'}.</p>
          ) : (
            <>
              {runs.map((run) => (
                <Task key={run.id} run={run} onChanged={changed} />
              ))}
            </>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
