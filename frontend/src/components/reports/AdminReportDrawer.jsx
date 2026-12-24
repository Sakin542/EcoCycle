import { useEffect, useRef, useState } from 'react'
import { adminAddReportNote, adminAssignReport, adminGetReport, adminSetReportPriority, adminSetReportStatus } from '../../api'
import { FormError, inputClass } from '../AuthLayout'
import { useToast } from '../ui/Toast'
import { AiPhotos, AiSuggestion } from './AiAnalysis'
import ReportsMap from './ReportsMap'
import { formatDate, PRIORITIES, PriorityBadge, StatusBadge, StatusTimeline } from './reportKit'
import { useLiveVersion } from '../../live'

const ASSIGNABLE = ['verified', 'assigned', 'in_progress']

function Block({ title, children }) {
  return (
    <section className="space-y-3 border-t border-ink/10 pt-5">
      <h3 className="font-semibold text-forest">{title}</h3>
      {children}
    </section>
  )
}

function StatusActions({ report, onDone }) {
  const toast = useToast()
  const [target, setTarget] = useState(null)
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setTarget(null)
    setReason('')
    setNote('')
    setError('')
  }, [report.id, report.status])

  // Assigned is reached through assignment, not a plain status change.
  const options = report.next_statuses.filter((s) => s.value !== 'assigned' || report.assignee)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const updated = await adminSetReportStatus(report.id, { status: target.value, reason, internalNote: note })
      toast(`Marked ${target.label}`)
      onDone(updated)
    } catch (err) {
      setError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  if (report.next_statuses.length === 0) return <p className="text-sm text-ink/60">This report is {report.status_label.toLowerCase()}; no further steps.</p>

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2">
        {options.map((s) => (
          <button
            key={s.value}
            type="button"
            onClick={() => setTarget(s)}
            aria-pressed={target?.value === s.value}
            className={`rounded-full px-4 py-2 text-xs font-semibold transition ${
              target?.value === s.value
                ? s.value === 'rejected'
                  ? 'bg-red-700 text-white'
                  : 'bg-forest text-white'
                : s.value === 'rejected'
                  ? 'text-red-700 ring-1 ring-red-200 hover:bg-red-50'
                  : 'text-forest ring-1 ring-forest/40 hover:bg-sage-100'
            }`}
          >
            {s.value === 'rejected' ? 'Reject' : `Mark ${s.label.toLowerCase()}`}
          </button>
        ))}
        {report.status === 'verified' && <p className="w-full text-xs text-ink/55">To assign it, use “Assign” below.</p>}
      </div>
      {target && (
        <form onSubmit={submit} className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
          <div>
            <label htmlFor="st-reason" className="text-sm font-semibold text-ink">
              Message to the reporter {target.needs_reason ? '' : <span className="font-normal text-ink/55">(optional)</span>}
            </label>
            <textarea
              id="st-reason"
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              maxLength={1000}
              required={target.needs_reason}
              className={`${inputClass()} mt-1.5 min-h-[70px]`}
            />
          </div>
          <div>
            <label htmlFor="st-note" className="text-sm font-semibold text-ink">
              Internal note <span className="font-normal text-ink/55">(staff only, optional)</span>
            </label>
            <textarea id="st-note" value={note} onChange={(e) => setNote(e.target.value)} maxLength={2000} className={`${inputClass()} mt-1.5 min-h-[60px]`} />
          </div>
          <FormError message={error} />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setTarget(null)} className="btn-outline px-4 py-2 text-xs">
              Cancel
            </button>
            <button
              type="submit"
              disabled={busy || (target.needs_reason && !reason.trim())}
              className={`rounded-full px-5 py-2 text-xs font-semibold text-white disabled:opacity-50 ${target.value === 'rejected' ? 'bg-red-700 hover:bg-red-800' : 'bg-forest hover:bg-forest-700'}`}
            >
              {busy ? 'Saving…' : target.value === 'rejected' ? 'Reject report' : `Mark ${target.label.toLowerCase()}`}
            </button>
          </div>
        </form>
      )}
    </div>
  )
}

function PriorityForm({ report, onDone }) {
  const toast = useToast()
  const [priority, setPriority] = useState(report.priority)
  const [reason, setReason] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setPriority(report.priority)
    setReason('')
  }, [report.id, report.priority])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const updated = await adminSetReportPriority(report.id, priority, reason)
      toast(`Priority set to ${priority}`)
      onDone(updated)
    } catch (err) {
      setError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-2">
      <div className="flex flex-wrap gap-2">
        <label htmlFor="pr-level" className="sr-only">
          Priority
        </label>
        <select id="pr-level" value={priority} onChange={(e) => setPriority(e.target.value)} className={`${inputClass()} w-auto`}>
          {PRIORITIES.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
        <label htmlFor="pr-reason" className="sr-only">
          Reason
        </label>
        <input
          id="pr-reason"
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          placeholder="Reason for the change"
          maxLength={500}
          className={`${inputClass()} min-w-[180px] flex-1`}
        />
        <button
          type="submit"
          disabled={busy || priority === report.priority || reason.trim().length < 3}
          className="btn-primary px-4 py-2 text-xs disabled:opacity-50"
        >
          Save
        </button>
      </div>
      <FormError message={error} />
    </form>
  )
}

function AssignForm({ report, assignees, onDone }) {
  const toast = useToast()
  const [assignee, setAssignee] = useState(report.assignee?.id ? String(report.assignee.id) : '')
  const [note, setNote] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setAssignee(report.assignee?.id ? String(report.assignee.id) : '')
    setNote('')
  }, [report.id, report.assignee?.id])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const updated = await adminAssignReport(report.id, Number(assignee), note)
      toast(`Assigned to ${updated.assignee?.name}`)
      onDone(updated)
    } catch (err) {
      setError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  if (!ASSIGNABLE.includes(report.status)) return <p className="text-sm text-ink/60">Reports can be assigned once they are verified.</p>

  return (
    <form onSubmit={submit} className="space-y-2">
      {report.assignee && (
        <p className="text-sm text-ink/75">
          Currently: <span className="font-semibold">{report.assignee.name}</span> since {formatDate(report.assigned_at, true)}
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        <label htmlFor="as-user" className="sr-only">
          Staff member
        </label>
        <select id="as-user" value={assignee} onChange={(e) => setAssignee(e.target.value)} className={`${inputClass()} w-auto min-w-[200px]`}>
          <option value="">Choose staff member</option>
          {assignees.map((u) => (
            <option key={u.id} value={u.id}>
              {u.name} ({u.role?.replace(/_/g, ' ')})
            </option>
          ))}
        </select>
        <label htmlFor="as-note" className="sr-only">
          Internal note
        </label>
        <input
          id="as-note"
          value={note}
          onChange={(e) => setNote(e.target.value)}
          placeholder="Internal note (optional)"
          maxLength={1000}
          className={`${inputClass()} min-w-[160px] flex-1`}
        />
        <button
          type="submit"
          disabled={busy || !assignee || Number(assignee) === report.assignee?.id}
          className="btn-primary px-4 py-2 text-xs disabled:opacity-50"
        >
          {report.assignee ? 'Reassign' : 'Assign'}
        </button>
      </div>
      <FormError message={error} />
    </form>
  )
}

function NoteForm({ report, onDone }) {
  const toast = useToast()
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    try {
      onDone(await adminAddReportNote(report.id, note))
      setNote('')
      toast('Note added')
    } catch (err) {
      toast(Object.values(err.fields || {})[0] || err.message, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="flex flex-wrap gap-2">
      <label htmlFor="nt-text" className="sr-only">
        Internal note
      </label>
      <input
        id="nt-text"
        value={note}
        onChange={(e) => setNote(e.target.value)}
        placeholder="Add an internal note"
        maxLength={2000}
        className={`${inputClass()} min-w-[200px] flex-1`}
      />
      <button type="submit" disabled={busy || note.trim().length < 2} className="btn-outline px-4 py-2 text-xs disabled:opacity-50">
        Add note
      </button>
    </form>
  )
}

/** Side drawer with everything needed to review one report. `reportId` null closes it. */
export default function AdminReportDrawer({ reportId, assignees, onClose, onChanged }) {
  const dialog = useRef(null)
  const [report, setReport] = useState(null)
  const [error, setError] = useState('')
  const open = reportId != null

  useEffect(() => {
    const d = dialog.current
    if (!d) return
    if (open && !d.open) d.showModal()
    if (!open && d.open) d.close()
  }, [open])

  useEffect(() => {
    if (!open) return
    setReport(null)
    setError('')
    adminGetReport(reportId)
      .then(setReport)
      .catch((e) => setError(e.message))
  }, [open, reportId])

  // Live: someone else changed this report (or its AI analysis finished). Refresh quietly.
  const liveV = useLiveVersion(['waste-reports'], { staff: true, id: reportId })
  useEffect(() => {
    if (!open || !liveV) return
    adminGetReport(reportId).then(setReport).catch(() => {})
  }, [liveV, open, reportId])

  const updated = (r) => {
    setReport(r)
    onChanged()
  }

  return (
    <dialog
      ref={dialog}
      onCancel={(e) => {
        e.preventDefault()
        onClose()
      }}
      className="m-0 ml-auto h-full max-h-none w-full max-w-[720px] bg-[#FBFAF5] p-0 text-ink shadow-2xl backdrop:bg-ink/40 backdrop:backdrop-blur-sm"
      aria-labelledby="report-drawer-title"
    >
      <div className="flex h-full flex-col">
        <header className="flex items-start justify-between gap-3 border-b border-ink/10 px-6 py-4">
          <div className="min-w-0">
            <p className="text-xs font-semibold tracking-wide text-ink/50">{report?.reference_number ?? 'Loading…'}</p>
            <h2 id="report-drawer-title" className="truncate font-serif text-2xl text-forest">
              {report?.title ?? 'Waste report'}
            </h2>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="rounded-lg p-2 text-2xl leading-none text-ink/60 hover:bg-sage-100 hover:text-forest"
            aria-label="Close"
          >
            ×
          </button>
        </header>

        <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
          {error ? (
            <FormError message={`Couldn't load the report. ${error}`} />
          ) : !report ? (
            <div className="h-64 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
          ) : (
            <>
              <div className="flex flex-wrap items-center gap-3">
                <StatusBadge status={report.status} label={report.status_label} />
                <PriorityBadge priority={report.priority} />
                <span className="text-xs text-ink/60">
                  {report.report_type_label}
                  {report.category ? ` · ${report.category.name}` : ''}
                </span>
              </div>
              <p className="whitespace-pre-line text-sm leading-relaxed text-ink/85">{report.description}</p>
              <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                <div>
                  <dt className="text-xs text-ink/55">Reported by</dt>
                  <dd className="mt-0.5 font-medium">
                    {report.reporter?.name} <span className="font-normal text-ink/60">{report.reporter?.email}</span>
                  </dd>
                  {report.is_anonymous_public && <dd className="text-xs text-ink/55">Asked to stay anonymous in public views</dd>}
                </div>
                <div>
                  <dt className="text-xs text-ink/55">Submitted</dt>
                  <dd className="mt-0.5 font-medium">{formatDate(report.submitted_at, true)}</dd>
                  {report.observed_at && <dd className="text-xs text-ink/55">Seen {formatDate(report.observed_at)}</dd>}
                </div>
              </dl>

              <div className="overflow-hidden rounded-xl ring-1 ring-ink/10">
                <div className="h-[220px]">
                  <ReportsMap reports={[report]} />
                </div>
                <p className="bg-white/70 px-4 py-2 text-xs text-ink/70">
                  {report.location_description ? `${report.location_description} · ` : ''}
                  <span className="tabular-nums">
                    {report.latitude?.toFixed(6)}, {report.longitude?.toFixed(6)}
                  </span>{' '}
                  <a
                    href={`https://www.openstreetmap.org/?mlat=${report.latitude}&mlon=${report.longitude}#map=18/${report.latitude}/${report.longitude}`}
                    target="_blank"
                    rel="noreferrer"
                    className="font-semibold text-forest hover:underline"
                  >
                    Open in OpenStreetMap
                  </a>
                </p>
              </div>

              <Block title="AI analysis">
                <AiSuggestion suggestion={report.ai_suggestion} reporterCategory={report.category?.name} reportId={report.id} onChanged={() => adminGetReport(report.id).then(setReport)} />
              </Block>
              <Block title="Photos">
                <AiPhotos images={report.images} />
              </Block>
              <Block title="Status">
                <StatusActions report={report} onDone={updated} />
              </Block>
              <Block title="Assign">
                <AssignForm report={report} assignees={assignees} onDone={updated} />
              </Block>
              <Block title="Priority">
                <PriorityForm report={report} onDone={updated} />
                {report.priority_history?.length > 0 && (
                  <ul className="space-y-1 text-xs text-ink/60">
                    {report.priority_history.map((h) => (
                      <li key={h.id}>
                        {formatDate(h.created_at, true)}: {h.old_priority ? `${h.old_priority} → ` : ''}
                        <span className="font-semibold">{h.new_priority}</span> by {h.changed_by?.name ?? 'system'}
                        {h.reason ? ` (${h.reason})` : ''}
                      </li>
                    ))}
                  </ul>
                )}
              </Block>
              <Block title="History and notes">
                <NoteForm report={report} onDone={updated} />
                <StatusTimeline history={report.status_history} staff />
              </Block>
            </>
          )}
        </div>
      </div>
    </dialog>
  )
}
