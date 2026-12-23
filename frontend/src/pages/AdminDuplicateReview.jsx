import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { adminGetDuplicatePair, adminReviewDuplicate, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { errorText, VerificationBadge } from '../components/cleanup/cleanupKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate, ImageGallery } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const DECISIONS = [
  ['confirmed', 'Confirm duplicate', 'The newer report is closed as a duplicate of the earlier one. Both reports and their photos are kept.', 'bg-forest text-white hover:bg-forest-700'],
  ['separate', 'Mark separate incidents', 'They describe different waste problems. Both carry on independently.', 'text-forest ring-1 ring-forest/40 hover:bg-sage-100'],
  ['related', 'Link as related', 'Connected problems (for example the same street), but each needs its own cleanup.', 'text-forest ring-1 ring-forest/40 hover:bg-sage-100'],
]

function Side({ label, report, tone }) {
  return (
    <article className={`${panel} min-w-0 space-y-3 p-5`} aria-label={`${label} report`}>
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className={`text-[11px] font-bold uppercase tracking-wider ${tone}`}>{label}</p>
          <Link to={`/admin/waste-report-verification/${report.id}`} className="mt-0.5 block truncate font-serif text-2xl text-forest hover:underline">
            {report.title}
          </Link>
          <p className="text-xs text-ink/55">
            {report.reference_number} · {report.reporter?.name}
            {report.withdrawn && ' · withdrawn'}
          </p>
        </div>
        <VerificationBadge status={report.verification_status} label={report.verification_status_label} />
      </div>
      <dl className="grid grid-cols-2 gap-3 text-sm">
        <div>
          <dt className="text-xs text-ink/55">Submitted</dt>
          <dd className="font-medium">{formatDate(report.submitted_at, true)}</dd>
        </div>
        <div>
          <dt className="text-xs text-ink/55">Category</dt>
          <dd className="font-medium">{report.category?.name ?? 'Not specified'}</dd>
        </div>
        <div>
          <dt className="text-xs text-ink/55">Type</dt>
          <dd className="font-medium">{report.report_type_label}</dd>
        </div>
        <div>
          <dt className="text-xs text-ink/55">Location</dt>
          <dd className="text-xs tabular-nums">
            {report.latitude?.toFixed(5)}, {report.longitude?.toFixed(5)}
            {report.location_description && <span className="block text-ink/70">{report.location_description}</span>}
          </dd>
        </div>
      </dl>
      <div>
        <h3 className="text-xs text-ink/55">Description</h3>
        <p className="mt-1 whitespace-pre-line rounded-xl bg-white/70 p-3 text-sm leading-relaxed text-ink/80 ring-1 ring-ink/[0.06]">{report.description}</p>
      </div>
      <ImageGallery images={report.images} />
    </article>
  )
}

export default function AdminDuplicateReview() {
  const { id } = useParams()
  const { user } = useAuth()
  const navigate = useNavigate()
  const toast = useToast()
  const canVerify = hasPermission(user, 'waste-reports.verify')
  const [pair, setPair] = useState(null)
  const [error, setError] = useState(null)
  const [decision, setDecision] = useState(null)
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [formError, setFormError] = useState('')

  useEffect(() => {
    if (isDemoMode || !canVerify) return
    adminGetDuplicatePair(id).then(setPair).catch(setError)
  }, [id, canVerify])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setFormError('')
    try {
      const updated = await adminReviewDuplicate(pair.id, decision, notes)
      setPair(updated)
      setDecision(null)
      toast(updated.review_status_label)
    } catch (err) {
      setFormError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const s = pair?.signals ?? {}
  return (
    <DashboardShell active="Verify Reports">
      <button type="button" onClick={() => navigate(-1)} className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        Back
      </button>

      {!canVerify ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Reviewing duplicates needs the verification permission.</p>
      ) : error ? (
        <FormError message={error.status === 404 ? 'This duplicate suggestion was not found.' : error.message} />
      ) : !pair ? (
        <div className={`${panel} h-[480px] animate-pulse`} aria-busy="true" />
      ) : (
        <div className="space-y-5">
          <header className={`${panel} flex flex-wrap items-center justify-between gap-4 p-5`}>
            <div>
              <h1 className="font-serif text-3xl text-forest">Possible duplicate</h1>
              <p className="mt-1 text-sm text-ink/65">
                {pair.detection_method_label} · found {formatDate(pair.created_at, true)}
              </p>
            </div>
            <dl className="flex flex-wrap gap-6 text-center">
              {[
                ['Similarity', `${Math.round((pair.similarity_score ?? 0) * 100)}%`],
                ['Distance', pair.distance_meters != null ? `${Math.round(pair.distance_meters)} m` : '—'],
                ['Apart', `${pair.comparison?.hours_apart ?? 0} h`],
                ['Text match', s.text_similarity != null ? `${Math.round(s.text_similarity * 100)}%` : '—'],
                ['Category', pair.comparison?.same_category ? 'Same' : 'Different'],
                ['Type', pair.comparison?.same_report_type ? 'Same' : 'Different'],
              ].map(([k, v]) => (
                <div key={k}>
                  <dt className="text-[11px] text-ink/55">{k}</dt>
                  <dd className="font-serif text-xl tabular-nums text-forest">{v}</dd>
                </div>
              ))}
            </dl>
          </header>

          <section className={`${panel} overflow-hidden`} aria-label="Both locations">
            <div className="h-[300px]">
              <ReportsMap reports={[pair.original, pair.duplicate]} />
            </div>
            <p className="px-4 py-2 text-xs text-ink/60">Both reported locations. Photos are shown for comparison only; similar photos alone never make two reports duplicates.</p>
          </section>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <Side label="Original (earlier)" report={pair.original} tone="text-forest" />
            <Side label="Possible duplicate (newer)" report={pair.duplicate} tone="text-[#8A4B0F]" />
          </div>

          <section className={`${panel} space-y-4 p-5`} aria-label="Decision">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="font-serif text-2xl text-forest">Decision</h2>
              <span className="rounded-full bg-ink/[0.06] px-3 py-1 text-xs font-semibold text-ink/70">
                {pair.review_status_label}
                {pair.reviewed_by ? ` · ${pair.reviewed_by.name}, ${formatDate(pair.reviewed_at, true)}` : ''}
              </span>
            </div>
            {pair.review_notes && <p className="rounded-lg bg-[#FCEFD9] px-3 py-2 text-sm text-[#6E3B08]">{pair.review_notes}</p>}
            {pair.can_review ? (
              <form onSubmit={submit} className="space-y-3">
                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                  {DECISIONS.filter(([value]) => value !== pair.review_status).map(([value, label, help, tone]) => (
                    <button
                      key={value}
                      type="button"
                      aria-pressed={decision === value}
                      onClick={() => setDecision(value)}
                      className={`rounded-2xl p-4 text-left text-sm transition ${decision === value ? 'ring-2 ring-forest' : ''} ${tone}`}
                    >
                      <span className="block font-semibold">{label}</span>
                      <span className="mt-1 block text-xs opacity-80">{help}</span>
                    </button>
                  ))}
                </div>
                {decision && (
                  <>
                    <label htmlFor="dup-notes" className="block text-sm font-semibold text-ink">
                      Review notes <span className="font-normal text-ink/55">(staff only, optional)</span>
                    </label>
                    <textarea id="dup-notes" value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} className={`${inputClass()} min-h-[70px]`} />
                    <FormError message={formError} />
                    <button type="submit" disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:opacity-50">
                      {busy ? 'Saving…' : DECISIONS.find(([v]) => v === decision)[1]}
                    </button>
                  </>
                )}
              </form>
            ) : (
              <p className="text-sm text-ink/70">This pair is confirmed as a duplicate. Confirmed decisions are final and kept in the audit log.</p>
            )}
          </section>
        </div>
      )}
    </DashboardShell>
  )
}
