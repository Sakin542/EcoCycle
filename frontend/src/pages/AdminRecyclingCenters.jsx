import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  adminArchiveCenter,
  adminCenter,
  adminCenterManagers,
  adminCenterReviews,
  adminCenterStatistics,
  adminCenters,
  adminCorrectRecord,
  adminCreateCenter,
  adminDecideCenterChanges,
  adminDecideCenterMaterial,
  adminHideReview,
  adminRejectCenter,
  adminRestoreCenter,
  adminSetCenterManager,
  adminUnhideReview,
  adminUpdateCenter,
  adminVerifyCenter,
  downloadAdminCenterStatistics,
  recyclingRecords,
} from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import {
  CapacityBar,
  CenterForm,
  Empty,
  Loading,
  OpenBadge,
  OperatingBadge,
  RatingSummary,
  RecordBadge,
  VerificationBadge,
  WeekTable,
  firstError,
  fmtDate,
  fmtDateTime,
  fmtKg,
  selectClass,
} from '../components/centers/centerKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'
import { StatisticsView } from './ManageRecyclingCenter'
import { ReviewItem } from './RecyclingCenterDetail'

const QUEUES = [
  ['', 'All centers'],
  ['verification', 'Verification queue'],
  ['changes', 'Detail changes'],
  ['materials', 'Materials to approve'],
  ['license', 'Licenses expiring'],
  ['archived', 'Archived'],
]

/** A reason prompt (reject, hide, correct) inside the shared dialog. */
function ReasonDialog({ open, title, label = 'Reason', confirmLabel, onConfirm, onCancel, danger, children }) {
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    if (open) (setReason(''), setError(''))
  }, [open])
  return (
    <ConfirmDialog
      open={open}
      title={title}
      confirmLabel={confirmLabel}
      danger={danger}
      busy={busy}
      onCancel={onCancel}
      onConfirm={async () => {
        if (!reason.trim()) return setError('Please give a reason.')
        setBusy(true)
        try {
          await onConfirm(reason.trim())
        } catch (err) {
          setError(firstError(err))
        } finally {
          setBusy(false)
        }
      }}
    >
      {children}
      <label className="mt-2 block text-sm font-semibold">
        {label}
        <input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} className={`${inputClass(error)} mt-1`} autoFocus />
      </label>
      {error && <p className="mt-1 text-xs font-medium text-red-700">{error}</p>}
    </ConfirmDialog>
  )
}

function CorrectForm({ record, onDone, onCancel }) {
  const [form, setForm] = useState({ received_weight: record.received_weight, recycled_weight: record.recycled_weight, rejected_weight: record.rejected_weight, loss_note: record.loss_note ?? '', reason: '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const send = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await adminCorrectRecord(record.id, { ...form, loss_note: form.loss_note || null })
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={send} className="mt-2 grid gap-2 rounded-xl bg-white p-3 ring-1 ring-ink/10 sm:grid-cols-3">
      <div className="sm:col-span-3">
        <FormError message={error} />
      </div>
      {['received_weight', 'recycled_weight', 'rejected_weight'].map((k) => (
        <label key={k} className="text-xs font-semibold text-ink/70">
          {k.split('_')[0][0].toUpperCase() + k.split('_')[0].slice(1)} kg
          <input type="number" min="0" step="0.01" value={form[k]} onChange={(e) => setForm((f) => ({ ...f, [k]: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
      ))}
      <label className="text-xs font-semibold text-ink/70 sm:col-span-3">
        Loss note
        <input value={form.loss_note} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, loss_note: e.target.value }))} className={`${inputClass()} mt-1`} />
      </label>
      <label className="text-xs font-semibold text-ink/70 sm:col-span-3">
        Reason for the correction (kept with the record)
        <input required value={form.reason} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} className={`${inputClass()} mt-1`} />
      </label>
      <div className="flex gap-2 sm:col-span-3">
        <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-xs">
          {busy ? 'Saving…' : 'Save correction'}
        </button>
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
      </div>
    </form>
  )
}

function CenterRecords({ center, version }) {
  const [res, setRes] = useState(null)
  const [correcting, setCorrecting] = useState(null)
  const [bump, setBump] = useState(0)
  useEffect(() => {
    recyclingRecords({ recycling_center_id: center.id, per_page: 20 })
      .then(setRes)
      .catch(() => setRes({ data: [] }))
  }, [center.id, version, bump])
  if (!res) return <Loading h="h-24" />
  if (!res.data.length) return <p className="text-sm text-ink/60">No records yet.</p>
  return (
    <ul className="divide-y divide-ink/10">
      {res.data.map((r) => (
        <li key={r.id} className="py-2">
          <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span>
              <span className="font-semibold">#{r.id}</span> · {r.category?.name} · {fmtKg(r.received_weight)} · {fmtDateTime(r.received_at)}
              {r.final && ` · recycled ${fmtKg(r.recycled_weight)}, rejected ${fmtKg(r.rejected_weight)}`}
              {r.corrected_at && <span className="text-xs text-ink/55"> · corrected: {r.correction_reason}</span>}
            </span>
            <span className="flex items-center gap-2">
              <RecordBadge status={r.status} />
              {r.final && (
                <button type="button" onClick={() => setCorrecting(r.id)} className="text-xs font-semibold text-forest underline">
                  Correct<span className="sr-only">{` record ${r.id}`}</span>
                </button>
              )}
            </span>
          </div>
          {correcting === r.id && <CorrectForm record={r} onCancel={() => setCorrecting(null)} onDone={() => (setCorrecting(null), setBump((b) => b + 1))} />}
        </li>
      ))}
    </ul>
  )
}

function CenterDetail({ id, version, onClose, onChanged }) {
  const toast = useToast()
  const [c, setC] = useState(null)
  const [error, setError] = useState('')
  const [managers, setManagers] = useState([])
  const [dialog, setDialog] = useState(null) // reject | changes-no | archive
  const [editing, setEditing] = useState(false)
  const [bump, setBump] = useState(0)
  useEffect(() => {
    adminCenter(id)
      .then((x) => (setC(x), setError('')))
      .catch((e) => setError(e.message))
  }, [id, version, bump])
  useEffect(() => {
    adminCenterManagers()
      .then(setManagers)
      .catch(() => {})
  }, [])
  const act = async (fn, msg) => {
    try {
      await fn()
      toast(msg)
      setDialog(null)
      setBump((b) => b + 1)
      onChanged()
    } catch (err) {
      toast(firstError(err))
      throw err
    }
  }

  if (error) return <FormError message={error} />
  if (!c) return <Loading h="h-96" />
  const pendingMaterials = c.materials?.filter((m) => m.approval_status === 'pending') ?? []
  return (
    <section className={`${panel} space-y-4 p-5`} aria-labelledby="detail-h">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="text-xs font-semibold text-ink/50">
            {c.center_code} · reg. {c.registration_number}
          </p>
          <h2 id="detail-h" className="font-serif text-2xl text-forest">
            {c.name}
          </h2>
          <p className="text-sm text-ink/65">{c.location_text}</p>
          <div className="mt-1 flex flex-wrap gap-2">
            <VerificationBadge status={c.verification_status} />
            <OperatingBadge status={c.operating_status} />
            {c.operating_status === 'open' && <OpenBadge open={c.open} />}
            {c.archived && <span className="rounded-full bg-ink/10 px-2.5 py-1 text-[11px] font-semibold">▣ Archived</span>}
          </div>
        </div>
        <button type="button" onClick={onClose} className="text-xs font-semibold text-forest underline">
          Close
        </button>
      </div>

      {c.license_warning && (
        <p className="rounded-xl bg-[#FDF3E1] px-3 py-2 text-sm text-[#7A4A05]" role="alert">
          ▲ {c.license_warning}
        </p>
      )}

      {c.verification_status !== 'verified' && !c.archived && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl bg-sage-50 p-3">
          <span className="text-sm font-semibold text-forest">Application</span>
          {c.rejection_reason && <span className="text-xs text-ink/65">Rejected: {c.rejection_reason}</span>}
          <button type="button" className="btn-primary px-4 py-2 text-xs" onClick={() => act(() => adminVerifyCenter(c.id), 'Center verified').catch(() => {})}>
            ✓ Verify
          </button>
          {c.verification_status === 'pending' && (
            <button type="button" className="btn-outline px-4 py-2 text-xs" onClick={() => setDialog('reject')}>
              ✕ Reject
            </button>
          )}
        </div>
      )}

      {c.pending_changes && (
        <div className="rounded-xl bg-[#FDF3E1] p-3 text-sm">
          <p className="font-semibold text-[#7A4A05]">Changes from the manager ({fmtDateTime(c.pending_changes_at)})</p>
          <table className="mt-1 w-full text-xs">
            <thead>
              <tr className="text-left text-ink/55">
                <th className="py-1">Field</th>
                <th className="py-1">Now</th>
                <th className="py-1">Requested</th>
              </tr>
            </thead>
            <tbody>
              {Object.entries(c.pending_changes).map(([k, v]) => (
                <tr key={k}>
                  <td className="py-1 font-semibold">{k.replaceAll('_', ' ')}</td>
                  <td className="py-1">{String(c[k] ?? '–')}</td>
                  <td className="py-1">{String(v ?? '–')}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <div className="mt-2 flex gap-2">
            <button type="button" className="btn-primary px-3 py-1.5 text-xs" onClick={() => act(() => adminDecideCenterChanges(c.id, true), 'Changes approved').catch(() => {})}>
              Approve changes
            </button>
            <button type="button" className="btn-outline px-3 py-1.5 text-xs" onClick={() => setDialog('changes-no')}>
              Reject changes
            </button>
          </div>
        </div>
      )}

      {pendingMaterials.length > 0 && (
        <div className="rounded-xl bg-[#FDF3E1] p-3 text-sm">
          <p className="font-semibold text-[#7A4A05]">Materials waiting for approval</p>
          <ul className="mt-1 space-y-1">
            {pendingMaterials.map((m) => (
              <li key={m.id} className="flex flex-wrap items-center justify-between gap-2">
                <span>
                  {m.category}
                  {m.condition_note ? ` · ${m.condition_note}` : ''}
                </span>
                <span className="flex gap-2">
                  <button type="button" className="btn-primary px-3 py-1 text-xs" onClick={() => act(() => adminDecideCenterMaterial(c.id, m.id, true), 'Material approved').catch(() => {})}>
                    Approve<span className="sr-only">{` ${m.category}`}</span>
                  </button>
                  <button type="button" className="btn-outline px-3 py-1 text-xs" onClick={() => act(() => adminDecideCenterMaterial(c.id, m.id, false), 'Material not approved').catch(() => {})}>
                    Refuse<span className="sr-only">{` ${m.category}`}</span>
                  </button>
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}

      <div className="grid gap-4 lg:grid-cols-2">
        <div className="space-y-3">
          <CapacityBar title="Today’s use" part={c.capacity?.today} />
          <CapacityBar title="Storage" part={c.capacity?.storage} />
          <RatingSummary rating={c.rating} />
          <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
            <dt className="text-ink/55">Phone</dt>
            <dd>{c.phone ?? '–'}</dd>
            <dt className="text-ink/55">Email</dt>
            <dd>{c.email ?? '–'}</dd>
            <dt className="text-ink/55">License</dt>
            <dd>
              {c.license_number ?? '–'}
              {c.license_expires_on ? ` · expires ${fmtDate(c.license_expires_on)}` : ''}
              {c.license_file_url && (
                <a href={c.license_file_url} target="_blank" rel="noopener noreferrer" className="ml-2 font-semibold text-forest underline">
                  Open file ↗
                </a>
              )}
            </dd>
          </dl>
          <label className="block text-xs font-semibold text-ink/70">
            Manager (Recycling Center Manager role only)
            <select value={c.manager?.id ?? ''} onChange={(e) => act(() => adminSetCenterManager(c.id, e.target.value), 'Manager saved').catch(() => {})} className={`${selectClass()} mt-1`}>
              <option value="">No manager</option>
              {managers.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.name} ({m.email})
                </option>
              ))}
            </select>
          </label>
        </div>
        <WeekTable week={c.week} special={c.special_hours} />
      </div>

      <div className="flex flex-wrap gap-2">
        {!c.archived && (
          <button type="button" className="btn-outline px-4 py-2 text-xs" onClick={() => setEditing((e) => !e)} aria-expanded={editing}>
            {editing ? 'Close editor' : 'Edit details'}
          </button>
        )}
        {c.archived ? (
          <button type="button" className="btn-outline px-4 py-2 text-xs" onClick={() => act(() => adminRestoreCenter(c.id), 'Center restored').catch(() => {})}>
            Restore
          </button>
        ) : (
          <button type="button" className="btn-outline px-4 py-2 text-xs text-red-700" onClick={() => setDialog('archive')}>
            Archive
          </button>
        )}
        {c.verification_status === 'verified' && (
          <Link to={`/recycling-centers/${c.id}`} className="px-2 py-2 text-xs font-semibold text-forest underline">
            Public page
          </Link>
        )}
      </div>
      {editing && (
        <CenterForm
          key={c.id}
          center={c}
          onSubmit={async (fields, files) => {
            await adminUpdateCenter(c.id, fields, files)
            toast('Center updated')
            setEditing(false)
            setBump((b) => b + 1)
            onChanged()
          }}
        />
      )}

      <div>
        <h3 className="mb-1 font-serif text-lg text-forest">Processing records</h3>
        <CenterRecords center={c} version={version + bump} />
      </div>

      <ReasonDialog open={dialog === 'reject'} title="Reject this application" confirmLabel="Reject" danger onCancel={() => setDialog(null)} onConfirm={(r) => act(() => adminRejectCenter(c.id, r), 'Application rejected')}>
        The manager sees the reason and can fix the details.
      </ReasonDialog>
      <ReasonDialog open={dialog === 'changes-no'} title="Reject these changes" label="Note for the manager" confirmLabel="Reject changes" onCancel={() => setDialog(null)} onConfirm={(r) => act(() => adminDecideCenterChanges(c.id, false, r), 'Changes rejected')} />
      <ConfirmDialog open={dialog === 'archive'} title="Archive this center?" confirmLabel="Archive" danger onCancel={() => setDialog(null)} onConfirm={() => act(() => adminArchiveCenter(c.id), 'Center archived').catch(() => {})}>
        Residents and the manager stop seeing it. Records are kept and it can be restored. Not possible while waste is still in processing.
      </ConfirmDialog>
    </section>
  )
}

function Moderation({ version }) {
  const toast = useToast()
  const [status, setStatus] = useState('reported')
  const [rows, setRows] = useState(null)
  const [hiding, setHiding] = useState(null)
  const [bump, setBump] = useState(0)
  useEffect(() => {
    adminCenterReviews({ status })
      .then(({ data }) => setRows(data))
      .catch(() => setRows([]))
  }, [status, version, bump])
  return (
    <section className={`${panel} p-5`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-serif text-xl text-forest">Review moderation</h2>
        <label className="text-xs font-semibold text-ink/70">
          Show{' '}
          <select value={status} onChange={(e) => setStatus(e.target.value)} className={`${selectClass()} ml-1 inline-block w-40 py-1.5`}>
            <option value="reported">Reported</option>
            <option value="published">Published</option>
            <option value="hidden">Hidden</option>
            <option value="">All</option>
          </select>
        </label>
      </div>
      {!rows ? (
        <Loading h="h-24" />
      ) : rows.length === 0 ? (
        <p className="mt-3 text-sm text-ink/60">Nothing here.</p>
      ) : (
        <ul className="divide-y divide-ink/10">
          {rows.map((r) => (
            <ReviewItem key={r.id} r={r}>
              <p className="mt-1 text-xs text-ink/55">
                {r.center?.name}
                {r.status === 'hidden' ? ` · ✕ hidden: ${r.hidden_reason}` : ''}
              </p>
              {r.reports?.map((x) => (
                <p key={x.id} className="text-xs text-[#7A4A05]">
                  ▲ Report ({x.status}): {x.reason}
                </p>
              ))}
              <div className="mt-1 flex gap-3 text-xs font-semibold">
                {r.status === 'hidden' ? (
                  <button type="button" className="text-forest underline" onClick={() => adminUnhideReview(r.id).then(() => (toast('Review published again'), setBump((b) => b + 1)))}>
                    Publish again
                  </button>
                ) : (
                  <button type="button" className="text-red-700 underline" onClick={() => setHiding(r.id)}>
                    Hide
                  </button>
                )}
              </div>
            </ReviewItem>
          ))}
        </ul>
      )}
      <ReasonDialog
        open={!!hiding}
        title="Hide this review"
        confirmLabel="Hide"
        danger
        onCancel={() => setHiding(null)}
        onConfirm={async (reason) => {
          await adminHideReview(hiding, reason)
          toast('Review hidden: it leaves the average')
          setHiding(null)
          setBump((b) => b + 1)
        }}
      >
        Hidden reviews leave the center’s average. The resident’s review is kept.
      </ReasonDialog>
    </section>
  )
}

/** STEP 17: admins: every center, verification queue, approvals, detail, records, moderation and statistics. Live. */
export default function AdminRecyclingCenters() {
  const toast = useToast()
  const live = useLiveVersion(['recycling-centers'], { staff: true })
  const [queue, setQueue] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [open, setOpen] = useState(null)
  const [view, setView] = useState('centers') // centers | reviews | statistics | create
  const [bump, setBump] = useState(0)
  const version = live + bump
  const changed = useCallback(() => setBump((b) => b + 1), [])

  useEffect(() => {
    const t = setTimeout(
      () =>
        adminCenters({ queue: queue === 'archived' ? '' : queue, archived: queue === 'archived' ? 'only' : '', search: search.trim(), page })
          .then((r) => (setRes(r), setError('')))
          .catch((e) => setError(e.message)),
      search ? 300 : 0,
    )
    return () => clearTimeout(t)
  }, [queue, search, page, version])
  const counts = res?.meta?.queues ?? {}
  const last = res?.meta?.pagination?.last_page ?? 1
  const loadStats = useCallback((range) => adminCenterStatistics(range), [])

  return (
    <DashboardShell active="Recycling Centers Admin">
      <div className="space-y-4">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Recycling centers</h1>
            <p className="text-sm text-ink/65">Verify applications, approve changes and materials, moderate reviews.</p>
          </div>
          <div className="flex flex-wrap gap-1" role="group" aria-label="Section">
            {[
              ['centers', 'Centers'],
              ['reviews', `Reviews${counts.reports ? ` (${counts.reports})` : ''}`],
              ['statistics', 'Statistics'],
              ['create', '+ New center'],
            ].map(([k, label]) => (
              <button key={k} type="button" aria-pressed={view === k} onClick={() => setView(k)} className={`rounded-xl px-3.5 py-2 text-sm font-semibold ${view === k ? 'bg-forest text-white' : 'bg-white text-forest ring-1 ring-ink/10'}`}>
                {label}
              </button>
            ))}
          </div>
        </header>

        {view === 'create' && (
          <section className={`${panel} p-5`}>
            <h2 className="mb-3 font-serif text-2xl text-forest">New center (verified at once)</h2>
            <CenterForm
              submitLabel="Create center"
              onSubmit={async (fields, files) => {
                const c = await adminCreateCenter(fields, files)
                toast('Center created')
                setView('centers')
                setOpen(c.id)
                changed()
              }}
            />
          </section>
        )}
        {view === 'reviews' && <Moderation version={version} />}
        {view === 'statistics' && <StatisticsView load={loadStats} download={(range) => downloadAdminCenterStatistics(range)} version={version} />}

        {view === 'centers' && (
          <>
            <nav aria-label="Queues" className="-mx-1 overflow-x-auto">
              <ul className="flex min-w-max gap-1 px-1">
                {QUEUES.map(([k, label]) => (
                  <li key={k}>
                    <button type="button" aria-pressed={queue === k} onClick={() => (setQueue(k), setPage(1))} className={`rounded-xl px-3 py-1.5 text-xs font-semibold ${queue === k ? 'bg-forest text-white' : 'bg-white text-forest ring-1 ring-ink/10'}`}>
                      {label}
                      {counts[k] ? ` (${counts[k]})` : ''}
                    </button>
                  </li>
                ))}
              </ul>
            </nav>
            <label className="block max-w-sm text-xs font-semibold text-ink/70">
              Search
              <input type="search" value={search} onChange={(e) => (setSearch(e.target.value), setPage(1))} placeholder="Name, code, registration, area" className={`${inputClass()} mt-1`} />
            </label>
            <FormError message={error} />
            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
              <section aria-label="Centers" className="space-y-2">
                {!res && !error && [0, 1, 2].map((i) => <Loading key={i} h="h-20" />)}
                {res?.data?.length === 0 && <Empty title="Nothing here">No centers in this list.</Empty>}
                {res?.data?.map((c) => (
                  <button
                    key={c.id}
                    type="button"
                    onClick={() => setOpen(c.id)}
                    aria-current={open === c.id ? 'true' : undefined}
                    className={`${panel} block w-full p-4 text-left transition hover:ring-forest/30 ${open === c.id ? 'ring-2 ring-forest' : ''}`}
                  >
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="text-xs text-ink/50">{c.center_code}</p>
                        <p className="font-semibold text-forest">{c.name}</p>
                        <p className="truncate text-xs text-ink/60">{c.location_text}</p>
                      </div>
                      <VerificationBadge status={c.verification_status} />
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                      <OperatingBadge status={c.operating_status} />
                      {c.pending_changes && <span className="text-[#7A4A05]">▲ changes waiting</span>}
                      {c.license_warning && <span className="text-[#7A4A05]">▲ license</span>}
                      {c.capacity?.storage?.state === 'warning' && <span className="text-[#7A4A05]">▲ storage {c.capacity.storage.percent} %</span>}
                      {c.capacity?.storage?.state === 'full' && <span className="text-[#8A2414]">■ storage full</span>}
                      <RatingSummary rating={c.rating} compact />
                    </div>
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
              <div>{open ? <CenterDetail key={open} id={open} version={version} onClose={() => setOpen(null)} onChanged={changed} /> : <Empty title="Choose a center">Its details, approvals and records show here.</Empty>}</div>
            </div>
          </>
        )}
      </div>
    </DashboardShell>
  )
}
