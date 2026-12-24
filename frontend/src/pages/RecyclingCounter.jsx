import { useCallback, useEffect, useState } from 'react'
import {
  acceptSubmission,
  addCenterPhoto,
  centerSubmission,
  centerSubmissionGuides,
  centerSubmissions,
  completeSubmission,
  findSubmission,
  receiveSubmission,
  recyclingMaterials,
  rejectSubmission,
  saveSubmissionItems,
} from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import {
  Empty,
  GRADES,
  GRADE_REASONS,
  GradeBadge,
  GuideList,
  Loading,
  SubmissionBadge,
  Timeline,
  estimateText,
  firstError,
  fmtDate,
  materialName,
  selectClass,
} from '../components/recycling/recyclingKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

const num = (v) => (v === '' || v == null ? null : Number(v))
const toRow = (i) => ({
  id: i.id, waste_category_id: i.category?.id, waste_item_id: i.item?.id ?? null, label: materialName(i), estimate: estimateText(i), original: i.original,
  received_weight_kg: i.received_weight_kg ?? '', rejected_weight_kg: i.rejected_weight_kg ?? '', grade: i.grade ?? '', grade_reason: i.grade_reason ?? '', grade_reason_text: i.grade_reason_text ?? '',
  note: i.note ?? '', photos: i.photos, suggestion: i.suggestion, suggestion_shown: false, suggestion_before_choice: false, added: i.added_by_center,
})

/** The AI line under a material: only a hint, never selected for staff. */
function AiHint({ row, afterChoice, onKeep, onChange }) {
  const s = row.suggestion
  if (!s) return null
  const hidden = afterChoice && !row.grade && s.state === 'suggestion'
  if (hidden) return <p className="text-xs text-ink/55">Choose a grade first; the AI hint shows after.</p>
  const differs = s.state === 'suggestion' && row.grade && row.grade !== s.grade
  const tone = s.state === 'suggestion' ? 'bg-sage-50 text-forest' : s.state === 'unavailable' ? 'bg-ink/5 text-ink/60' : 'bg-[#FDF3E1] text-[#7A4A05]'
  return (
    <div className={`rounded-lg px-3 py-2 text-xs ${tone}`} role="status">
      <span aria-hidden="true">{s.state === 'suggestion' ? '✦ ' : 'ⓘ '}</span>
      {s.message}
      {differs && afterChoice && (
        <span className="ml-2 inline-flex gap-2">
          <span>You chose {row.grade === 'rejected' ? 'Rejected' : `grade ${row.grade}`}.</span>
          <button type="button" className="font-semibold underline" onClick={onKeep}>
            Keep mine
          </button>
          <button type="button" className="font-semibold underline" onClick={() => onChange(s.grade)}>
            Change to {s.grade}
          </button>
        </span>
      )}
    </div>
  )
}

function Counter({ id, version, onClose }) {
  const toast = useToast()
  const [s, setS] = useState(null)
  const [rows, setRows] = useState([])
  const [guides, setGuides] = useState([])
  const [cats, setCats] = useState([])
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [confirm, setConfirm] = useState(null) // { warnings, then }
  const [reject, setReject] = useState(false)
  const [reason, setReason] = useState('')
  const [dirty, setDirty] = useState(false)

  const apply = useCallback((x) => {
    setS(x)
    setRows((old) => (dirty && old.length ? old.map((r) => ({ ...r, ...(x.items.find((i) => i.id === r.id) ? { photos: x.items.find((i) => i.id === r.id).photos, suggestion: x.items.find((i) => i.id === r.id).suggestion } : {}) })) : x.items.map(toRow)))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dirty])
  useEffect(() => {
    centerSubmission(id)
      .then((x) => (apply(x), setError('')))
      .catch((e) => setError(e.message))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id, version])
  useEffect(() => {
    centerSubmissionGuides(id)
      .then(setGuides)
      .catch(() => {})
    recyclingMaterials()
      .then((m) => setCats(m.materials))
      .catch(() => setCats([]))
  }, [id])

  const edit = (idx, k, v) => (setDirty(true), setRows((rs) => rs.map((r, i) => (i === idx ? { ...r, [k]: v } : r))))
  const pickGrade = (idx, g) =>
    setRows((rs) =>
      rs.map((r, i) => {
        if (i !== idx) return r
        const shown = r.suggestion?.state === 'suggestion'
        return { ...r, grade: g, grade_reason: ['C', 'rejected'].includes(g) ? r.grade_reason : '', suggestion_shown: r.suggestion_shown || shown, suggestion_before_choice: r.suggestion_before_choice || (shown && !s?.suggestion_after_choice) }
      }),
    ) || setDirty(true)
  const payload = () =>
    rows.map((r) => {
      const received = num(r.received_weight_kg)
      const rejected = r.grade === 'rejected' ? received : num(r.rejected_weight_kg) ?? (received != null ? 0 : null)
      return {
        id: r.id ?? null, waste_category_id: Number(r.waste_category_id), waste_item_id: r.waste_item_id || null,
        received_weight_kg: received, rejected_weight_kg: rejected, accepted_weight_kg: received != null && rejected != null ? Math.round((received - rejected) * 100) / 100 : null,
        grade: received === 0 ? null : r.grade || null, grade_reason: r.grade_reason || null, grade_reason_text: r.grade_reason_text || null, note: r.note || null,
        suggestion_shown: r.suggestion_shown, suggestion_before_choice: r.suggestion_before_choice,
      }
    })

  const act = async (fn, msg) => {
    setBusy(true)
    setError('')
    try {
      const x = await fn()
      if (x) (setDirty(false), setS(x), setRows(x.items.map(toRow)))
      toast(msg)
    } catch (err) {
      if (err.requiresConfirmation) setConfirm({ warnings: err.details?.warnings ?? [err.message], retry: fn })
      else setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  if (error && !s) return <FormError message={error} />
  if (!s) return <Loading h="h-96" />
  const received = s.status === 'received'
  return (
    <section className={`${panel} space-y-4 p-4 sm:p-5`} aria-labelledby="counter-h">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="font-mono text-2xl font-bold tracking-wider text-forest" id="counter-h">
            {s.submission_code}
          </p>
          <p className="text-sm text-ink/65">
            {s.resident?.first_name} · {s.method === 'pickup' ? `Pickup ${s.pickup?.request_code ?? ''} (${s.pickup?.status_label ?? ''})` : 'Drop-off'} · {fmtDate(s.planned_date)} · {s.center?.name}
          </p>
          {s.notes && <p className="text-sm text-ink/70">“{s.notes}”</p>}
        </div>
        <div className="flex items-center gap-2">
          <SubmissionBadge status={s.status} size="lg" />
          <button type="button" onClick={onClose} className="text-xs font-semibold text-forest underline">
            Close
          </button>
        </div>
      </div>
      <FormError message={error} />

      {['submitted', 'accepted'].includes(s.status) && (
        <div className="flex flex-wrap gap-2">
          {s.status === 'submitted' && (
            <button type="button" disabled={busy} className="btn-outline px-5 py-3 text-sm" onClick={() => act(() => acceptSubmission(s.id), 'Accepted')}>
              ✓ Accept
            </button>
          )}
          <button type="button" disabled={busy} className="btn-primary px-6 py-3 text-sm" onClick={() => act(() => receiveSubmission(s.id), 'Received: weigh and grade each material')}>
            ↓ Receive now
          </button>
          <button type="button" disabled={busy} className="btn-outline px-5 py-3 text-sm text-red-700" onClick={() => setReject(true)}>
            ✕ Reject
          </button>
        </div>
      )}

      <ul className="space-y-3">
        {rows.map((r, idx) => {
          const kg = num(r.received_weight_kg)
          const rej = r.grade === 'rejected' ? kg : num(r.rejected_weight_kg)
          const acc = kg != null && rej != null ? Math.round((kg - rej) * 100) / 100 : null
          return (
            <li key={r.id ?? `new-${idx}`} className="space-y-3 rounded-xl p-3 ring-1 ring-ink/10">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p className="font-semibold text-forest">{r.label}</p>
                  <p className="text-xs text-ink/60">
                    {r.added ? 'Added at the counter' : `Resident: ${r.estimate}`}
                    {r.original ? ` · entered as ${r.original.item ?? r.original.category}` : ''}
                  </p>
                </div>
                <GradeBadge grade={r.grade} />
              </div>
              {received && (
                <>
                  <div className="grid gap-3 sm:grid-cols-4">
                    <label className="text-xs font-semibold text-ink/70">
                      Material
                      <select value={r.waste_category_id ?? ''} onChange={(e) => (edit(idx, 'waste_category_id', Number(e.target.value)), edit(idx, 'waste_item_id', null), edit(idx, 'label', cats.find((c) => String(c.id) === e.target.value)?.name ?? r.label))} className={`${selectClass()} mt-1`}>
                        {cats.map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.name}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="text-xs font-semibold text-ink/70">
                      Received kg
                      <input type="number" inputMode="decimal" min="0" step="0.01" value={r.received_weight_kg} onChange={(e) => edit(idx, 'received_weight_kg', e.target.value)} className={`${inputClass()} mt-1 text-lg`} />
                    </label>
                    <label className="text-xs font-semibold text-ink/70">
                      Rejected kg
                      <input type="number" inputMode="decimal" min="0" step="0.01" value={r.grade === 'rejected' ? r.received_weight_kg : r.rejected_weight_kg} disabled={r.grade === 'rejected'} onChange={(e) => edit(idx, 'rejected_weight_kg', e.target.value)} className={`${inputClass()} mt-1 text-lg`} />
                    </label>
                    <p className="self-end pb-2 text-sm">
                      Accepted: <span className="font-semibold tabular-nums">{acc == null ? '–' : `${acc} kg`}</span>
                      {acc != null && acc < 0 && <span className="block text-xs font-semibold text-red-700">Rejected is more than received.</span>}
                    </p>
                  </div>
                  {kg === 0 ? (
                    <p className="text-xs text-ink/60">0 kg: this material did not arrive (no record is made).</p>
                  ) : (
                    <fieldset>
                      <legend className="mb-1 text-xs font-semibold text-ink/70">Grade (you decide)</legend>
                      <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" role="radiogroup" aria-label={`Grade for ${r.label}`}>
                        {GRADES.map((g) => (
                          <button
                            key={g.value}
                            type="button"
                            role="radio"
                            aria-checked={r.grade === g.value}
                            onClick={() => pickGrade(idx, g.value)}
                            className={`rounded-xl px-3 py-3 text-left text-sm ring-1 transition ${r.grade === g.value ? `${g.tone} ring-2` : 'bg-white ring-ink/15 hover:bg-sage-50'}`}
                          >
                            <span className="block font-semibold">
                              <span aria-hidden="true">{g.icon} </span>
                              {g.label}
                            </span>
                            <span className="block text-[11px] opacity-75">{g.hint}</span>
                          </button>
                        ))}
                      </div>
                    </fieldset>
                  )}
                  {['C', 'rejected'].includes(r.grade) && (
                    <div className="grid gap-2 sm:grid-cols-2">
                      <label className="text-xs font-semibold text-ink/70">
                        Reason
                        <select value={r.grade_reason} onChange={(e) => edit(idx, 'grade_reason', e.target.value)} className={`${selectClass()} mt-1`}>
                          <option value="">Choose…</option>
                          {GRADE_REASONS.map((g) => (
                            <option key={g.value} value={g.value}>
                              {g.label}
                            </option>
                          ))}
                        </select>
                      </label>
                      {r.grade_reason === 'other' && (
                        <label className="text-xs font-semibold text-ink/70">
                          Describe
                          <input value={r.grade_reason_text} maxLength={255} onChange={(e) => edit(idx, 'grade_reason_text', e.target.value)} className={`${inputClass()} mt-1`} />
                        </label>
                      )}
                    </div>
                  )}
                  <AiHint row={r} afterChoice={s.suggestion_after_choice} onKeep={() => edit(idx, 'suggestion_shown', true)} onChange={(g) => pickGrade(idx, g)} />
                  <details>
                    <summary className="cursor-pointer text-xs font-semibold text-forest">Grading guide</summary>
                    <div className="mt-2">
                      <GuideList guides={guides} categoryId={r.waste_category_id} compact />
                    </div>
                  </details>
                </>
              )}
              <div className="flex flex-wrap items-center gap-2">
                {r.photos?.map((p) => (
                  <figure key={p.id} className="w-24">
                    {p.url && <img src={p.url} alt={`${p.taken_by} photo of ${r.label}`} className="h-20 w-24 rounded-lg object-cover ring-1 ring-ink/10" />}
                    <figcaption className="text-[10px] text-ink/50">{p.taken_by === 'center' ? 'Center' : 'Resident'}</figcaption>
                    {p.check?.message && <p className="text-[10px] text-ink/65">{p.check.status === 'pending' ? 'Checking…' : p.check.message}</p>}
                  </figure>
                ))}
                {received && r.id && (r.photos?.filter((p) => p.taken_by === 'center').length ?? 0) < 3 && (
                  <label className="btn-outline cursor-pointer px-3 py-2 text-xs">
                    📷 Photo
                    <input
                      type="file"
                      accept="image/jpeg,image/png,image/webp"
                      capture="environment"
                      className="sr-only"
                      onChange={(e) => {
                        const f = e.target.files?.[0]
                        e.target.value = ''
                        if (f) addCenterPhoto(s.id, r.id, f).then(() => toast('Photo added: checking it…')).catch((err) => toast(firstError(err)))
                      }}
                    />
                  </label>
                )}
              </div>
            </li>
          )
        })}
      </ul>

      {received && (
        <div className="flex flex-wrap gap-2">
          <button type="button" className="btn-outline px-4 py-2 text-xs" onClick={() => (setDirty(true), setRows((rs) => [...rs, { id: null, waste_category_id: cats[0]?.id, waste_item_id: null, label: cats[0]?.name ?? 'Material', estimate: '', received_weight_kg: '', rejected_weight_kg: '', grade: '', grade_reason: '', grade_reason_text: '', note: '', photos: [], suggestion: null, added: true }]))}>
            + Material that arrived
          </button>
          <span className="flex-1" />
          <button type="button" disabled={busy} className="btn-outline px-5 py-3 text-sm" onClick={() => act(() => saveSubmissionItems(s.id, payload()), 'Saved')}>
            Save
          </button>
          <button type="button" disabled={busy} className="btn-primary px-6 py-3 text-sm" onClick={() => act(() => completeSubmission(s.id, payload()), 'Completed: records saved')}>
            {busy ? 'Saving…' : '★ Complete'}
          </button>
        </div>
      )}

      <details>
        <summary className="cursor-pointer text-xs font-semibold text-forest">History</summary>
        <div className="mt-2">
          <Timeline history={s.history} />
        </div>
      </details>

      <ConfirmDialog
        open={!!confirm}
        title="Check the weights"
        confirmLabel="Yes, the weights are right"
        busy={busy}
        onCancel={() => setConfirm(null)}
        onConfirm={() => {
          const p = payload()
          const fn = s.status === 'received' ? () => completeSubmission(s.id, p, true) : confirm.retry
          setConfirm(null)
          act(fn, 'Completed: records saved')
        }}
      >
        <ul className="list-disc space-y-1 pl-5">
          {confirm?.warnings?.map((w) => (
            <li key={w}>{w}</li>
          ))}
        </ul>
      </ConfirmDialog>
      <ConfirmDialog
        open={reject}
        title="Reject this submission"
        confirmLabel="Reject"
        danger
        busy={busy}
        onCancel={() => setReject(false)}
        onConfirm={() => {
          if (!reason.trim()) return setError('Give a reason; the resident sees it.')
          setReject(false)
          act(() => rejectSubmission(s.id, reason.trim()), 'Rejected')
        }}
      >
        <label className="block text-sm font-semibold">
          Reason (the resident sees it)
          <input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} className={`${inputClass()} mt-1`} />
        </label>
      </ConfirmDialog>
    </section>
  )
}

/** STEP 18: the center's counter (tablet friendly): expected deliveries, find by code, weigh, photograph, grade, complete. Live. */
export default function RecyclingCounter() {
  const live = useLiveVersion(['recycling-submissions'])
  const [view, setView] = useState('expected')
  const [date, setDate] = useState('')
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [code, setCode] = useState('')
  const [findError, setFindError] = useState('')
  const [open, setOpen] = useState(null)

  useEffect(() => {
    centerSubmissions({ view, date: view === 'expected' ? date : '' })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [view, date, live])
  const find = async (e) => {
    e.preventDefault()
    setFindError('')
    try {
      const s = await findSubmission(code.trim())
      setOpen(s.id)
      setCode('')
    } catch (err) {
      setFindError(err.message)
    }
  }
  const today = res?.meta?.today

  return (
    <DashboardShell active="Recycling Counter">
      <div className="space-y-4">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Recycling counter</h1>
            <p className="text-sm text-ink/65">Find the code, weigh, photograph, grade, complete. You decide every grade.</p>
          </div>
          <form onSubmit={find} className="flex w-full max-w-md gap-2" role="search">
            <label className="sr-only" htmlFor="code">
              Submission code
            </label>
            <input id="code" value={code} onChange={(e) => setCode(e.target.value.toUpperCase())} placeholder="RS-260105-ABCDE" className={`${inputClass(findError)} font-mono text-lg`} autoComplete="off" />
            <button type="submit" className="btn-primary px-5 py-2.5 text-sm" disabled={!code.trim()}>
              Find
            </button>
          </form>
        </header>
        {findError && <p className="text-sm font-medium text-red-700" role="alert">{findError}</p>}
        {today && (
          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Expected today', today.expected_today],
              ['Waiting for you', today.waiting_decision],
              ['At the counter', today.at_counter],
              ['Completed today', today.completed_today],
            ].map(([label, value]) => (
              <div key={label} className={`${panel} p-4`}>
                <dt className="text-xs font-semibold uppercase tracking-wide text-ink/50">{label}</dt>
                <dd className="mt-1 font-serif text-3xl text-forest tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>
        )}
        <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)]">
          <section aria-label="Submissions" className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              {[
                ['expected', 'Expected'],
                ['open', 'All open'],
                ['all', 'History'],
              ].map(([k, label]) => (
                <button key={k} type="button" aria-pressed={view === k} onClick={() => setView(k)} className={`rounded-xl px-3 py-1.5 text-xs font-semibold ${view === k ? 'bg-forest text-white' : 'bg-white ring-1 ring-ink/10'}`}>
                  {label}
                </button>
              ))}
              {view === 'expected' && <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={`${inputClass()} w-40 py-1.5 text-xs`} aria-label="Day" />}
            </div>
            <FormError message={error} />
            {!res && !error && <Loading h="h-40" />}
            {res?.data?.length === 0 && <Empty title="Nothing here">No submissions in this list.</Empty>}
            {res?.data?.map((s) => (
              <button key={s.id} type="button" onClick={() => setOpen(s.id)} aria-current={open === s.id ? 'true' : undefined} className={`${panel} block w-full p-4 text-left transition hover:ring-forest/30 ${open === s.id ? 'ring-2 ring-forest' : ''}`}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <p className="font-mono font-semibold text-forest">{s.submission_code}</p>
                  <SubmissionBadge status={s.status} />
                </div>
                <p className="text-xs text-ink/60">
                  {s.resident?.first_name} · {fmtDate(s.planned_date)} · {s.method === 'pickup' ? 'Pickup' : 'Drop-off'} · {s.items.map(materialName).join(', ')}
                </p>
              </button>
            ))}
          </section>
          <div>{open ? <Counter key={open} id={open} version={live} onClose={() => setOpen(null)} /> : <Empty title="Choose a submission">Or type the resident's code above.</Empty>}</div>
        </div>
      </div>
    </DashboardShell>
  )
}
