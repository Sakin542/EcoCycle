import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import {
  adminApproveReport,
  adminDetectDuplicates,
  adminGetVerification,
  adminRejectReport,
  adminReportDuplicates,
  adminRequestEvidence,
  adminReviewEvidence,
  adminStartReview,
  isDemoMode,
} from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { CleanupBadge, errorText, ReviewBadge, VerificationBadge } from '../components/cleanup/cleanupKit'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { AiPhotos, AiSuggestion } from '../components/reports/AiAnalysis'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate, ImageGallery, PriorityBadge, StatusBadge, StatusTimeline } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { useLiveVersion } from '../live'

const ACTIONS = {
  approve: { label: 'Approve', run: adminApproveReport, reasonLabel: 'Message to the reporter', reasonRequired: false, tone: 'bg-forest hover:bg-forest-700', done: 'Report approved' },
  reject: { label: 'Reject', run: adminRejectReport, reasonLabel: 'Rejection reason (the reporter sees this)', reasonRequired: true, tone: 'bg-red-700 hover:bg-red-800', done: 'Report rejected' },
  evidence: {
    label: 'Request more evidence',
    run: adminRequestEvidence,
    reasonLabel: 'What should the reporter add?',
    reasonRequired: true,
    tone: 'bg-[#8A4B0F] hover:bg-[#6E3B08]',
    done: 'Evidence requested from the reporter',
  },
}

function Card({ title, children, aside }) {
  return (
    <section className={`${panel} p-5`}>
      <div className="mb-3 flex items-center justify-between gap-2">
        <h2 className="font-serif text-xl text-forest">{title}</h2>
        {aside}
      </div>
      {children}
    </section>
  )
}

function DecisionPanel({ report, onDone }) {
  const toast = useToast()
  const [action, setAction] = useState(null)
  const [reason, setReason] = useState('')
  const [notes, setNotes] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const can = report.verification_actions

  useEffect(() => {
    setAction(null)
    setReason('')
    setNotes('')
    setError('')
  }, [report.verification_status])

  if (can.is_own_report) {
    return <p className="rounded-xl bg-[#FCEFD9] px-4 py-3 text-sm text-[#6E3B08]">You submitted this report, so another administrator must verify it.</p>
  }
  if (!can.approve) {
    return (
      <div className="space-y-2 text-sm text-ink/75">
        <p>
          Decision: <VerificationBadge status={report.verification_status} label={report.verification_status_label} />
        </p>
        {report.verified_by && (
          <p className="text-xs text-ink/55">
            By {report.verified_by.name}
            {report.verified_at ? ` on ${formatDate(report.verified_at, true)}` : ''}
          </p>
        )}
        {report.stored_rejection_reason && <p className="rounded-lg bg-red-50 px-3 py-2 text-red-800">{report.stored_rejection_reason}</p>}
        {report.duplicate_of && (
          <p>
            Duplicate of{' '}
            <Link className="font-semibold text-forest hover:underline" to={`/admin/waste-report-verification/${report.duplicate_of.id}`}>
              {report.duplicate_of.reference_number}
            </Link>
          </p>
        )}
        {can.assign_cleanup && (
          <Link to={`/admin/cleanup-assignments?report=${report.id}`} className="btn-primary mt-2 inline-flex px-5 py-2 text-xs">
            Assign cleanup
          </Link>
        )}
      </div>
    )
  }

  const current = action && ACTIONS[action]
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      onDone(await current.run(report.id, { reason, notes }))
      toast(current.done)
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const start = async () => {
    setBusy(true)
    try {
      onDone(await adminStartReview(report.id))
      toast('Review started; the reporter was told')
    } catch (err) {
      toast(errorText(err), 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-3">
      {can.start_review && (
        <button type="button" onClick={start} disabled={busy} className="btn-outline w-full px-4 py-2 text-xs">
          Start review (tell the reporter)
        </button>
      )}
      <div className="grid gap-2">
        {Object.entries(ACTIONS)
          .filter(([key]) => key !== 'evidence' || can.request_evidence)
          .map(([key, a]) => (
            <button
              key={key}
              type="button"
              aria-pressed={action === key}
              onClick={() => setAction(key)}
              className={`rounded-full px-4 py-2.5 text-sm font-semibold transition ${
                action === key ? `${a.tone} text-white` : key === 'reject' ? 'text-red-700 ring-1 ring-red-200 hover:bg-red-50' : 'text-forest ring-1 ring-forest/40 hover:bg-sage-100'
              }`}
            >
              {a.label}
            </button>
          ))}
      </div>
      {current && (
        <form onSubmit={submit} className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
          <div>
            <label htmlFor="d-reason" className="text-sm font-semibold text-ink">
              {current.reasonLabel} {!current.reasonRequired && <span className="font-normal text-ink/55">(optional)</span>}
            </label>
            <textarea
              id="d-reason"
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              required={current.reasonRequired}
              minLength={current.reasonRequired ? 5 : undefined}
              maxLength={1000}
              className={`${inputClass()} mt-1.5 min-h-[80px]`}
            />
          </div>
          <div>
            <label htmlFor="d-notes" className="text-sm font-semibold text-ink">
              Internal verification notes <span className="font-normal text-ink/55">(staff only)</span>
            </label>
            <textarea id="d-notes" value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} className={`${inputClass()} mt-1.5 min-h-[60px]`} />
          </div>
          <FormError message={error} />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setAction(null)} className="btn-outline px-4 py-2 text-xs">
              Cancel
            </button>
            <button type="submit" disabled={busy || (current.reasonRequired && reason.trim().length < 5)} className={`rounded-full px-5 py-2 text-xs font-semibold text-white disabled:opacity-50 ${current.tone}`}>
              {busy ? 'Saving…' : current.label}
            </button>
          </div>
        </form>
      )}
    </div>
  )
}

function EvidenceReview({ report, onDone }) {
  const toast = useToast()
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const mark = async (status) => {
    setBusy(true)
    try {
      onDone(await adminReviewEvidence(report.id, status, notes))
      setNotes('')
      toast(status === 'sufficient' ? 'Evidence marked sufficient' : 'Evidence marked insufficient')
    } catch (err) {
      toast(errorText(err), 'error')
    } finally {
      setBusy(false)
    }
  }
  const ev = report.evidence
  return (
    <div className="space-y-2 border-t border-ink/10 pt-4">
      <p className="text-sm text-ink/75">
        Evidence:{' '}
        {ev.status ? (
          <span className={`font-semibold ${ev.status === 'sufficient' ? 'text-forest' : 'text-[#8A4B0F]'}`}>
            {ev.label}
            {ev.reviewed_by ? ` · ${ev.reviewed_by.name}, ${formatDate(ev.reviewed_at, true)}` : ''}
          </span>
        ) : (
          <span className="text-ink/55">not assessed yet</span>
        )}
      </p>
      {report.verification_actions.review_evidence && !report.verification_actions.is_own_report && (
        <>
          <input
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            maxLength={2000}
            placeholder="Internal note (optional)"
            className={inputClass()}
            aria-label="Internal note about the evidence"
          />
          <div className="flex gap-2">
            <button type="button" disabled={busy} onClick={() => mark('sufficient')} className="btn-outline px-4 py-1.5 text-xs">
              Evidence sufficient
            </button>
            <button type="button" disabled={busy} onClick={() => mark('insufficient')} className="rounded-full px-4 py-1.5 text-xs font-semibold text-[#8A4B0F] ring-1 ring-[#E9A23B]/60 hover:bg-[#FCEFD9]">
              Evidence insufficient
            </button>
          </div>
        </>
      )}
    </div>
  )
}

function Duplicates({ report }) {
  const toast = useToast()
  const [pairs, setPairs] = useState(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    adminReportDuplicates(report.id)
      .then(setPairs)
      .catch(() => setPairs([]))
  }, [report.id])

  const detect = async () => {
    setBusy(true)
    try {
      const { data, meta } = await adminDetectDuplicates(report.id)
      setPairs(data)
      toast(meta?.found ? `${meta.found} possible duplicate${meta.found > 1 ? 's' : ''} found` : 'No possible duplicates found')
    } catch (err) {
      toast(errorText(err), 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card
      title="Possible duplicates"
      aside={
        <button type="button" onClick={detect} disabled={busy} className="text-xs font-semibold text-forest hover:underline disabled:opacity-50">
          {busy ? 'Checking…' : 'Check again'}
        </button>
      }
    >
      {!pairs ? (
        <div className="h-16 animate-pulse rounded-xl bg-ink/[0.04]" />
      ) : pairs.length === 0 ? (
        <p className="text-sm text-ink/60">No nearby or similar reports were found.</p>
      ) : (
        <ul className="space-y-2">
          {pairs.map((p) => {
            const other = p.original.id === report.id ? p.duplicate : p.original
            return (
              <li key={p.id}>
                <Link to={`/admin/waste-report-duplicates/${p.id}`} className="flex items-center justify-between gap-3 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10 transition hover:ring-forest/40">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-ink">
                      {other.reference_number} · {other.title}
                    </p>
                    <p className="text-xs text-ink/55">
                      {p.detection_method_label}
                      {p.distance_meters != null ? ` · ${Math.round(p.distance_meters)} m away` : ''} · score {Math.round((p.similarity_score ?? 0) * 100)}% ·{' '}
                      {p.original.id === report.id ? 'newer report' : 'earlier report'}
                    </p>
                  </div>
                  <span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-semibold ${p.review_status === 'pending' ? 'bg-[#FCEFD9] text-[#6E3B08]' : 'bg-ink/[0.06] text-ink/70'}`}>
                    {p.review_status_label}
                  </span>
                </Link>
              </li>
            )
          })}
        </ul>
      )}
      <p className="mt-3 text-xs text-ink/55">Suggestions are based on distance, time and wording. Nothing is marked a duplicate until you confirm it.</p>
    </Card>
  )
}

function VerificationHistory({ history }) {
  if (!history?.length) return <p className="text-sm text-ink/60">No verification decisions yet.</p>
  const title = (h) =>
    ({ evidence_submitted: 'Reporter added evidence', evidence_review: `Evidence reviewed: ${h.decision_reason}`, duplicate: 'Marked duplicate' })[h.event] ?? h.new_status_label
  return (
    <ol className="relative space-y-4 border-l-2 border-sage-100 pl-5">
      {history.map((h) => (
        <li key={h.id} className="relative">
          <span className={`absolute -left-[27px] top-1 h-3 w-3 rounded-full ring-4 ring-[#FBFAF5] ${h.event === 'decision' ? 'bg-forest' : 'bg-ink/30'}`} aria-hidden="true" />
          <p className="text-sm font-semibold text-ink">{title(h)}</p>
          <p className="text-xs text-ink/55">
            {formatDate(h.created_at, true)} · {h.by_reporter ? 'Reporter' : (h.admin?.name ?? 'System')}
          </p>
          {h.event !== 'evidence_review' && h.decision_reason && <p className="mt-1 rounded-lg bg-white/70 px-3 py-2 text-sm text-ink/80 ring-1 ring-ink/[0.06]">{h.decision_reason}</p>}
          {h.internal_notes && <p className="mt-1 rounded-lg bg-[#FCEFD9] px-3 py-2 text-sm text-[#6E3B08]">{h.internal_notes}</p>}
        </li>
      ))}
    </ol>
  )
}

export default function AdminReportVerificationDetail() {
  const { id } = useParams()
  const { user } = useAuth()
  const canVerify = hasPermission(user, 'waste-reports.verify')
  const [report, setReport] = useState(null)
  const [error, setError] = useState(null)

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['waste-reports'], { staff: true, id })
  const load = useCallback(() => {
    adminGetVerification(id)
      .then((r) => {
        setReport(r)
        setError(null)
      })
      .catch(setError)
  }, [id])

  useEffect(() => {
    if (!isDemoMode && canVerify) load()
  }, [load, canVerify, liveV])

  return (
    <DashboardShell active="Verify Reports">
      <Link to="/admin/waste-report-verification" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        Verification queue
      </Link>

      {!canVerify ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Verifying reports needs the verification permission.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Verification needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error.status === 404 ? 'This report was not found. It may have been withdrawn.' : `We couldn't load this report. ${error.message}`} />
      ) : !report ? (
        <div className={`${panel} h-[480px] animate-pulse`} aria-busy="true" aria-label="Loading report" />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_380px]">
          <div className={`space-y-5 ${fillColumn}`}>
            <header className={`${panel} space-y-4 p-5 sm:p-6`}>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="text-xs font-semibold tracking-wide text-ink/50">{report.reference_number}</p>
                  <h1 className="mt-1 font-serif text-3xl leading-tight text-forest">{report.title}</h1>
                  <p className="mt-1 text-sm text-ink/60">
                    {report.report_type_label} · Submitted {formatDate(report.submitted_at, true)}
                  </p>
                </div>
                <div className="flex flex-col items-end gap-1.5">
                  <VerificationBadge status={report.verification_status} label={report.verification_status_label} />
                  <StatusBadge status={report.status} label={report.status_label} />
                </div>
              </div>
              <p className="whitespace-pre-line leading-relaxed text-ink/80">{report.description}</p>
              <dl className="grid grid-cols-1 gap-4 border-t border-ink/10 pt-4 text-sm sm:grid-cols-4">
                <div>
                  <dt className="text-xs text-ink/55">Waste category</dt>
                  <dd className="mt-1 font-medium text-ink">{report.category?.name ?? 'Not specified'}</dd>
                </div>
                <div>
                  <dt className="text-xs text-ink/55">Priority</dt>
                  <dd className="mt-1">
                    <PriorityBadge priority={report.priority} />
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-ink/55">Seen on</dt>
                  <dd className="mt-1 font-medium text-ink">{report.observed_at ? formatDate(report.observed_at) : 'Not given'}</dd>
                </div>
                <div>
                  <dt className="text-xs text-ink/55">Reporter</dt>
                  <dd className="mt-1 font-medium text-ink">
                    {report.reporter?.name}
                    {report.is_anonymous_public && <span className="block text-[11px] font-normal text-ink/55">Asked to stay anonymous publicly</span>}
                    {report.reporter?.email && <span className="block text-xs font-normal text-ink/60">{report.reporter.email}</span>}
                    {report.reporter?.phone && <span className="block text-xs font-normal text-ink/60">{report.reporter.phone}</span>}
                  </dd>
                </div>
              </dl>
            </header>

            <Card title={`Evidence (${report.images?.length ?? 0} photo${report.images?.length === 1 ? '' : 's'})`}>
              <ImageGallery images={report.images} />
              {report.ai_suggestion && (
                <div className="mt-4 space-y-3">
                  <AiSuggestion suggestion={report.ai_suggestion} reporterCategory={report.category?.name} reportId={report.id} onChanged={load} />
                  <AiPhotos images={report.images} />
                </div>
              )}
              <EvidenceReview report={report} onDone={setReport} />
            </Card>

            <section className={`${panel} overflow-hidden`} aria-label="Location">
              <div className="h-[300px]">
                <ReportsMap reports={[report]} />
              </div>
              <div className="p-5 text-sm">
                {report.location_description && <p className="text-ink/80">{report.location_description}</p>}
                {report.address && <p className="mt-1 text-xs text-ink/55">Saved address: {report.address.formatted_address}</p>}
                <p className="mt-1 text-xs tabular-nums text-ink/55">
                  {report.latitude?.toFixed(6)}, {report.longitude?.toFixed(6)}
                </p>
              </div>
            </section>

            <Duplicates report={report} />
          </div>

          <aside className={`space-y-5 ${fillColumn}`}>
            <Card title="Decision">
              <DecisionPanel report={report} onDone={setReport} />
            </Card>

            {report.cleanup_assignments?.length > 0 && (
              <Card title="Cleanup">
                <ul className="space-y-2">
                  {report.cleanup_assignments.map((a) => (
                    <li key={a.id}>
                      <Link to={`/admin/cleanup-assignments?review=${a.id}`} className="flex items-center justify-between gap-2 rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/10 hover:ring-forest/40">
                        <span>
                          #{a.id} · {a.collector?.name ?? 'No collector yet'}
                          {a.scheduled_at && <span className="block text-xs text-ink/55">{formatDate(a.scheduled_at, true)}</span>}
                        </span>
                        <span className="flex flex-col items-end gap-1">
                          <CleanupBadge status={a.status} label={a.status_label} />
                          <ReviewBadge review={a.completion_review ? { status: a.completion_review.status, status_label: a.completion_review.label } : null} />
                        </span>
                      </Link>
                    </li>
                  ))}
                </ul>
              </Card>
            )}

            <Card title="Verification history">
              <VerificationHistory history={report.verification_history} />
              {report.verification_notes && (
                <p className="mt-3 text-xs text-ink/60">
                  Latest internal note: <span className="text-ink/80">{report.verification_notes}</span>
                </p>
              )}
            </Card>

            <Card title="Status updates">
              <StatusTimeline history={report.status_history} staff />
            </Card>
          </aside>
        </div>
      )}
    </DashboardShell>
  )
}
