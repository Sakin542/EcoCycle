import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { addWasteReportImages, getWasteReport, isDemoMode, removeWasteReportImage, submitAdditionalEvidence, updateWasteReport, withdrawWasteReport } from '../api'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import ImagePicker, { MAX_IMAGES } from '../components/reports/ImagePicker'
import ReportsMap from '../components/reports/ReportsMap'
import { formatDate, ImageGallery, PRIORITIES, PriorityBadge, StatusBadge, StatusTimeline, WORKFLOW } from '../components/reports/reportKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import CategoryIcon, { iconTone } from '../components/waste/CategoryIcon'
import { useLiveVersion } from '../live'

/** STEP 09: our team asked for more evidence. Adds photos and information; nothing already sent is removed. */
function EvidenceRequest({ report, onSent }) {
  const toast = useToast()
  const [information, setInformation] = useState('')
  const [images, setImages] = useState([])
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      onSent(await submitAdditionalEvidence(report.id, information.trim(), images))
      setInformation('')
      setImages([])
      toast('Thank you. Your extra evidence was sent to our team.')
    } catch (err) {
      setError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-3 rounded-2xl bg-[#FCEFD9] p-4 ring-1 ring-[#E9A23B]/50" aria-labelledby="evidence-title">
      <h2 id="evidence-title" className="font-semibold text-[#6E3B08]">
        Our team needs a little more evidence
      </h2>
      {report.evidence_request_reason && <p className="whitespace-pre-line text-sm text-[#6E3B08]">{report.evidence_request_reason}</p>}
      <Field label="More information" id="more-info" hint="Optional if you add photos. Your original description stays as it is.">
        <textarea
          id="more-info"
          value={information}
          onChange={(e) => setInformation(e.target.value)}
          maxLength={2000}
          className={`${inputClass()} min-h-[80px] bg-white`}
        />
      </Field>
      <ImagePicker value={images} onChange={setImages} existing={0} id="evidence-images" />
      <FormError message={error} />
      <button type="submit" disabled={busy || (!information.trim() && images.length === 0)} className="btn-primary px-5 py-2 text-sm disabled:opacity-50">
        {busy ? 'Sending…' : 'Send evidence'}
      </button>
    </form>
  )
}

/** Seven steps from Submitted to Closed; rejected reports show a single red state instead. */
function Progress({ status, report }) {
  if (report?.verification_status === 'duplicate') {
    return (
      <p className="rounded-xl bg-ink/[0.05] px-4 py-3 text-sm font-medium text-ink/75">
        Another resident already reported this problem{report.duplicate_of ? ` (${report.duplicate_of.reference_number})` : ''}, so both reports are being handled together.
        Thank you for reporting it.
      </p>
    )
  }
  if (status === 'rejected') {
    return (
      <p className="rounded-xl bg-red-50 px-4 py-3 text-sm font-medium text-red-800 ring-1 ring-red-200">
        This report was not accepted. The reason is shown in the updates below.
      </p>
    )
  }
  const current = WORKFLOW.indexOf(status)
  return (
    <ol className="grid grid-cols-7 gap-1" aria-label="Progress">
      {WORKFLOW.map((step, i) => (
        <li key={step} className="text-center">
          <span className={`block h-1.5 rounded-full ${i <= current ? 'bg-forest' : 'bg-ink/10'}`} />
          <span
            className={`mt-1.5 hidden text-[10px] font-semibold sm:block ${i === current ? 'text-forest' : 'text-ink/45'}`}
            aria-current={i === current ? 'step' : undefined}
          >
            {['Submitted', 'Review', 'Verified', 'Assigned', 'Working', 'Resolved', 'Closed'][i]}
          </span>
        </li>
      ))}
    </ol>
  )
}

function EditForm({ report, onCancel, onSaved }) {
  const [form, setForm] = useState({
    title: report.title,
    description: report.description,
    priority: report.priority,
    location_description: report.location_description ?? '',
  })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setFormError('')
    try {
      onSaved(await updateWasteReport(report.id, { ...form, location_description: form.location_description || null }))
    } catch (err) {
      setErrors(err.fields || {})
      setFormError(err.fields && Object.keys(err.fields).length ? 'Please fix the highlighted fields.' : err.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className={`${panel} space-y-4 p-5 sm:p-6`}>
      <h2 className="font-serif text-2xl text-forest">Edit report</h2>
      <FormError message={formError} />
      <Field label="Title" id="e-title" error={errors.title}>
        <input id="e-title" value={form.title} onChange={set('title')} maxLength={150} className={inputClass(errors.title)} />
      </Field>
      <Field label="Description" id="e-description" error={errors.description}>
        <textarea
          id="e-description"
          value={form.description}
          onChange={set('description')}
          maxLength={2000}
          className={`${inputClass(errors.description)} min-h-[110px]`}
        />
      </Field>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Priority" id="e-priority" error={errors.priority}>
          <select id="e-priority" value={form.priority} onChange={set('priority')} className={inputClass(errors.priority)}>
            {PRIORITIES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Describe the place" id="e-place" error={errors.location_description}>
          <input
            id="e-place"
            value={form.location_description}
            onChange={set('location_description')}
            maxLength={255}
            className={inputClass(errors.location_description)}
          />
        </Field>
      </div>
      <div className="flex justify-end gap-3">
        <button type="button" onClick={onCancel} disabled={busy} className="btn-outline px-5 py-2.5 text-sm">
          Cancel
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:opacity-70">
          {busy ? 'Saving…' : 'Save changes'}
        </button>
      </div>
    </form>
  )
}

export default function WasteReportDetail() {
  const { id } = useParams()
  const navigate = useNavigate()
  const toast = useToast()
  const [report, setReport] = useState(null)
  const [error, setError] = useState(null)
  const [editing, setEditing] = useState(false)
  const [newImages, setNewImages] = useState([])
  const [imageError, setImageError] = useState('')
  const [removing, setRemoving] = useState(null)
  const [withdrawing, setWithdrawing] = useState(false)
  const [busy, setBusy] = useState(false)

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['waste-reports'], { id })
  const load = useCallback(() => {
    getWasteReport(id)
      .then((r) => {
        setReport(r)
        setError(null)
      })
      .catch(setError)
  }, [id])

  useEffect(() => {
    if (!isDemoMode) load()
  }, [load, liveV])

  const uploadImages = async () => {
    setBusy(true)
    setImageError('')
    try {
      setReport(await addWasteReportImages(report.id, newImages))
      setNewImages([])
      toast('Photos added')
    } catch (err) {
      setImageError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  const confirmRemove = async () => {
    setBusy(true)
    try {
      await removeWasteReportImage(report.id, removing.id)
      toast('Photo removed')
      setRemoving(null)
      load()
    } catch (err) {
      toast(Object.values(err.fields || {})[0] || err.message, 'error')
      setRemoving(null)
    } finally {
      setBusy(false)
    }
  }

  const confirmWithdraw = async () => {
    setBusy(true)
    try {
      await withdrawWasteReport(report.id)
      toast(`Report ${report.reference_number} withdrawn`)
      navigate('/dashboard/waste-reports')
    } catch (err) {
      toast(err.message, 'error')
      setWithdrawing(false)
      setBusy(false)
    }
  }

  return (
    <DashboardShell active="Waste Reports">
      <Link to="/dashboard/waste-reports" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        My reports
      </Link>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Reports need the EcoCycle API.</p>
      ) : error ? (
        error.status === 404 ? (
          <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
            <h1 className="font-serif text-3xl text-forest">Report not found</h1>
            <p className="mt-2 text-sm text-ink/70">It may have been withdrawn, or it belongs to another account.</p>
          </section>
        ) : (
          <FormError message={`We couldn't load this report. ${error.message}`} />
        )
      ) : !report ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" aria-label="Loading report" />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
          <div className={`space-y-5 ${fillColumn}`}>
            <header className={`${panel} space-y-4 p-5 sm:p-6`}>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="text-xs font-semibold tracking-wide text-ink/50">{report.reference_number}</p>
                  <h1 className="mt-1 font-serif text-3xl leading-tight text-forest sm:text-4xl">{report.title}</h1>
                  <p className="mt-1 text-sm text-ink/60">
                    {report.report_type_label} · Submitted {formatDate(report.submitted_at, true)}
                  </p>
                </div>
                <StatusBadge status={report.status} label={report.status_label} />
              </div>
              <Progress status={report.status} report={report} />
              {report.can.add_evidence && <EvidenceRequest report={report} onSent={setReport} />}
              <p className="whitespace-pre-line leading-relaxed text-ink/80">{report.description}</p>
              <dl className="grid grid-cols-1 gap-4 border-t border-ink/10 pt-4 text-sm sm:grid-cols-3">
                <div>
                  <dt className="text-xs text-ink/55">Waste category</dt>
                  <dd className="mt-1 flex items-center gap-2 font-medium text-ink">
                    {report.category ? (
                      <>
                        <span className={`grid h-7 w-7 place-items-center rounded-lg ${iconTone(report.category.icon)}`}>
                          <CategoryIcon name={report.category.icon} className="h-4 w-4" />
                        </span>
                        {report.category.name}
                      </>
                    ) : (
                      'Not specified'
                    )}
                  </dd>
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
              </dl>
              {report.can.edit && !editing && (
                <div className="flex flex-wrap gap-2 border-t border-ink/10 pt-4">
                  <button type="button" onClick={() => setEditing(true)} className="btn-outline px-4 py-2 text-xs">
                    Edit details
                  </button>
                  <button
                    type="button"
                    onClick={() => setWithdrawing(true)}
                    className="rounded-full px-4 py-2 text-xs font-semibold text-red-700 hover:bg-red-50"
                  >
                    Withdraw report
                  </button>
                  <p className="w-full text-xs text-ink/55">You can change or withdraw this report until our team starts reviewing it.</p>
                </div>
              )}
            </header>

            {editing && (
              <EditForm
                report={report}
                onCancel={() => setEditing(false)}
                onSaved={(r) => {
                  setReport(r)
                  setEditing(false)
                  toast('Report updated')
                }}
              />
            )}

            <section className={`${panel} p-5 sm:p-6`} aria-labelledby="photos-title">
              <h2 id="photos-title" className="font-serif text-2xl text-forest">
                Photos
              </h2>
              <div className="mt-4">
                <ImageGallery images={report.images} />
              </div>
              {report.can.edit && (
                <div className="mt-4 space-y-3 border-t border-ink/10 pt-4">
                  {report.images.length > 0 && (
                    <ul className="flex flex-wrap gap-2 text-xs">
                      {report.images.map((img, i) => (
                        <li key={img.id}>
                          <button
                            type="button"
                            onClick={() => setRemoving(img)}
                            className="rounded-full px-3 py-1.5 font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50"
                          >
                            Remove photo {i + 1}
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}
                  {report.images.length < MAX_IMAGES && (
                    <>
                      <ImagePicker value={newImages} onChange={setNewImages} existing={report.images.length} error={imageError} id="more-images" />
                      {newImages.length > 0 && (
                        <button type="button" onClick={uploadImages} disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-70">
                          {busy ? 'Uploading…' : `Upload ${newImages.length} photo${newImages.length > 1 ? 's' : ''}`}
                        </button>
                      )}
                    </>
                  )}
                </div>
              )}
            </section>
          </div>

          <aside className={`space-y-5 ${fillColumn}`}>
            <section className={`${panel} overflow-hidden`} aria-labelledby="location-title">
              <div className="h-[240px]">
                <ReportsMap reports={[report]} />
              </div>
              <div className="p-5">
                <h2 id="location-title" className="font-serif text-xl text-forest">
                  Location
                </h2>
                {report.location_description && <p className="mt-1 text-sm text-ink/80">{report.location_description}</p>}
                {report.address && <p className="mt-1 text-xs text-ink/55">Saved address: {report.address.label || report.address.formatted_address}</p>}
                <p className="mt-2 text-xs tabular-nums text-ink/55">
                  {report.latitude?.toFixed(6)}, {report.longitude?.toFixed(6)}
                </p>
              </div>
            </section>

            <section className={`${panel} p-5`} aria-labelledby="updates-title">
              <h2 id="updates-title" className="font-serif text-xl text-forest">
                Updates
              </h2>
              <div className="mt-4">
                <StatusTimeline history={report.status_history} />
              </div>
              {report.verification_updates?.length > 0 && (
                <ul className="mt-4 space-y-2 border-t border-ink/10 pt-4">
                  {report.verification_updates.map((u) => (
                    <li key={u.id} className="text-sm">
                      <p className="font-semibold text-ink">{u.label}</p>
                      <p className="text-xs text-ink/55">{formatDate(u.created_at, true)}</p>
                      {u.message && <p className="mt-1 rounded-lg bg-white/70 px-3 py-2 text-ink/80 ring-1 ring-ink/[0.06]">{u.message}</p>}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </aside>
        </div>
      )}

      <ConfirmDialog
        open={!!removing}
        title="Remove this photo?"
        confirmLabel="Remove photo"
        danger
        busy={busy}
        onConfirm={confirmRemove}
        onCancel={() => setRemoving(null)}
      >
        The photo is deleted from your report.
      </ConfirmDialog>
      <ConfirmDialog
        open={withdrawing}
        title="Withdraw this report?"
        confirmLabel="Withdraw report"
        danger
        busy={busy}
        onConfirm={confirmWithdraw}
        onCancel={() => setWithdrawing(false)}
      >
        It will no longer be reviewed. If the problem is still there later, you can make a new report.
      </ConfirmDialog>
    </DashboardShell>
  )
}
