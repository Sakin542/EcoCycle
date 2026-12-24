import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { isDemoMode, listMissedPickups, reportablePickups, reportMissedPickup } from '../api'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { Badge, errorText, MISSED_REASONS } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

/** /dashboard/missed-pickups: report a pickup that did not happen, and follow the outcome. */
export default function MissedPickups() {
  const toast = useToast()
  const [params] = useSearchParams()
  const [eligible, setEligible] = useState(null)
  const [reports, setReports] = useState(null)
  const [form, setForm] = useState({ collection_request_id: params.get('request') ?? '', reason: 'collector_no_show', description: '' })
  const [image, setImage] = useState(null)
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'])
  const load = useCallback(() => {
    reportablePickups().then(setEligible).catch(() => setEligible([]))
    listMissedPickups({ per_page: 50 })
      .then(({ data }) => setReports(data))
      .catch((e) => setError(e.message))
  }, [])
  useEffect(() => {
    if (!isDemoMode) load()
  }, [load, liveV])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError('')
    try {
      await reportMissedPickup({ ...form, collection_request_id: Number(form.collection_request_id) }, image)
      toast('Thank you. We will look into it.')
      setForm((f) => ({ ...f, collection_request_id: '', description: '' }))
      setImage(null)
      load()
    } catch (err) {
      setErrors(err.fields || {})
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <DashboardShell active="Missed Pickups">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Missed pickups</h1>
        <p className="mt-1 max-w-2xl text-sm text-ink/70">If a collector did not come, came late, or left waste behind, tell us. A team member checks every report.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Missed pickup reports need the EcoCycle API.</p>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[420px_minmax(0,1fr)]">
          <form onSubmit={submit} className={`${panel} space-y-4 p-5`} aria-label="Report a missed pickup">
            <h2 className="font-serif text-2xl text-forest">Report a missed pickup</h2>
            {eligible && eligible.length === 0 ? (
              <p className="text-sm text-ink/65">
                None of your pickups can be reported right now. A pickup can be reported once its time slot has ended. See your{' '}
                <Link to="/dashboard/collection-history" className="font-semibold text-forest hover:underline">
                  collection history
                </Link>
                .
              </p>
            ) : (
              <>
                <Field label="Which pickup?" id="mp-request" error={errors.collection_request_id}>
                  <select id="mp-request" value={form.collection_request_id} onChange={set('collection_request_id')} className={inputClass(errors.collection_request_id)}>
                    <option value="">Choose…</option>
                    {(eligible ?? []).map((r) => (
                      <option key={r.id} value={r.id}>
                        {r.request_code} · {r.when} · {r.status_label}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="What happened?" id="mp-reason" error={errors.reason}>
                  <select id="mp-reason" value={form.reason} onChange={set('reason')} className={inputClass(errors.reason)}>
                    {MISSED_REASONS.map(([v, l]) => (
                      <option key={v} value={v}>
                        {l}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Details" id="mp-desc" error={errors.description} hint="At least a sentence: when you waited, what was left…">
                  <textarea id="mp-desc" value={form.description} onChange={set('description')} minLength={10} maxLength={2000} className={`${inputClass(errors.description)} min-h-[90px]`} />
                </Field>
                <Field label="Photo (optional)" id="mp-image" error={errors.image}>
                  <input id="mp-image" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setImage(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
                </Field>
                <FormError message={error} />
                <button type="submit" disabled={busy || !form.collection_request_id || form.description.trim().length < 10} className="btn-primary w-full px-5 py-2.5 text-sm disabled:opacity-50">
                  {busy ? 'Sending…' : 'Send report'}
                </button>
              </>
            )}
          </form>

          <section className="space-y-3" aria-label="Your reports">
            <h2 className="font-serif text-2xl text-forest">Your reports</h2>
            {!reports ? (
              <div className={`${panel} h-32 animate-pulse`} />
            ) : reports.length === 0 ? (
              <p className={`${panel} p-6 text-sm text-ink/65`}>You have not reported any missed pickups.</p>
            ) : (
              <ul className="space-y-3">
                {reports.map((r) => (
                  <li key={r.id} className={`${panel} space-y-2 p-4`}>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <Link to={`/dashboard/collections/${r.collection_request_id}`} className="font-semibold text-ink hover:text-forest hover:underline">
                          {r.request?.request_code}
                        </Link>
                        <p className="text-xs text-ink/55">
                          {r.reason_label} · reported {formatDate(r.reported_at, true)}
                        </p>
                      </div>
                      <Badge status={r.status} label={r.status_label} />
                    </div>
                    <p className="text-sm text-ink/80">{r.description}</p>
                    {r.review_notes && <p className="rounded-lg bg-white/70 px-3 py-2 text-sm text-ink/80 ring-1 ring-ink/[0.06]">Our team: {r.review_notes}</p>}
                    {r.resolution_notes && <p className="rounded-lg bg-sage-100 px-3 py-2 text-sm text-forest">Outcome: {r.resolution_notes}</p>}
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      )}
    </DashboardShell>
  )
}
