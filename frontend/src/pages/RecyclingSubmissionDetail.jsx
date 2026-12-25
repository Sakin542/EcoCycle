import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { addSubmissionPhoto, cancelSubmission, deleteSubmissionPhoto, mySubmission, updateSubmission } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import { Empty, GradeBadge, Loading, StageSteps, SubmissionBadge, Timeline, estimateText, firstError, fmtDate, fmtKg, materialName } from '../components/recycling/recyclingKit'
import { bdt } from '../components/wastebank/bankKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

/** Change the day, quantities or note until the center accepts it (the server checks everything again). */
function EditForm({ s, onSaved, onCancel }) {
  const toast = useToast()
  const [date, setDate] = useState(s.planned_date)
  const [notes, setNotes] = useState(s.notes ?? '')
  const [qty, setQty] = useState(() => Object.fromEntries(s.items.map((i) => [i.id, i.estimated_quantity ?? ''])))
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await updateSubmission(s.id, {
        planned_date: date, notes: notes || null,
        items: s.items.map((i) => ({ id: i.id, waste_category_id: i.category?.id, waste_item_id: i.item?.id ?? null, estimated_quantity: Number(qty[i.id]), estimated_unit: i.estimated_unit, note: i.note ?? null })),
      })
      toast('Submission updated')
      onSaved()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={save} className={`${panel} space-y-3 p-5`} aria-label="Change submission">
      <h2 className="font-serif text-xl text-forest">Change submission</h2>
      <FormError message={error} />
      <label className="block text-sm font-semibold text-ink">
        {s.method === 'pickup' ? 'Pickup day' : 'Day'}
        <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={`${inputClass()} mt-1 w-full sm:w-60`} />
      </label>
      <ul className="grid gap-2 sm:grid-cols-2">
        {s.items.map((i) => (
          <li key={i.id}>
            <label className="block text-xs font-semibold text-ink/70">
              {materialName(i)} ({i.estimated_unit === 'liter' ? 'litres' : i.estimated_unit === 'item' ? 'items' : 'kg'})
              <input type="number" min="0.01" step="0.01" value={qty[i.id]} onChange={(e) => setQty((q) => ({ ...q, [i.id]: e.target.value }))} className={`${inputClass()} mt-1`} />
            </label>
          </li>
        ))}
      </ul>
      <label className="block text-sm font-semibold text-ink">
        Note for the center
        <textarea rows={2} maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} className={`${inputClass()} mt-1`} />
      </label>
      <div className="flex gap-2">
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-sm">
          {busy ? 'Saving…' : 'Save changes'}
        </button>
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-sm">
          Keep as it is
        </button>
      </div>
    </form>
  )
}

/**
 * STEP 18: one submission for its resident: the code to show at the counter, progress, each
 * material with the center's weights and grade (never an AI grade), friendly photo tips, and the
 * timeline. Live: the center's changes and the photo checks arrive by themselves.
 */
export default function RecyclingSubmissionDetail() {
  const { id } = useParams()
  const toast = useToast()
  const live = useLiveVersion(['recycling-submissions'], { id })
  const [s, setS] = useState(null)
  const [error, setError] = useState('')
  const [bump, setBump] = useState(0)
  const [cancel, setCancel] = useState(false)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(false)
  const refresh = useCallback(() => setBump((b) => b + 1), [])

  useEffect(() => {
    mySubmission(id)
      .then((x) => (setS(x), setError('')))
      .catch((e) => setError(e.status === 404 ? 'This submission was not found.' : e.message))
  }, [id, live, bump])

  const upload = async (item, file) => {
    try {
      await addSubmissionPhoto(s.id, item.id, file)
      toast('Photo added')
      refresh()
    } catch (err) {
      toast(firstError(err))
    }
  }

  if (error)
    return (
      <DashboardShell active="My Recycling">
        <Empty title={error}>
          <Link to="/dashboard/recycling" className="font-semibold text-forest underline">
            Back to my recycling
          </Link>
        </Empty>
      </DashboardShell>
    )

  return (
    <DashboardShell active="My Recycling">
      {!s ? (
        <Loading h="h-96" />
      ) : (
        <div className="space-y-4">
          <Link to="/dashboard/recycling" className="text-xs font-semibold text-forest underline">
            ← My recycling
          </Link>
          <header className={`${panel} flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between`}>
            <div className="space-y-2">
              <p className="text-xs font-semibold uppercase tracking-wide text-ink/50">{s.method === 'pickup' ? 'Pickup' : 'Drop-off code: show it at the counter'}</p>
              <p className="font-mono text-3xl font-bold tracking-wider text-forest">{s.submission_code}</p>
              <p className="text-sm text-ink/70">
                {s.center?.name} · {fmtDate(s.planned_date)}
                {s.time_slot ? ` · ${s.time_slot.name} ${s.time_slot.start_time}–${s.time_slot.end_time}` : ''}
              </p>
              {s.pickup && (
                <p className="text-xs text-ink/60">
                  Pickup {s.pickup.request_code}: {s.pickup.status_label}{' '}
                  <Link to={`/dashboard/collections/${s.pickup.id}`} className="font-semibold text-forest underline">
                    Track it
                  </Link>
                </p>
              )}
            </div>
            <SubmissionBadge status={s.status} size="lg" />
          </header>

          {s.deposit && (
            <Link to={`/dashboard/waste-bank/deposits/${s.deposit.id}`} className={`${panel} flex flex-wrap items-center justify-between gap-2 p-4 hover:bg-sage-50`}>
              <span className="text-sm">
                <span aria-hidden="true">৳ </span>Waste bank deposit <span className="font-mono text-xs">{s.deposit.deposit_code}</span>: <b>{s.deposit.status_label}</b>
                {s.deposit.status === 'credited' && <> · {bdt(s.deposit.total_value)} · {s.deposit.points} pts</>}
              </span>
              <span className="text-sm font-semibold text-forest underline">See how it was calculated</span>
            </Link>
          )}
          <section className={`${panel} p-5`} aria-label="Progress">
            <StageSteps stage={s.stage} />
            {s.reason && ['rejected', 'cancelled', 'expired'].includes(s.status) && <p className="mt-2 text-sm text-ink/70">Reason: {s.reason}</p>}
          </section>

          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Received', fmtKg(s.totals.received_kg)],
              ['Accepted', fmtKg(s.totals.accepted_kg)],
              ['Recycled', fmtKg(s.totals.recycled_kg)],
              ['In process', fmtKg(s.totals.in_process_kg)],
            ].map(([label, value]) => (
              <div key={label} className={`${panel} p-4`}>
                <dt className="text-xs font-semibold uppercase tracking-wide text-ink/50">{label}</dt>
                <dd className="mt-1 font-serif text-2xl text-forest tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>

          {editing && <EditForm s={s} onSaved={() => (setEditing(false), refresh())} onCancel={() => setEditing(false)} />}

          <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            <section className={`${panel} p-5`} aria-labelledby="items-h">
              <h2 id="items-h" className="mb-2 font-serif text-xl text-forest">
                Materials
              </h2>
              <ul className="divide-y divide-ink/10">
                {s.items.map((i) => (
                  <li key={i.id} className="space-y-2 py-3">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="font-semibold text-forest">{materialName(i)}</p>
                        <p className="text-xs text-ink/60">
                          You estimated {estimateText(i)}
                          {i.original ? ` · you entered ${i.original.item ?? i.original.category}; the center changed it` : ''}
                          {i.added_by_center ? ' · added by the center' : ''}
                        </p>
                      </div>
                      <GradeBadge grade={i.grade} />
                    </div>
                    {i.received_weight_kg != null && (
                      <p className="text-sm text-ink/75">
                        Weighed {fmtKg(i.received_weight_kg)}: {fmtKg(i.accepted_weight_kg)} accepted, {fmtKg(i.rejected_weight_kg)} rejected
                        {i.grade_reason_label ? ` (${i.grade_reason_label}${i.grade_reason_text ? `: ${i.grade_reason_text}` : ''})` : ''}
                      </p>
                    )}
                    {i.processing && (
                      <p className="text-xs font-semibold text-forest">
                        <span aria-hidden="true">{i.processing.label === 'Recycled' ? '★ ' : '⚙ '}</span>
                        {i.processing.label}
                        {i.processing.recycled_kg != null ? `: ${fmtKg(i.processing.recycled_kg)}` : ''}
                      </p>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                      {i.photos.map((p) => (
                        <figure key={p.id} className="w-24">
                          {p.url && <img src={p.url} alt={`Photo of ${materialName(i)}`} className="h-20 w-24 rounded-lg object-cover ring-1 ring-ink/10" />}
                          <figcaption className="text-[10px] text-ink/50">{p.taken_by === 'center' ? 'At the center' : 'Your photo'}</figcaption>
                          {p.tip && <p className="text-[11px] text-[#7A4A05]">{p.tip}</p>}
                          {s.editable && p.taken_by === 'resident' && (
                            <button type="button" className="text-[11px] font-semibold text-red-700 underline" onClick={() => deleteSubmissionPhoto(s.id, p.id).then(refresh).catch((e) => toast(firstError(e)))}>
                              Remove
                            </button>
                          )}
                        </figure>
                      ))}
                      {['draft', 'submitted', 'accepted'].includes(s.status) && i.photos.filter((p) => p.taken_by === 'resident').length < 3 && (
                        <label className="btn-outline cursor-pointer px-3 py-1.5 text-xs">
                          + Photo
                          <input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={(e) => (e.target.files?.[0] && upload(i, e.target.files[0]), (e.target.value = ''))} />
                        </label>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            </section>
            <div className={`space-y-4 ${fillColumn}`}>
              <section className={`${panel} p-5`} aria-labelledby="tl-h">
                <h2 id="tl-h" className="mb-3 font-serif text-xl text-forest">
                  Timeline
                </h2>
                <Timeline history={s.history} />
              </section>
              {s.editable && !editing && (
                <section className={`${panel} p-5`}>
                  <p className="text-sm text-ink/70">You can change the day, quantities or note until the center accepts it.</p>
                  <button type="button" onClick={() => setEditing(true)} className="btn-outline mt-2 px-4 py-2 text-xs">
                    Change
                  </button>
                </section>
              )}
              {s.cancellable && (
                <section className={`${panel} p-5`}>
                  <p className="text-sm text-ink/70">Plans changed? You can cancel until the center has received it.</p>
                  <button type="button" onClick={() => setCancel(true)} className="btn-outline mt-2 px-4 py-2 text-xs text-red-700">
                    Cancel submission
                  </button>
                </section>
              )}
            </div>
          </div>
          <ConfirmDialog
            open={cancel}
            title="Cancel this submission?"
            confirmLabel="Cancel submission"
            cancelLabel="Keep it"
            danger
            busy={busy}
            onCancel={() => setCancel(false)}
            onConfirm={async () => {
              setBusy(true)
              try {
                await cancelSubmission(s.id, reason)
                toast('Cancelled')
                setCancel(false)
                refresh()
              } catch (err) {
                toast(firstError(err))
              } finally {
                setBusy(false)
              }
            }}
          >
            {s.method === 'pickup' && <p className="mb-2">The pickup is cancelled too.</p>}
            <label className="block text-sm font-semibold">
              Reason (optional)
              <input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} className={`${inputClass()} mt-1`} />
            </label>
          </ConfirmDialog>
        </div>
      )}
    </DashboardShell>
  )
}
