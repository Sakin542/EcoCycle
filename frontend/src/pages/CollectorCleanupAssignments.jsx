import { useCallback, useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { deleteCleanupEvidence, getCleanupAssignment, isDemoMode, myCleanupAssignments, setCleanupStatus, submitCleanupCompletion, uploadCleanupEvidence } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BeforeAfter, CleanupBadge, errorText, EvidenceUploader, ReviewBadge } from '../components/cleanup/cleanupKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate, PriorityBadge } from '../components/reports/reportKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { useLiveVersion } from '../live'

const STEPS = [
  ['assigned', 'Assigned'],
  ['in_progress', 'Cleaning'],
  ['completed', 'Handed in'],
  ['approved', 'Approved'],
]

function Steps({ job }) {
  const approved = job.completion_review?.status === 'completion_approved'
  const at = approved ? 3 : job.status === 'completed' ? 2 : job.status === 'in_progress' ? 1 : 0
  return (
    <ol className="grid grid-cols-4 gap-1" aria-label="Progress">
      {STEPS.map(([key, label], i) => (
        <li key={key} className="text-center">
          <span className={`block h-1.5 rounded-full ${i <= at ? 'bg-forest' : 'bg-ink/10'}`} />
          <span className={`mt-1 block text-[10px] font-semibold ${i === at ? 'text-forest' : 'text-ink/45'}`} aria-current={i === at ? 'step' : undefined}>
            {label}
          </span>
        </li>
      ))}
    </ol>
  )
}

function Task({ id, onChanged }) {
  const toast = useToast()
  const [job, setJob] = useState(null)
  const [error, setError] = useState(null)
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [submitError, setSubmitError] = useState('')
  const [removing, setRemoving] = useState(null)

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['cleanups'], { id })
  const load = useCallback(() => {
    getCleanupAssignment(id)
      .then((j) => {
        setJob(j)
        setError(null)
      })
      .catch(setError)
  }, [id])
  useEffect(() => {
    setJob(null)
    load()
  }, [load, liveV])

  const refresh = () => {
    load()
    onChanged()
  }

  const start = async () => {
    setBusy(true)
    try {
      setJob(await setCleanupStatus(id, { status: 'in_progress' }))
      toast('Cleanup started. The reporter has been told work is under way.')
      onChanged()
    } catch (err) {
      toast(errorText(err), 'error')
    } finally {
      setBusy(false)
    }
  }

  const upload = (type) => async (files, meta) => {
    await uploadCleanupEvidence(id, type, files, meta)
    toast(`${files.length} ${type} photo${files.length > 1 ? 's' : ''} uploaded`)
    refresh()
  }

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setSubmitError('')
    try {
      setJob(await submitCleanupCompletion(id, notes))
      setNotes('')
      toast('Cleanup submitted. Our team will check the photos.')
      onChanged()
    } catch (err) {
      setSubmitError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const confirmRemove = async () => {
    setBusy(true)
    try {
      await deleteCleanupEvidence(id, removing.id)
      toast('Photo removed')
      setRemoving(null)
      refresh()
    } catch (err) {
      toast(errorText(err), 'error')
      setRemoving(null)
    } finally {
      setBusy(false)
    }
  }

  if (error) return <FormError message={error.status === 404 ? 'This cleanup is no longer assigned to you.' : error.message} />
  if (!job) return <div className={`${panel} h-[520px] animate-pulse`} aria-busy="true" />

  const review = job.completion_review
  const sentBack = review && ['completion_rejected', 'evidence_required'].includes(review.status) && job.status === 'in_progress'
  const open = ['assigned', 'scheduled', 'in_progress'].includes(job.status)

  return (
    <article className="space-y-5" aria-label={`Cleanup ${job.report.reference_number}`}>
      <header className={`${panel} space-y-4 p-5`}>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <p className="text-xs font-semibold text-ink/50">
              Cleanup #{job.id} · {job.report.reference_number}
            </p>
            <h2 className="mt-1 font-serif text-3xl leading-tight text-forest">{job.report.title}</h2>
            <p className="mt-1 text-sm text-ink/60">
              {job.report.report_type_label}
              {job.report.category ? ` · ${job.report.category.name}` : ''}
            </p>
          </div>
          <div className="flex flex-col items-end gap-1.5">
            <CleanupBadge status={job.status} label={job.status_label} />
            <ReviewBadge review={review} />
            <PriorityBadge priority={job.priority} />
          </div>
        </div>
        <Steps job={job} />
        <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
          <div>
            <dt className="text-xs text-ink/55">Scheduled</dt>
            <dd className="font-medium">{job.scheduled_at ? formatDate(job.scheduled_at, true) : 'Not scheduled'}</dd>
          </div>
          <div>
            <dt className="text-xs text-ink/55">Vehicle</dt>
            <dd className="font-medium">{job.vehicle ? `${job.vehicle.vehicle_code} (${job.vehicle.registration_number})` : 'None'}</dd>
          </div>
          <div>
            <dt className="text-xs text-ink/55">Assigned by</dt>
            <dd className="font-medium">{job.assigned_by?.name ?? '—'}</dd>
          </div>
        </dl>
        {job.instructions && (
          <div className="rounded-xl bg-[#FCEFD9] p-3 text-sm text-[#6E3B08]">
            <p className="text-xs font-bold uppercase tracking-wide">Instructions</p>
            <p className="mt-1 whitespace-pre-line">{job.instructions}</p>
          </div>
        )}
        <p className="whitespace-pre-line text-sm leading-relaxed text-ink/80">{job.report.description}</p>
        {job.can.start && (
          <button type="button" onClick={start} disabled={busy} className="btn-primary w-full px-6 py-3 text-sm sm:w-auto">
            {busy ? 'Starting…' : 'Start cleanup'}
          </button>
        )}
      </header>

      <section className={`${panel} overflow-hidden`} aria-label="Location">
        <div className="h-[260px]">
          <ReportsMap reports={[job.report]} />
        </div>
        <div className="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
          <div>
            {job.report.location_description && <p className="text-ink/80">{job.report.location_description}</p>}
            {job.report.address && <p className="text-xs text-ink/55">{job.report.address}</p>}
            <p className="text-xs tabular-nums text-ink/55">
              {job.report.latitude?.toFixed(6)}, {job.report.longitude?.toFixed(6)}
            </p>
          </div>
          <a
            href={`https://www.openstreetmap.org/directions?to=${job.report.latitude}%2C${job.report.longitude}`}
            target="_blank"
            rel="noreferrer"
            className="btn-outline px-4 py-2 text-xs"
          >
            Directions
          </a>
        </div>
      </section>

      {sentBack && (
        <p className="rounded-2xl bg-red-50 p-4 text-sm text-red-800 ring-1 ring-red-200" role="status">
          <span className="font-semibold">{review.status_label}:</span> {review.review_notes}
        </p>
      )}

      {job.report.images?.length > 0 && (
        <section className={`${panel} p-5`}>
          <h3 className="mb-3 font-serif text-xl text-forest">Reporter's photos</h3>
          <ul className="grid grid-cols-3 gap-2 sm:grid-cols-5">
            {job.report.images.map((img, i) =>
              img.url ? (
                <li key={img.id}>
                  <a href={img.url} target="_blank" rel="noreferrer">
                    <img src={img.url} alt={`Reported photo ${i + 1}`} className="aspect-square w-full rounded-lg object-cover ring-1 ring-ink/10" loading="lazy" />
                  </a>
                </li>
              ) : null,
            )}
          </ul>
        </section>
      )}

      <section className={`${panel} space-y-4 p-5`} aria-label="Before and after photos">
        <h3 className="font-serif text-xl text-forest">Photo evidence</h3>
        {open && (
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            <div>
              <p className="mb-2 text-sm font-semibold text-[#8A4B0F]">Before you start</p>
              <EvidenceUploader type="before" onUpload={upload('before')} disabled={!job.can.upload_before} />
            </div>
            <div>
              <p className="mb-2 text-sm font-semibold text-forest">After cleaning</p>
              {job.can.upload_after ? (
                <EvidenceUploader type="after" onUpload={upload('after')} />
              ) : (
                <p className="rounded-xl bg-ink/[0.03] p-4 text-xs text-ink/60 ring-1 ring-ink/10">Start the cleanup to add after photos.</p>
              )}
            </div>
          </div>
        )}
        <BeforeAfter evidence={job.evidence} onRemove={open ? setRemoving : undefined} />
      </section>

      {job.can.submit_completion && (
        <form onSubmit={submit} className={`${panel} space-y-3 p-5`} aria-label="Submit completion">
          <h3 className="font-serif text-xl text-forest">Finish the cleanup</h3>
          <label htmlFor="c-notes" className="block text-sm font-semibold text-ink">
            Completion notes <span className="font-normal text-ink/55">(optional)</span>
          </label>
          <textarea
            id="c-notes"
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
            maxLength={2000}
            placeholder="What was removed, how many bags, anything left behind…"
            className={`${inputClass()} min-h-[80px]`}
          />
          {job.after_count === 0 && <p className="text-xs text-[#8A4B0F]">Add at least one after photo first.</p>}
          <FormError message={submitError} />
          <button type="submit" disabled={busy || job.after_count === 0} className="btn-primary px-6 py-2.5 text-sm disabled:opacity-50">
            {busy ? 'Submitting…' : 'Submit completion'}
          </button>
          <p className="text-xs text-ink/55">A team member checks your photos before the report is marked resolved.</p>
        </form>
      )}
      {job.status === 'completed' && review?.status === 'awaiting_review' && (
        <p className={`${panel} p-5 text-sm text-ink/75`}>Submitted {formatDate(review.submitted_at, true)}. Waiting for a team member to review it.</p>
      )}

      <ConfirmDialog open={!!removing} title="Remove this photo?" confirmLabel="Remove photo" danger busy={busy} onConfirm={confirmRemove} onCancel={() => setRemoving(null)}>
        It disappears from the cleanup, but a copy is kept in the audit record.
      </ConfirmDialog>
    </article>
  )
}

export default function CollectorCleanupAssignments() {
  const { user } = useAuth()
  const canWork = hasPermission(user, 'waste-reports.handle')
  const [params, setParams] = useSearchParams()
  const [result, setResult] = useState(null)
  const [history, setHistory] = useState(false)
  const [error, setError] = useState('')
  const openId = params.get('open')

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['cleanups'])
  const load = useCallback(() => {
    myCleanupAssignments({ per_page: 50, include_closed: history ? 1 : '' })
      .then((r) => {
        setResult(r)
        setError('')
      })
      .catch((e) => setError(e.message))
  }, [history])

  useEffect(() => {
    if (!isDemoMode && canWork) load()
  }, [load, canWork, liveV])

  // Open the first task when none is chosen.
  useEffect(() => {
    if (!openId && result?.data?.length) setParams({ open: String(result.data[0].id) }, { replace: true })
  }, [openId, result, setParams])

  if (!canWork) {
    return (
      <DashboardShell active="My Cleanups">
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h1 className="font-serif text-3xl text-forest">Collectors only</h1>
          <p className="mt-2 text-sm text-ink/70">This page lists cleanups assigned to collection agents.</p>
        </section>
      </DashboardShell>
    )
  }

  const tasks = result?.data
  return (
    <DashboardShell active="My Cleanups">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">My cleanups</h1>
        <p className="mt-1 text-sm text-ink/70">Your assigned cleanup tasks. Take before photos, clean the site, add after photos, then submit.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Cleanup tasks need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !tasks ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[320px_minmax(0,1fr)]">
          <aside className="space-y-3">
            <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
              <input type="checkbox" checked={history} onChange={(e) => setHistory(e.target.checked)} className="accent-[#1F4A2E]" />
              Show finished and cancelled
            </label>
            {tasks.length === 0 ? (
              <p className={`${panel} p-6 text-center text-sm text-ink/65`}>No cleanup tasks right now.</p>
            ) : (
              <ul className="space-y-2">
                {tasks.map((t) => (
                  <li key={t.id}>
                    <button
                      type="button"
                      onClick={() => setParams({ open: String(t.id) })}
                      aria-current={String(t.id) === openId ? 'true' : undefined}
                      className={`${panel} w-full p-4 text-left transition hover:ring-forest/40 ${String(t.id) === openId ? 'ring-2 ring-forest' : ''}`}
                    >
                      <div className="flex items-start justify-between gap-2">
                        <p className="min-w-0 truncate font-semibold text-ink">{t.report.title}</p>
                        <CleanupBadge status={t.status} label={t.status_label} />
                      </div>
                      <p className="mt-0.5 text-xs text-ink/55">{t.report.reference_number}</p>
                      <div className="mt-2 flex items-center justify-between text-xs text-ink/65">
                        <span>{t.scheduled_at ? formatDate(t.scheduled_at, true) : 'Not scheduled'}</span>
                        <PriorityBadge priority={t.priority} />
                      </div>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </aside>
          <div className="min-w-0">{openId ? <Task key={openId} id={openId} onChanged={load} /> : <p className={`${panel} p-8 text-center text-sm text-ink/65`}>Choose a task.</p>}</div>
        </div>
      )}
    </DashboardShell>
  )
}
