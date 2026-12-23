import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminAssignCleanup, adminGetCleanup, adminReviewCompletion, setCleanupStatus } from '../../api'
import { FormError, inputClass } from '../AuthLayout'
import ReportsMap from '../reports/ReportsMap'
import { formatDate, PriorityBadge, StatusBadge } from '../reports/reportKit'
import { useToast } from '../ui/Toast'
import { BeforeAfter, CleanupBadge, errorText, fromLocalInput, ReviewBadge, toLocalInput } from './cleanupKit'

function Block({ title, children }) {
  return (
    <section className="space-y-3 border-t border-ink/10 pt-5">
      <h3 className="font-semibold text-forest">{title}</h3>
      {children}
    </section>
  )
}

/** One small form per staff action; `run` returns the updated assignment. */
function ActionForm({ label, children, onSubmit, danger = false, disabled = false }) {
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const submit = async (e) => {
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
  }
  return (
    <form onSubmit={submit} className="space-y-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10">
      {children}
      <FormError message={error} />
      <button
        type="submit"
        disabled={busy || disabled}
        className={`rounded-full px-4 py-2 text-xs font-semibold text-white disabled:opacity-50 ${danger ? 'bg-red-700 hover:bg-red-800' : 'bg-forest hover:bg-forest-700'}`}
      >
        {busy ? 'Saving…' : label}
      </button>
    </form>
  )
}

function CompletionReview({ assignment, onDone }) {
  const toast = useToast()
  const [decision, setDecision] = useState('approve')
  const [notes, setNotes] = useState('')
  return (
    <ActionForm
      label={{ approve: 'Approve completion', reject: 'Reject completion', request_evidence: 'Request more evidence' }[decision]}
      danger={decision === 'reject'}
      disabled={decision !== 'approve' && !notes.trim()}
      onSubmit={async () => {
        onDone(await adminReviewCompletion(assignment.id, decision, notes))
        toast(decision === 'approve' ? 'Completion approved; the report is resolved' : 'Sent back to the collector')
      }}
    >
      <fieldset className="flex flex-wrap gap-2">
        <legend className="sr-only">Decision</legend>
        {[
          ['approve', 'Approve'],
          ['request_evidence', 'More evidence'],
          ['reject', 'Reject'],
        ].map(([value, text]) => (
          <label key={value} className={`cursor-pointer rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ${decision === value ? 'bg-forest text-white ring-forest' : 'text-forest ring-forest/30'}`}>
            <input type="radio" name="decision" value={value} checked={decision === value} onChange={() => setDecision(value)} className="sr-only" />
            {text}
          </label>
        ))}
      </fieldset>
      <textarea
        value={notes}
        onChange={(e) => setNotes(e.target.value)}
        maxLength={2000}
        placeholder={decision === 'approve' ? 'Review notes (optional)' : 'What is missing or needs redoing? (required)'}
        className={`${inputClass()} min-h-[70px]`}
        aria-label="Review notes"
      />
    </ActionForm>
  )
}

export default function CleanupDrawer({ assignmentId, collectors = [], onClose, onChanged }) {
  const toast = useToast()
  const [a, setA] = useState(null)
  const [error, setError] = useState('')
  const [when, setWhen] = useState('')
  const [collectorId, setCollectorId] = useState('')
  const [note, setNote] = useState('')
  const [reason, setReason] = useState('')
  const closeRef = useRef(null)

  useEffect(() => {
    if (!assignmentId) return
    setA(null)
    setError('')
    adminGetCleanup(assignmentId)
      .then((data) => {
        setA(data)
        setWhen(toLocalInput(data.scheduled_at))
      })
      .catch((e) => setError(e.message))
    closeRef.current?.focus()
  }, [assignmentId])

  useEffect(() => {
    if (!assignmentId) return
    const onKey = (e) => e.key === 'Escape' && onClose()
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [assignmentId, onClose])

  if (!assignmentId) return null

  const updated = (next) => {
    setA(next)
    setWhen(toLocalInput(next.scheduled_at))
    onChanged?.()
  }

  return (
    <div className="fixed inset-0 z-50 flex justify-end" role="dialog" aria-modal="true" aria-label="Cleanup assignment">
      <button type="button" className="absolute inset-0 bg-ink/40 backdrop-blur-sm" onClick={onClose} aria-label="Close" tabIndex={-1} />
      <div className="relative h-full w-full max-w-2xl overflow-y-auto bg-[#FBFAF5] p-5 shadow-2xl sm:p-6">
        <button ref={closeRef} type="button" onClick={onClose} className="absolute right-4 top-4 rounded-lg px-2 py-1 text-xl text-ink/60 hover:bg-ink/5" aria-label="Close panel">
          ×
        </button>
        {error ? (
          <FormError message={error} />
        ) : !a ? (
          <div className="h-[420px] animate-pulse rounded-2xl bg-ink/[0.04]" aria-busy="true" />
        ) : (
          <div className="space-y-5">
            <header className="space-y-2 pr-8">
              <p className="text-xs font-semibold text-ink/50">
                Cleanup #{a.id} · <Link to={`/admin/waste-report-verification/${a.report.id}`} className="hover:underline">{a.report.reference_number}</Link>
              </p>
              <h2 className="font-serif text-3xl leading-tight text-forest">{a.report.title}</h2>
              <div className="flex flex-wrap items-center gap-2">
                <CleanupBadge status={a.status} label={a.status_label} />
                <ReviewBadge review={a.completion_review} />
                <StatusBadge status={a.report.status} label={`Report: ${a.report.status_label}`} />
                <PriorityBadge priority={a.priority} />
              </div>
            </header>

            <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
              {[
                ['Collector', a.collector ? `${a.collector.name}${a.collector.phone ? ` · ${a.collector.phone}` : ''}` : 'Not assigned'],
                ['Vehicle', a.vehicle ? `${a.vehicle.vehicle_code} (${a.vehicle.registration_number})` : 'None'],
                ['Scheduled', a.scheduled_at ? formatDate(a.scheduled_at, true) : 'Not scheduled'],
                ['Assigned by', a.assigned_by ? `${a.assigned_by.name}, ${formatDate(a.assigned_at || a.created_at, true)}` : '—'],
                ['Started', a.started_at ? formatDate(a.started_at, true) : '—'],
                ['Completed', a.completed_at ? formatDate(a.completed_at, true) : '—'],
              ].map(([k, v]) => (
                <div key={k}>
                  <dt className="text-xs text-ink/55">{k}</dt>
                  <dd className="font-medium text-ink">{v}</dd>
                </div>
              ))}
            </dl>
            {a.reassigned_from && <p className="text-xs text-ink/60">Reassigned from {a.reassigned_from.collector} (job #{a.reassigned_from.id}).</p>}
            {a.instructions && <p className="rounded-xl bg-white/70 p-3 text-sm text-ink/80 ring-1 ring-ink/[0.06]">{a.instructions}</p>}
            {a.cancellation_reason && <p className="rounded-xl bg-red-50 p-3 text-sm text-red-800">Cancelled: {a.cancellation_reason}</p>}

            <div className="h-[220px] overflow-hidden rounded-2xl ring-1 ring-ink/10">
              <ReportsMap reports={[a.report]} />
            </div>

            {(a.can.schedule || a.can.assign || a.can.cancel) && (
              <Block title="Manage">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  {a.can.schedule && (
                    <ActionForm
                      label={a.scheduled_at ? 'Reschedule' : 'Schedule'}
                      disabled={!when}
                      onSubmit={async () => {
                        updated(await setCleanupStatus(a.id, { status: 'scheduled', scheduled_at: fromLocalInput(when) }))
                        toast(a.scheduled_at ? 'Cleanup rescheduled' : 'Cleanup scheduled')
                      }}
                    >
                      <label htmlFor="cd-when" className="text-xs font-semibold text-ink/70">
                        Cleanup date and time
                      </label>
                      <input id="cd-when" type="datetime-local" value={when} min={toLocalInput(new Date().toISOString())} onChange={(e) => setWhen(e.target.value)} className={inputClass()} />
                    </ActionForm>
                  )}
                  {a.can.assign && (
                    <ActionForm
                      label={a.collector ? 'Reassign' : 'Assign'}
                      disabled={!collectorId}
                      onSubmit={async () => {
                        const next = await adminAssignCleanup(a.id, { collector_id: Number(collectorId), note: note || null })
                        toast(`Assigned to ${next.collector?.name}`)
                        setCollectorId('')
                        setNote('')
                        updated(next)
                      }}
                    >
                      <label htmlFor="cd-collector" className="text-xs font-semibold text-ink/70">
                        {a.collector ? 'New collector' : 'Collector'}
                      </label>
                      <select id="cd-collector" value={collectorId} onChange={(e) => setCollectorId(e.target.value)} className={inputClass()}>
                        <option value="">Choose…</option>
                        {collectors
                          .filter((c) => c.id !== a.collector?.id)
                          .map((c) => (
                            <option key={c.id} value={c.id}>
                              {c.name} ({c.open_cleanups} open)
                            </option>
                          ))}
                      </select>
                      <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} placeholder="Note (optional)" className={inputClass()} aria-label="Assignment note" />
                    </ActionForm>
                  )}
                  {a.can.cancel && (
                    <ActionForm
                      label="Cancel cleanup"
                      danger
                      disabled={!reason.trim()}
                      onSubmit={async () => {
                        updated(await setCleanupStatus(a.id, { status: 'cancelled', reason }))
                        toast('Cleanup cancelled; the report is ready for a new assignment')
                      }}
                    >
                      <label htmlFor="cd-reason" className="text-xs font-semibold text-ink/70">
                        Reason for cancelling
                      </label>
                      <input id="cd-reason" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} className={inputClass()} />
                    </ActionForm>
                  )}
                </div>
              </Block>
            )}

            <Block title="Before and after">
              <BeforeAfter evidence={a.evidence} />
            </Block>

            <Block title="Completion">
              {a.completion_notes && (
                <p className="rounded-xl bg-white/70 p-3 text-sm text-ink/80 ring-1 ring-ink/[0.06]">
                  <span className="font-semibold">Collector's notes:</span> {a.completion_notes}
                </p>
              )}
              {a.can.review_completion ? (
                <CompletionReview assignment={a} onDone={updated} />
              ) : (
                <p className="text-sm text-ink/60">{a.status === 'completed' ? 'This completion has been reviewed.' : 'The collector has not submitted the cleanup yet.'}</p>
              )}
              {a.completion_reviews?.length > 0 && (
                <ol className="space-y-2">
                  {a.completion_reviews.map((r) => (
                    <li key={r.id} className="rounded-xl bg-white/70 p-3 text-xs text-ink/70 ring-1 ring-ink/[0.06]">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span>
                          Submitted {formatDate(r.submitted_at, true)} by {r.submitted_by ?? 'collector'}
                        </span>
                        <ReviewBadge review={r} />
                      </div>
                      {r.submission_notes && <p className="mt-1 text-ink/80">“{r.submission_notes}”</p>}
                      {r.reviewed_at && (
                        <p className="mt-1">
                          Reviewed {formatDate(r.reviewed_at, true)} by {r.reviewed_by}
                          {r.review_notes ? `: ${r.review_notes}` : ''}
                        </p>
                      )}
                    </li>
                  ))}
                </ol>
              )}
            </Block>
          </div>
        )}
      </div>
    </div>
  )
}
