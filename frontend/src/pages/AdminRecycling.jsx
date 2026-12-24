import { useCallback, useEffect, useState } from 'react'
import {
  adminCenters,
  adminCorrectItem,
  adminDisableGradingGuide,
  adminGradingAccuracy,
  adminGradingGuides,
  adminRecyclingStats,
  adminSaveGradingGuide,
  adminSubmission,
  adminSubmissions,
  downloadAdminRecycling,
  listWasteCategories,
} from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Empty, GRADES, GRADE_REASONS, GradeBadge, Loading, SUBMISSION_STATUS, SubmissionBadge, Timeline, estimateText, firstError, fmtDate, fmtKg, materialName, selectClass } from '../components/recycling/recyclingKit'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

function Filters({ f, set, centers, cats }) {
  return (
    <section className={`${panel} grid gap-3 p-4 sm:grid-cols-3 lg:grid-cols-6`} aria-label="Filters">
      {[
        ['from', 'From'],
        ['to', 'To'],
      ].map(([k, label]) => (
        <label key={k} className="text-xs font-semibold text-ink/70">
          {label}
          <input type="date" value={f[k]} onChange={(e) => set(k, e.target.value)} className={`${inputClass()} mt-1`} />
        </label>
      ))}
      <label className="text-xs font-semibold text-ink/70">
        Center
        <select value={f.recycling_center_id} onChange={(e) => set('recycling_center_id', e.target.value)} className={`${selectClass()} mt-1`}>
          <option value="">All</option>
          {centers.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </select>
      </label>
      <label className="text-xs font-semibold text-ink/70">
        Material
        <select value={f.waste_category_id} onChange={(e) => set('waste_category_id', e.target.value)} className={`${selectClass()} mt-1`}>
          <option value="">All</option>
          {cats.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </select>
      </label>
      <label className="text-xs font-semibold text-ink/70">
        Status
        <select value={f.status} onChange={(e) => set('status', e.target.value)} className={`${selectClass()} mt-1`}>
          <option value="">All</option>
          {Object.entries(SUBMISSION_STATUS).map(([v, s]) => (
            <option key={v} value={v}>
              {s.label}
            </option>
          ))}
        </select>
      </label>
      <label className="text-xs font-semibold text-ink/70">
        Code
        <input value={f.search} onChange={(e) => set('search', e.target.value)} className={`${inputClass()} mt-1`} placeholder="RS-…" />
      </label>
    </section>
  )
}

function Overview({ f, version }) {
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    adminRecyclingStats(f)
      .then((x) => (setStats(x), setError('')))
      .catch((e) => setError(e.message))
  }, [f, version])
  if (error) return <FormError message={error} />
  if (!stats) return <Loading h="h-48" />
  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <button type="button" disabled={busy} onClick={() => (setBusy(true), downloadAdminRecycling(f).catch((e) => setError(e.message)).finally(() => setBusy(false)))} className="btn-outline px-4 py-2 text-xs">
          {busy ? 'Preparing…' : '⇩ CSV'}
        </button>
      </div>
      <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        {[
          ['Submissions', stats.submissions],
          ['Received', fmtKg(stats.received_kg)],
          ['Accepted', fmtKg(stats.accepted_kg)],
          ['Recycled', fmtKg(stats.recycled_kg)],
          ['In process', fmtKg(stats.in_process_kg)],
          ['Rejected rate', stats.rejected_rate_percent == null ? '–' : `${stats.rejected_rate_percent} %`],
        ].map(([label, value]) => (
          <div key={label} className={`${panel} p-4`}>
            <dt className="text-xs font-semibold uppercase tracking-wide text-ink/50">{label}</dt>
            <dd className="mt-1 font-serif text-2xl text-forest tabular-nums">{value}</dd>
          </div>
        ))}
      </dl>
      <div className="grid gap-4 lg:grid-cols-2">
        <section className={`${panel} overflow-x-auto p-4`}>
          <h2 className="mb-2 font-serif text-lg text-forest">By material and grade</h2>
          {stats.by_material.length === 0 ? (
            <p className="text-sm text-ink/55">Nothing completed in this period.</p>
          ) : (
            <table className="w-full min-w-[420px] text-sm">
              <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
                <tr>
                  <th className="py-1.5">Material</th>
                  <th className="py-1.5 text-right">Accepted</th>
                  <th className="py-1.5 text-right">Rejected</th>
                  {GRADES.map((g) => (
                    <th key={g.value} className="py-1.5 text-right">
                      <span aria-hidden="true">{g.icon} </span>
                      {g.value === 'rejected' ? 'Rej.' : g.value}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/10">
                {stats.by_material.map((m) => (
                  <tr key={m.material}>
                    <td className="py-1.5 font-medium">{m.material}</td>
                    <td className="py-1.5 text-right tabular-nums">{fmtKg(m.accepted_kg)}</td>
                    <td className="py-1.5 text-right tabular-nums">{fmtKg(m.rejected_kg)}</td>
                    {GRADES.map((g) => (
                      <td key={g.value} className="py-1.5 text-right tabular-nums">
                        {m.grades?.[g.value] ?? 0}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </section>
        <section className={`${panel} p-4`}>
          <h2 className="mb-2 font-serif text-lg text-forest">Why material was graded C or rejected</h2>
          {Object.keys(stats.reasons || {}).length === 0 ? (
            <p className="text-sm text-ink/55">No reasons recorded.</p>
          ) : (
            <ul className="space-y-1 text-sm">
              {Object.entries(stats.reasons).map(([r, n]) => (
                <li key={r} className="flex justify-between">
                  <span>{r}</span>
                  <span className="font-semibold tabular-nums">{n}</span>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </div>
  )
}

function CorrectForm({ item, onDone }) {
  const [form, setForm] = useState({ received_weight_kg: item.received_weight_kg ?? '', accepted_weight_kg: item.accepted_weight_kg ?? '', rejected_weight_kg: item.rejected_weight_kg ?? '', grade: item.grade ?? '', grade_reason: item.grade_reason ?? '', grade_reason_text: item.grade_reason_text ?? '', reason: '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await adminCorrectItem(item.id, Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v])))
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={save} className="mt-2 grid gap-2 rounded-xl bg-white p-3 ring-1 ring-ink/10 sm:grid-cols-3">
      <div className="sm:col-span-3">
        <FormError message={error} />
      </div>
      {[
        ['received_weight_kg', 'Received kg'],
        ['accepted_weight_kg', 'Accepted kg'],
        ['rejected_weight_kg', 'Rejected kg'],
      ].map(([k, label]) => (
        <label key={k} className="text-xs font-semibold text-ink/70">
          {label}
          <input type="number" min="0" step="0.01" value={form[k]} onChange={(e) => setForm((f) => ({ ...f, [k]: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
      ))}
      <label className="text-xs font-semibold text-ink/70">
        Grade
        <select value={form.grade} onChange={(e) => setForm((f) => ({ ...f, grade: e.target.value }))} className={`${selectClass()} mt-1`}>
          {GRADES.map((g) => (
            <option key={g.value} value={g.value}>
              {g.label}
            </option>
          ))}
        </select>
      </label>
      <label className="text-xs font-semibold text-ink/70">
        Grade reason
        <select value={form.grade_reason} onChange={(e) => setForm((f) => ({ ...f, grade_reason: e.target.value }))} className={`${selectClass()} mt-1`}>
          <option value="">–</option>
          {GRADE_REASONS.map((g) => (
            <option key={g.value} value={g.value}>
              {g.label}
            </option>
          ))}
        </select>
      </label>
      <label className="text-xs font-semibold text-ink/70">
        Reason text (for “Other”)
        <input value={form.grade_reason_text} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, grade_reason_text: e.target.value }))} className={`${inputClass()} mt-1`} />
      </label>
      <label className="text-xs font-semibold text-ink/70 sm:col-span-3">
        Why you are correcting it (kept in the history)
        <input required value={form.reason} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} className={`${inputClass()} mt-1`} />
      </label>
      <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-xs sm:col-span-3 sm:justify-self-start">
        {busy ? 'Saving…' : 'Save correction'}
      </button>
    </form>
  )
}

function Detail({ id, version, onClose }) {
  const toast = useToast()
  const [s, setS] = useState(null)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null)
  const [bump, setBump] = useState(0)
  useEffect(() => {
    adminSubmission(id)
      .then((x) => (setS(x), setError('')))
      .catch((e) => setError(e.message))
  }, [id, version, bump])
  if (error) return <FormError message={error} />
  if (!s) return <Loading h="h-96" />
  return (
    <section className={`${panel} space-y-3 p-5`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="font-mono text-xl font-bold text-forest">{s.submission_code}</p>
          <p className="text-sm text-ink/65">
            {s.resident?.first_name} · {s.center?.name} · {fmtDate(s.planned_date)} · {s.method === 'pickup' ? `Pickup ${s.pickup?.request_code ?? ''}` : 'Drop-off'}
          </p>
        </div>
        <div className="flex items-center gap-2">
          <SubmissionBadge status={s.status} />
          <button type="button" onClick={onClose} className="text-xs font-semibold text-forest underline">
            Close
          </button>
        </div>
      </div>
      <ul className="divide-y divide-ink/10">
        {s.items.map((i) => (
          <li key={i.id} className="py-2 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span>
                <span className="font-semibold">{materialName(i)}</span> · est. {estimateText(i)}
                {i.received_weight_kg != null && ` · ${fmtKg(i.received_weight_kg)} received, ${fmtKg(i.accepted_weight_kg)} accepted`}
                {i.processing && ` · ${i.processing.label}`}
                {i.ai_record && <span className="text-xs text-ink/55"> · AI suggested {i.ai_record.suggested} ({i.ai_record.agreed ? 'staff agreed' : 'staff chose differently'})</span>}
              </span>
              <span className="flex items-center gap-2">
                <GradeBadge grade={i.grade} />
                {s.status === 'completed' && (
                  <button type="button" onClick={() => setEditing(editing === i.id ? null : i.id)} className="text-xs font-semibold text-forest underline">
                    Correct<span className="sr-only">{` ${materialName(i)}`}</span>
                  </button>
                )}
              </span>
            </div>
            {editing === i.id && <CorrectForm item={i} onDone={() => (toast('Correction saved'), setEditing(null), setBump((b) => b + 1))} />}
          </li>
        ))}
      </ul>
      <Timeline history={s.history} />
    </section>
  )
}

function Submissions({ f, version }) {
  const [res, setRes] = useState(null)
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => setPage(1), [f])
  useEffect(() => {
    adminSubmissions({ ...f, page })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [f, page, version])
  const last = res?.meta?.pagination?.last_page ?? 1
  return (
    <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
      <section className="space-y-2" aria-label="Submissions">
        <FormError message={error} />
        {!res && !error && <Loading h="h-40" />}
        {res?.data?.length === 0 && <Empty title="No submissions">Nothing matches these filters.</Empty>}
        {res?.data?.map((s) => (
          <button key={s.id} type="button" onClick={() => setOpen(s.id)} aria-current={open === s.id ? 'true' : undefined} className={`${panel} block w-full p-4 text-left ${open === s.id ? 'ring-2 ring-forest' : ''}`}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <p className="font-mono font-semibold text-forest">{s.submission_code}</p>
              <SubmissionBadge status={s.status} />
            </div>
            <p className="text-xs text-ink/60">
              {s.center?.name} · {fmtDate(s.planned_date)} · {fmtKg(s.totals.accepted_kg)} accepted
            </p>
          </button>
        ))}
        {last > 1 && (
          <div className="flex items-center gap-2 text-sm">
            <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="btn-outline px-3 py-1.5 text-xs">
              Previous
            </button>
            <span>
              Page {page} of {last}
            </span>
            <button type="button" disabled={page >= last} onClick={() => setPage((p) => p + 1)} className="btn-outline px-3 py-1.5 text-xs">
              Next
            </button>
          </div>
        )}
      </section>
      <div>{open ? <Detail key={open} id={open} version={version} onClose={() => setOpen(null)} /> : <Empty title="Choose a submission">Its materials, grades, history and corrections show here.</Empty>}</div>
    </div>
  )
}

function Guides({ cats }) {
  const toast = useToast()
  const [rows, setRows] = useState(null)
  const [form, setForm] = useState({ waste_category_id: '', grade: 'A', description: '' })
  const [photo, setPhoto] = useState(null)
  const [error, setError] = useState('')
  const [bump, setBump] = useState(0)
  useEffect(() => {
    adminGradingGuides()
      .then(setRows)
      .catch((e) => setError(e.message))
  }, [bump])
  const save = async (e) => {
    e.preventDefault()
    setError('')
    try {
      await adminSaveGradingGuide({ ...form, active: true }, photo)
      toast('Guide saved')
      setForm((f) => ({ ...f, description: '' }))
      setPhoto(null)
      setBump((b) => b + 1)
    } catch (err) {
      setError(firstError(err))
    }
  }
  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
      <form onSubmit={save} className={`${panel} space-y-3 p-5`}>
        <h2 className="font-serif text-lg text-forest">Add or change a guide</h2>
        <p className="text-xs text-ink/60">Shown beside the grade buttons at the counter and to residents before they submit.</p>
        <FormError message={error} />
        <label className="block text-xs font-semibold text-ink/70">
          Material
          <select required value={form.waste_category_id} onChange={(e) => setForm((f) => ({ ...f, waste_category_id: e.target.value }))} className={`${selectClass()} mt-1`}>
            <option value="">Choose…</option>
            {cats.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <fieldset>
          <legend className="text-xs font-semibold text-ink/70">Grade</legend>
          <div className="mt-1 flex flex-wrap gap-2">
            {GRADES.map((g) => (
              <label key={g.value} className={`cursor-pointer rounded-xl px-3 py-1.5 text-xs font-semibold ring-1 ${form.grade === g.value ? g.tone : 'ring-ink/15'}`}>
                <input type="radio" name="grade" value={g.value} checked={form.grade === g.value} onChange={() => setForm((f) => ({ ...f, grade: g.value }))} className="sr-only" />
                <span aria-hidden="true">{g.icon} </span>
                {g.label}
              </label>
            ))}
          </div>
        </fieldset>
        <label className="block text-xs font-semibold text-ink/70">
          What it means
          <textarea required rows={3} maxLength={2000} value={form.description} onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
        <label className="block text-xs font-semibold text-ink/70">
          Example photo (optional)
          <input type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block text-sm" />
        </label>
        <button type="submit" className="btn-primary px-5 py-2 text-xs">
          Save guide
        </button>
      </form>
      <section className={`${panel} p-5`}>
        <h2 className="mb-2 font-serif text-lg text-forest">Current guides</h2>
        {!rows ? (
          <Loading h="h-32" />
        ) : rows.length === 0 ? (
          <p className="text-sm text-ink/55">No guides yet.</p>
        ) : (
          <ul className="divide-y divide-ink/10 text-sm">
            {rows.map((g) => (
              <li key={g.id} className="flex flex-wrap items-start justify-between gap-2 py-2">
                <span className={g.active ? '' : 'opacity-50'}>
                  <span className="font-semibold">{g.material}</span> · <GradeBadge grade={g.grade} />
                  <span className="block text-ink/70">{g.description}</span>
                </span>
                {g.active && (
                  <button type="button" className="text-xs font-semibold text-red-700 underline" onClick={() => adminDisableGradingGuide(g.id).then(() => setBump((b) => b + 1))}>
                    Switch off
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}

function Accuracy({ version }) {
  const [r, setR] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    adminGradingAccuracy()
      .then((x) => (setR(x), setError('')))
      .catch((e) => setError(e.message))
  }, [version])
  if (error) return <FormError message={error} />
  if (!r) return <Loading h="h-48" />
  const active = r.grading_enabled && r.grader?.loaded
  return (
    <div className="space-y-4">
      <section className={`${panel} space-y-1 p-5`} role="status">
        <h2 className="font-serif text-lg text-forest">AI grading status</h2>
        <p className="text-sm">
          <span aria-hidden="true">{active ? '✓ ' : 'ⓘ '}</span>
          {active
            ? `Suggestions are on, from ${r.grader.model} for: ${r.grader.materials.join(', ')}.`
            : r.grader == null
              ? 'The AI service is not reachable, so no grade suggestions are made.'
              : !r.grader.loaded
                ? 'No grading model is installed yet. Staff grade by hand; their grades and center photos are collected for training.'
                : 'A grading model is installed but suggestions are switched off (VISION_GRADING_ENABLED).'}
        </p>
        <p className="text-xs text-ink/55">The photo check (which material it looks like) works with the existing models. A grade is only ever suggested by a trained grading model, never invented.</p>
      </section>
      <section className={`${panel} overflow-x-auto p-5`}>
        <h2 className="mb-2 font-serif text-lg text-forest">Graded photos collected for training</h2>
        <p className="mb-2 text-xs text-ink/60">
          Target per material and grade: {r.photos.target.photos} photos from {r.photos.target.lots} lots at {r.photos.target.places} or more places (a starting point,
          not a promise). Counted: center photos graded here, and your own graded photos imported with import_grading_photos.py
          {r.photos.own_summary_updated_at ? ` (last import ${new Date(r.photos.own_summary_updated_at).toLocaleString()})` : ' (none imported yet)'}. Nothing is trained automatically.
        </p>
        {r.photos.collected.length === 0 ? (
          <p className="text-sm text-ink/55">No graded photos yet. Take photos at the counter when you grade.</p>
        ) : (
          <table className="w-full min-w-[560px] text-sm">
            <caption className="sr-only">Photos, lots and places per material and grade, with what is still missing.</caption>
            <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
              <tr>
                <th className="py-1.5">Material</th>
                {['A', 'B', 'C'].map((g) => (
                  <th key={g} className="py-1.5 text-right">
                    {g}: photos / lots / places
                  </th>
                ))}
                <th className="py-1.5 text-right">Ready</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-ink/10">
              {r.photos.collected.map((m) => (
                <tr key={m.material}>
                  <td className="py-1.5 font-medium">{m.name}</td>
                  {['A', 'B', 'C'].map((g) => {
                    const x = m.grades[g]
                    const missing = Object.entries(x.missing).map(([k, n]) => `${n} ${k}`).join(', ')
                    return (
                      <td key={g} className="py-1.5 text-right tabular-nums" title={`Center ${x.center.photos} photos · own ${x.own.photos} photos`}>
                        {x.total.photos} / {x.total.lots} / {x.total.places}
                        <span className="block text-[11px] text-ink/55">{x.ready ? '✓ target met' : `needs ${missing}`}</span>
                        <span className="block text-[11px] text-ink/45">center {x.center.photos} · own {x.own.photos}</span>
                      </td>
                    )
                  })}
                  <td className="py-1.5 text-right">{m.ready_for_training ? '✓ Yes' : '– Not yet'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
      <section className={`${panel} overflow-x-auto p-5`}>
        <h2 className="mb-2 font-serif text-lg text-forest">Suggested against final grade</h2>
        <p className="mb-2 text-sm">
          {r.suggestions} suggestion(s) shown · staff agreed {r.agreement_percent == null ? '–' : `${r.agreement_percent} %`} of the time
        </p>
        <table className="w-full min-w-[400px] text-sm">
          <caption className="sr-only">Rows: AI suggestion. Columns: final staff grade.</caption>
          <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
            <tr>
              <th className="py-1.5">AI said ↓ / staff chose →</th>
              {['A', 'B', 'C', 'rejected'].map((g) => (
                <th key={g} className="py-1.5 text-right">
                  {g === 'rejected' ? 'Rejected' : g}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-ink/10">
            {Object.entries(r.confusion).map(([sug, row]) => (
              <tr key={sug}>
                <th scope="row" className="py-1.5 text-left font-medium">
                  {sug}
                </th>
                {Object.entries(row).map(([fin, n]) => (
                  <td key={fin} className={`py-1.5 text-right tabular-nums ${sug === fin ? 'font-semibold text-forest' : ''}`}>
                    {n}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
        {r.by_model.length > 0 && (
          <ul className="mt-3 space-y-1 text-sm">
            {r.by_model.map((m) => (
              <li key={m.model}>
                <span className="font-semibold">{m.model}</span>: {m.suggestions} suggestions, {m.agreement_percent ?? '–'} % agreed
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}

/** STEP 18: admins: overview, every submission with corrections, grading guides and the AI accuracy page. Live. */
export default function AdminRecycling() {
  const live = useLiveVersion(['recycling-submissions'], { staff: true })
  const [tab, setTab] = useState('overview')
  const [f, setF] = useState({ from: '', to: '', recycling_center_id: '', waste_category_id: '', status: '', search: '' })
  const [centers, setCenters] = useState([])
  const [cats, setCats] = useState([])
  const set = useCallback((k, v) => setF((x) => ({ ...x, [k]: v })), [])
  useEffect(() => {
    adminCenters({ per_page: 100 })
      .then(({ data }) => setCenters(data))
      .catch(() => {})
    listWasteCategories({ per_page: 100 })
      .then(({ data }) => setCats(data))
      .catch(() => {})
  }, [])
  return (
    <DashboardShell active="Recycling Admin">
      <div className="space-y-4">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Recycling</h1>
            <p className="text-sm text-ink/65">Submissions to every center, grades, corrections and the AI grading status.</p>
          </div>
          <div className="flex flex-wrap gap-1" role="tablist">
            {[
              ['overview', 'Overview'],
              ['submissions', 'Submissions'],
              ['guides', 'Grading guides'],
              ['accuracy', 'AI accuracy'],
            ].map(([k, label]) => (
              <button key={k} type="button" role="tab" aria-selected={tab === k} onClick={() => setTab(k)} className={`rounded-xl px-3.5 py-2 text-sm font-semibold ${tab === k ? 'bg-forest text-white' : 'bg-white text-forest ring-1 ring-ink/10'}`}>
                {label}
              </button>
            ))}
          </div>
        </header>
        {['overview', 'submissions'].includes(tab) && <Filters f={f} set={set} centers={centers} cats={cats} />}
        {tab === 'overview' && <Overview f={f} version={live} />}
        {tab === 'submissions' && <Submissions f={f} version={live} />}
        {tab === 'guides' && <Guides cats={cats} />}
        {tab === 'accuracy' && <Accuracy version={live} />}
      </div>
    </DashboardShell>
  )
}
