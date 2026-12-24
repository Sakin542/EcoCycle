import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  addCenterSpecialHour,
  applyCenter,
  centerIncoming,
  centerRecords,
  centerReviews,
  centerStatistics,
  deleteCenterSpecialHour,
  downloadCenterStatistics,
  listWasteCategories,
  moveRecord,
  myCenters,
  receiveWaste,
  replyToReview,
  reportReview,
  saveCenterHours,
  saveCenterMaterials,
  setCenterStatus,
  updateMyCenter,
} from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import {
  CapacityBar,
  CenterForm,
  Empty,
  HoursEditor,
  Loading,
  MaterialsEditor,
  NextOpen,
  OPERATING_OPTIONS,
  OpenBadge,
  OperatingBadge,
  RECORD_STATUS,
  RECORD_STEPS,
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
import { hasPermission } from '../components/waste/catalogue'
import { useAuth } from '../auth'
import { useLiveVersion } from '../live'
import { ReviewItem } from './RecyclingCenterDetail'

const TABS = [
  ['overview', 'Overview'],
  ['details', 'Details'],
  ['hours', 'Hours'],
  ['materials', 'Materials'],
  ['status', 'Status'],
  ['incoming', 'Incoming waste'],
  ['records', 'Records'],
  ['statistics', 'Statistics'],
  ['reviews', 'Reviews'],
]

function Overview({ center, go }) {
  const pendingMaterials = center.materials?.filter((m) => m.approval_status === 'pending').length ?? 0
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <section className={`${panel} space-y-4 p-5`} aria-labelledby="cap-h">
        <h2 id="cap-h" className="font-serif text-xl text-forest">
          Capacity
        </h2>
        <CapacityBar title="Today’s use (received today)" part={center.capacity?.today} />
        <CapacityBar title="Storage (received, not yet processed)" part={center.capacity?.storage} />
        {center.capacity?.suggest_full && (
          <div className="rounded-xl bg-[#FDE8E4] px-3 py-2 text-sm text-[#8A2414]" role="alert">
            <span aria-hidden="true">■ </span>Storage is at 100 %. Set the status to “Full” so residents and staff know?{' '}
            <button type="button" className="font-semibold underline" onClick={() => go('status')}>
              Change status
            </button>
          </div>
        )}
      </section>
      <section className={`${panel} space-y-3 p-5`}>
        <h2 className="font-serif text-xl text-forest">Today</h2>
        <div className="flex flex-wrap items-center gap-2">
          <OperatingBadge status={center.operating_status} />
          {center.operating_status === 'open' && <OpenBadge open={center.open} />}
          <NextOpen open={center.open} />
        </div>
        <RatingSummary rating={center.rating} />
        <ul className="space-y-1 text-sm text-ink/75">
          {center.pending_changes && <li>▲ Detail changes wait for an admin ({Object.keys(center.pending_changes).join(', ').replaceAll('_', ' ')}).</li>}
          {pendingMaterials > 0 && <li>▲ {pendingMaterials} material(s) wait for admin approval.</li>}
          {!center.hours?.length && <li>▲ No opening hours yet: residents see “Hours not available”.</li>}
        </ul>
        <WeekTable week={center.week} special={center.special_hours} />
      </section>
    </div>
  )
}

function StatusTab({ center, onSaved }) {
  const toast = useToast()
  const [form, setForm] = useState({ operating_status: center.operating_status, status_note: center.status_note ?? '', reopens_on: center.reopens_on ?? '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await setCenterStatus(center.id, { ...form, status_note: form.status_note || null, reopens_on: form.operating_status === 'temporarily_closed' ? form.reopens_on || null : null })
      toast('Status updated')
      onSaved()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={save} className={`${panel} max-w-xl space-y-4 p-5`}>
      <FormError message={error} />
      <fieldset>
        <legend className="mb-2 font-serif text-xl text-forest">Operating status</legend>
        <div className="grid gap-2 sm:grid-cols-2">
          {OPERATING_OPTIONS.map((o) => (
            <label key={o.value} className={`flex cursor-pointer items-center gap-2 rounded-xl px-3 py-2.5 text-sm ring-1 ${form.operating_status === o.value ? 'bg-sage-50 ring-forest' : 'ring-ink/15'}`}>
              <input type="radio" name="op" value={o.value} checked={form.operating_status === o.value} onChange={() => setForm((f) => ({ ...f, operating_status: o.value }))} className="accent-forest" />
              <OperatingBadge status={o.value} />
            </label>
          ))}
        </div>
      </fieldset>
      <label className="block text-sm font-semibold text-ink">
        Note for residents (optional)
        <input value={form.status_note} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, status_note: e.target.value }))} className={`${inputClass()} mt-1`} placeholder="e.g. Closed for repairs" />
      </label>
      {form.operating_status === 'temporarily_closed' && (
        <label className="block text-sm font-semibold text-ink">
          Reopens on (optional)
          <input type="date" value={form.reopens_on} onChange={(e) => setForm((f) => ({ ...f, reopens_on: e.target.value }))} className={`${inputClass()} mt-1`} />
          <span className="mt-1 block text-xs font-normal text-ink/55">The center opens again by itself that morning.</span>
        </label>
      )}
      <button type="submit" disabled={busy} className="btn-primary px-5 py-2.5 text-sm">
        {busy ? 'Saving…' : 'Save status'}
      </button>
    </form>
  )
}

function SpecialDates({ center, onSaved }) {
  const [form, setForm] = useState({ date: '', is_closed: true, opens_at: '10:00', closes_at: '14:00', reason: '' })
  const [error, setError] = useState('')
  const add = async (e) => {
    e.preventDefault()
    setError('')
    try {
      await addCenterSpecialHour(center.id, { ...form, opens_at: form.is_closed ? null : form.opens_at, closes_at: form.is_closed ? null : form.closes_at, reason: form.reason || null })
      setForm((f) => ({ ...f, date: '', reason: '' }))
      onSaved()
    } catch (err) {
      setError(firstError(err))
    }
  }
  return (
    <section className={`${panel} space-y-3 p-5`} aria-labelledby="sp-h">
      <h2 id="sp-h" className="font-serif text-xl text-forest">
        Special dates
      </h2>
      <p className="text-sm text-ink/60">Holidays or short days. They replace the weekly hours on that date.</p>
      <ul className="divide-y divide-ink/10 text-sm">
        {center.special_hours?.length ? (
          center.special_hours.map((s) => (
            <li key={s.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
              <span>
                <span className="font-semibold">{fmtDate(s.date)}</span> · {s.is_closed ? 'Closed' : `${s.opens_at}–${s.closes_at}`}
                {s.reason ? ` · ${s.reason}` : ''}
              </span>
              <button type="button" className="text-xs font-semibold text-red-700 underline" onClick={() => deleteCenterSpecialHour(center.id, s.id).then(onSaved)}>
                Remove<span className="sr-only">{` ${s.date}`}</span>
              </button>
            </li>
          ))
        ) : (
          <li className="py-2 text-ink/55">None</li>
        )}
      </ul>
      <form onSubmit={add} className="grid gap-2 sm:grid-cols-5">
        <FormError message={error} />
        <label className="text-xs font-semibold text-ink/70">
          Date
          <input type="date" required value={form.date} onChange={(e) => setForm((f) => ({ ...f, date: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
        <label className="flex items-end gap-2 pb-3 text-sm font-semibold text-forest">
          <input type="checkbox" checked={form.is_closed} onChange={(e) => setForm((f) => ({ ...f, is_closed: e.target.checked }))} className="h-4 w-4 accent-forest" />
          Closed all day
        </label>
        {!form.is_closed && (
          <>
            <label className="text-xs font-semibold text-ink/70">
              Opens
              <input type="time" value={form.opens_at} onChange={(e) => setForm((f) => ({ ...f, opens_at: e.target.value }))} className={`${inputClass()} mt-1`} />
            </label>
            <label className="text-xs font-semibold text-ink/70">
              Closes
              <input type="time" value={form.closes_at} onChange={(e) => setForm((f) => ({ ...f, closes_at: e.target.value }))} className={`${inputClass()} mt-1`} />
            </label>
          </>
        )}
        <label className="text-xs font-semibold text-ink/70">
          Reason
          <input value={form.reason} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} className={`${inputClass()} mt-1`} placeholder="e.g. Eid holiday" />
        </label>
        <div className="flex items-end">
          <button type="submit" className="btn-outline w-full px-4 py-2.5 text-xs">
            Add date
          </button>
        </div>
      </form>
    </section>
  )
}

/** Receive a pickup (from Incoming) or a direct delivery; over capacity asks to confirm. */
function ReceiveForm({ center, pickup, onDone, onCancel }) {
  const toast = useToast()
  const [categories, setCategories] = useState([])
  const [form, setForm] = useState({ source: pickup ? 'collection' : 'direct', received_weight: pickup?.weight_kg ?? '', waste_category_id: pickup?.category?.id ?? '', supplier_note: '', notes: '' })
  const [error, setError] = useState('')
  const [confirm, setConfirm] = useState(null)
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    listWasteCategories({ per_page: 100 })
      .then(({ data }) => setCategories(data))
      .catch(() => {})
  }, [])
  const send = async (confirmed = false) => {
    setBusy(true)
    setError('')
    try {
      const fields = { ...form, collection_id: pickup?.collection_id ?? null, received_weight: form.received_weight || null, waste_category_id: form.waste_category_id || null, supplier_note: form.supplier_note || null, notes: form.notes || null, confirm: confirmed || undefined }
      const r = await receiveWaste(center.id, fields)
      setConfirm(null)
      toast(r.capacity?.suggest_full ? 'Received. Storage is now full: consider setting the status to “Full”.' : 'Waste received')
      onDone()
    } catch (err) {
      if (err.requiresConfirmation) setConfirm(err.details?.warnings ?? [err.message])
      else setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form
      onSubmit={(e) => (e.preventDefault(), send())}
      className={`${panel} space-y-3 p-4`}
      aria-label="Receive waste"
    >
      <h3 className="font-serif text-lg text-forest">{pickup ? `Receive pickup ${pickup.request_code}` : 'Receive a direct delivery'}</h3>
      <FormError message={error} />
      <div className="grid gap-3 sm:grid-cols-3">
        {!pickup && (
          <label className="text-xs font-semibold text-ink/70">
            Source
            <select value={form.source} onChange={(e) => setForm((f) => ({ ...f, source: e.target.value }))} className={`${selectClass()} mt-1`}>
              <option value="direct">Direct delivery</option>
              <option value="other">Other</option>
            </select>
          </label>
        )}
        <label className="text-xs font-semibold text-ink/70">
          Weight received (kg)
          <input type="number" min="0.01" step="0.01" required={!pickup} value={form.received_weight} onChange={(e) => setForm((f) => ({ ...f, received_weight: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
        <label className="text-xs font-semibold text-ink/70">
          Material
          <select value={form.waste_category_id} onChange={(e) => setForm((f) => ({ ...f, waste_category_id: e.target.value }))} className={`${selectClass()} mt-1`} required={!pickup}>
            <option value="">{pickup ? 'As booked' : 'Choose…'}</option>
            {categories.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        {!pickup && (
          <label className="text-xs font-semibold text-ink/70 sm:col-span-2">
            Who brought it (not public)
            <input value={form.supplier_note} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, supplier_note: e.target.value }))} className={`${inputClass()} mt-1`} placeholder="e.g. Karwan Bazar traders" />
          </label>
        )}
        <label className="text-xs font-semibold text-ink/70 sm:col-span-3">
          Notes
          <input value={form.notes} maxLength={1000} onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} className={`${inputClass()} mt-1`} />
        </label>
      </div>
      <div className="flex gap-2">
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-sm">
          {busy ? 'Saving…' : 'Receive'}
        </button>
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-sm">
          Cancel
        </button>
      </div>
      <ConfirmDialog open={!!confirm} title="Over capacity" confirmLabel="Receive anyway" busy={busy} onConfirm={() => send(true)} onCancel={() => setConfirm(null)}>
        <ul className="list-disc space-y-1 pl-5">
          {confirm?.map((w) => (
            <li key={w}>{w}</li>
          ))}
        </ul>
      </ConfirmDialog>
    </form>
  )
}

function Incoming({ center, version, onReceived }) {
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [picked, setPicked] = useState(null)
  const [direct, setDirect] = useState(false)
  useEffect(() => {
    centerIncoming(center.id)
      .then((r) => (setRows(r), setError('')))
      .catch((e) => setError(e.message))
  }, [center.id, version])
  const done = () => (setPicked(null), setDirect(false), onReceived())
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-ink/65">Pickups collected by EcoCycle and not received by any center yet. Each pickup can be received once.</p>
        {!direct && !picked && (
          <button type="button" onClick={() => setDirect(true)} className="btn-outline px-4 py-2 text-xs">
            + Direct delivery
          </button>
        )}
      </div>
      {(direct || picked) && <ReceiveForm center={center} pickup={picked} onDone={done} onCancel={() => (setPicked(null), setDirect(false))} />}
      <FormError message={error} />
      {!rows && !error && <Loading h="h-32" />}
      {rows?.length === 0 && <Empty title="Nothing incoming">Collected pickups appear here as soon as a collector finishes them.</Empty>}
      {rows?.length > 0 && (
        <div className={`${panel} overflow-x-auto`}>
          <table className="w-full min-w-[560px] text-sm">
            <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
              <tr>
                <th className="p-3">Pickup</th>
                <th className="p-3">Material</th>
                <th className="p-3">Weight</th>
                <th className="p-3">Collector</th>
                <th className="p-3">Collected</th>
                <th className="p-3">
                  <span className="sr-only">Action</span>
                </th>
              </tr>
            </thead>
            <tbody className="divide-y divide-ink/10">
              {rows.map((r) => (
                <tr key={r.collection_id}>
                  <td className="p-3 font-semibold">{r.request_code}</td>
                  <td className="p-3">{r.category?.name ?? '–'}</td>
                  <td className="p-3">{fmtKg(r.weight_kg)}</td>
                  <td className="p-3">{r.collector ?? '–'}</td>
                  <td className="p-3">{fmtDateTime(r.collected_at)}</td>
                  <td className="p-3 text-right">
                    <button type="button" onClick={() => (setDirect(false), setPicked(r))} className="btn-primary px-3 py-1.5 text-xs">
                      Receive<span className="sr-only">{` ${r.request_code}`}</span>
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

/** The steps a record has passed, as text: Received › Sorting › Processing › Completed. */
function Steps({ status }) {
  const at = RECORD_STEPS.indexOf(status)
  return (
    <ol className="flex flex-wrap items-center gap-1 text-[11px]" aria-label={`Status: ${RECORD_STATUS[status]?.label}`}>
      {(status === 'rejected' ? [...RECORD_STEPS.slice(0, 1), 'rejected'] : RECORD_STEPS).map((s, i) => {
        const done = status === 'rejected' ? true : i <= at
        return (
          <li key={s} className={`flex items-center gap-1 ${done ? 'font-semibold text-forest' : 'text-ink/40'}`} aria-current={s === status ? 'step' : undefined}>
            {i > 0 && <span aria-hidden="true">›</span>}
            <span aria-hidden="true">{done ? RECORD_STATUS[s].icon : '○'}</span>
            {RECORD_STATUS[s].label}
          </li>
        )
      })}
    </ol>
  )
}

function MoveForm({ center, record, next, onDone, onCancel }) {
  const [form, setForm] = useState({ recycled_weight: '', rejected_weight: next === 'rejected' ? record.received_weight : '', loss_note: '', note: '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const weights = next === 'completed' || next === 'rejected'
  const sum = (Number(form.recycled_weight) || 0) + (Number(form.rejected_weight) || 0)
  const send = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await moveRecord(center.id, record.id, {
        status: next,
        ...(weights ? { recycled_weight: form.recycled_weight === '' ? null : form.recycled_weight, rejected_weight: form.rejected_weight === '' ? null : form.rejected_weight, loss_note: form.loss_note || null } : {}),
        note: form.note || null,
      })
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={send} className="mt-3 space-y-2 rounded-xl bg-white p-3 ring-1 ring-ink/10">
      <p className="text-sm font-semibold text-forest">Move to “{RECORD_STATUS[next].label}”</p>
      <FormError message={error} />
      {weights && (
        <div className="grid gap-2 sm:grid-cols-3">
          <label className="text-xs font-semibold text-ink/70">
            Recycled kg
            <input type="number" min="0" step="0.01" required={next === 'completed'} value={form.recycled_weight} onChange={(e) => setForm((f) => ({ ...f, recycled_weight: e.target.value }))} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Rejected kg
            <input type="number" min="0" step="0.01" required={next === 'completed'} value={form.rejected_weight} onChange={(e) => setForm((f) => ({ ...f, rejected_weight: e.target.value }))} className={`${inputClass()} mt-1`} />
          </label>
          <p className={`self-end pb-2 text-xs ${sum > record.received_weight ? 'font-semibold text-red-700' : 'text-ink/60'}`} aria-live="polite">
            {fmtKg(sum)} of {fmtKg(record.received_weight)} received
          </p>
          {sum < record.received_weight && next === 'completed' && (
            <label className="text-xs font-semibold text-ink/70 sm:col-span-3">
              Loss note (needed when less than received)
              <input value={form.loss_note} maxLength={255} onChange={(e) => setForm((f) => ({ ...f, loss_note: e.target.value }))} className={`${inputClass()} mt-1`} placeholder="e.g. Moisture lost while drying" />
            </label>
          )}
        </div>
      )}
      <label className="block text-xs font-semibold text-ink/70">
        Note (optional)
        <input value={form.note} maxLength={500} onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))} className={`${inputClass()} mt-1`} />
      </label>
      <div className="flex gap-2">
        <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-xs">
          {busy ? 'Saving…' : 'Save'}
        </button>
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
      </div>
    </form>
  )
}

function Records({ center, version, canMove, onChanged }) {
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [moving, setMoving] = useState(null) // { id, next }
  const [open, setOpen] = useState(null)
  useEffect(() => {
    centerRecords(center.id, { status, page, per_page: 15 })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [center.id, status, page, version])
  const last = res?.meta?.pagination?.last_page ?? 1
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <label className="text-xs font-semibold text-ink/70">
          Status{' '}
          <select value={status} onChange={(e) => (setStatus(e.target.value), setPage(1))} className={`${selectClass()} ml-1 inline-block w-40 py-1.5`}>
            <option value="">All</option>
            {Object.entries(RECORD_STATUS).map(([v, s]) => (
              <option key={v} value={v}>
                {s.label}
              </option>
            ))}
          </select>
        </label>
        <span className="text-xs text-ink/55">Records are never deleted. After completion only an admin can correct one.</span>
      </div>
      <FormError message={error} />
      {!res && !error && <Loading h="h-40" />}
      {res?.data?.length === 0 && <Empty title="No records yet">Receive a pickup under Incoming waste, or a direct delivery.</Empty>}
      <ul className="space-y-2">
        {res?.data?.map((r) => (
          <li key={r.id} className={`${panel} p-4`}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p className="text-sm font-semibold text-forest">
                  #{r.id} · {r.category?.name ?? 'Material'} · {fmtKg(r.received_weight)}
                </p>
                <p className="text-xs text-ink/60">
                  {r.collection?.request_code ? `Pickup ${r.collection.request_code}` : r.source_label}
                  {r.supplier_note ? ` · ${r.supplier_note}` : ''} · received {fmtDateTime(r.received_at)}
                </p>
              </div>
              <RecordBadge status={r.status} />
            </div>
            <div className="mt-2">
              <Steps status={r.status} />
            </div>
            {r.final && (
              <p className="mt-1 text-xs text-ink/65">
                Recycled {fmtKg(r.recycled_weight)} · rejected {fmtKg(r.rejected_weight)}
                {r.recovery_rate != null ? ` · ${r.recovery_rate} % recovered` : ''}
                {r.loss_note ? ` · loss: ${r.loss_note}` : ''}
                {r.corrected_at ? ` · corrected (${r.correction_reason})` : ''}
              </p>
            )}
            <div className="mt-2 flex flex-wrap gap-2">
              {canMove &&
                r.next_steps.map((n) => (
                  <button key={n} type="button" onClick={() => setMoving({ id: r.id, next: n })} className={n === 'rejected' ? 'btn-outline px-3 py-1.5 text-xs' : 'btn-primary px-3 py-1.5 text-xs'}>
                    {n === 'rejected' ? 'Reject' : `→ ${RECORD_STATUS[n].label}`}
                    <span className="sr-only">{` record ${r.id}`}</span>
                  </button>
                ))}
              <button type="button" onClick={() => setOpen(open === r.id ? null : r.id)} className="text-xs font-semibold text-forest underline" aria-expanded={open === r.id}>
                History
              </button>
            </div>
            {moving?.id === r.id && <MoveForm center={center} record={r} next={moving.next} onCancel={() => setMoving(null)} onDone={() => (setMoving(null), onChanged())} />}
            {open === r.id && (
              <ol className="mt-2 space-y-1 border-l-2 border-forest/20 pl-3 text-xs text-ink/70">
                {r.history?.map((h, i) => (
                  <li key={i}>
                    {fmtDateTime(h.at)} · {h.old_status ? `${RECORD_STATUS[h.old_status]?.label ?? h.old_status} → ` : ''}
                    <span className="font-semibold">{RECORD_STATUS[h.new_status]?.label ?? h.new_status}</span>
                    {h.by ? ` · ${h.by}` : ''}
                    {h.note ? ` · ${h.note}` : ''}
                  </li>
                ))}
              </ol>
            )}
          </li>
        ))}
      </ul>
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
    </div>
  )
}

export function StatisticsView({ load, download, version }) {
  const [range, setRange] = useState({ from: '', to: '' })
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    load(range)
      .then((s) => (setStats(s), setError('')))
      .catch((e) => setError(e.message))
  }, [load, range, version])
  const t = stats?.totals
  const tiles = t
    ? [
        ['Received', fmtKg(t.received_kg)],
        ['Recycled', fmtKg(t.recycled_kg)],
        ['Rejected', fmtKg(t.rejected_kg)],
        ['Waiting', fmtKg(t.waiting_kg)],
        ['Recovery rate', t.recovery_rate == null ? '–' : `${t.recovery_rate} %`],
        ['Records', t.records],
      ]
    : []
  const table = (title, rows, key) => (
    <section className={`${panel} overflow-x-auto p-4`}>
      <h3 className="mb-2 font-serif text-lg text-forest">{title}</h3>
      {rows.length === 0 ? (
        <p className="text-sm text-ink/55">No records in this period.</p>
      ) : (
        <table className="w-full min-w-[480px] text-sm">
          <thead className="text-left text-xs uppercase tracking-wide text-ink/50">
            <tr>
              <th className="py-2">{key === 'month' ? 'Month' : 'Material'}</th>
              <th className="py-2 text-right">Received</th>
              <th className="py-2 text-right">Recycled</th>
              <th className="py-2 text-right">Rejected</th>
              <th className="py-2 text-right">Recovery</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-ink/10">
            {rows.map((r) => (
              <tr key={r[key]}>
                <td className="py-2 font-medium">{r[key]}</td>
                <td className="py-2 text-right tabular-nums">{fmtKg(r.received_kg)}</td>
                <td className="py-2 text-right tabular-nums">{fmtKg(r.recycled_kg)}</td>
                <td className="py-2 text-right tabular-nums">{fmtKg(r.rejected_kg)}</td>
                <td className="py-2 text-right tabular-nums">{r.recovery_rate == null ? '–' : `${r.recovery_rate} %`}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  )
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        {['from', 'to'].map((k) => (
          <label key={k} className="text-xs font-semibold text-ink/70">
            {k === 'from' ? 'From' : 'To'}
            <input type="date" value={range[k]} onChange={(e) => setRange((r) => ({ ...r, [k]: e.target.value }))} className={`${inputClass()} mt-1`} />
          </label>
        ))}
        <button
          type="button"
          disabled={busy}
          onClick={() => (setBusy(true), download(range).catch((e) => setError(e.message)).finally(() => setBusy(false)))}
          className="btn-outline px-4 py-2.5 text-xs"
        >
          {busy ? 'Preparing…' : '⇩ Download CSV'}
        </button>
      </div>
      <FormError message={error} />
      {!stats && !error ? (
        <Loading h="h-32" />
      ) : (
        stats && (
          <>
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
              {tiles.map(([label, value]) => (
                <div key={label} className={`${panel} p-4`}>
                  <dt className="text-xs font-semibold uppercase tracking-wide text-ink/50">{label}</dt>
                  <dd className="mt-1 font-serif text-2xl text-forest tabular-nums">{value}</dd>
                </div>
              ))}
            </dl>
            <p className="text-xs text-ink/55">Recovery rate = recycled ÷ received, for completed and rejected records.</p>
            <div className="grid gap-4 xl:grid-cols-2">
              {table('By material', stats.by_material, 'material')}
              {table('By month', stats.by_month, 'month')}
            </div>
          </>
        )
      )}
    </div>
  )
}

function Reviews({ center, version }) {
  const toast = useToast()
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [bump, setBump] = useState(0)
  const [reply, setReply] = useState({})
  const [report, setReport] = useState(null)
  const [reason, setReason] = useState('')
  useEffect(() => {
    centerReviews(center.id)
      .then(({ data }) => (setRows(data), setError('')))
      .catch((e) => setError(e.message))
  }, [center.id, version, bump])
  const sendReply = async (id) => {
    try {
      await replyToReview(center.id, id, reply[id])
      toast('Reply posted')
      setReply((r) => ({ ...r, [id]: undefined }))
      setBump((b) => b + 1)
    } catch (err) {
      toast(firstError(err))
    }
  }
  const sendReport = async () => {
    try {
      await reportReview(center.id, report, reason)
      toast('Reported to the admins')
      setReport(null)
      setReason('')
      setBump((b) => b + 1)
    } catch (err) {
      toast(firstError(err))
    }
  }
  return (
    <section className={`${panel} p-5`}>
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 className="font-serif text-xl text-forest">Reviews</h2>
        <RatingSummary rating={center.rating} />
      </div>
      <p className="text-xs text-ink/55">You can reply once to each review and report one to the admins. Only an admin can hide a review.</p>
      <FormError message={error} />
      {!rows && !error && <Loading h="h-24" />}
      {rows?.length === 0 && <p className="mt-3 text-sm text-ink/60">No reviews yet</p>}
      <ul className="divide-y divide-ink/10">
        {rows?.map((r) => (
          <ReviewItem key={r.id} r={r}>
            {r.status === 'hidden' && <p className="mt-1 text-xs text-[#8A2414]">✕ Hidden by an admin{r.hidden_reason ? `: ${r.hidden_reason}` : ''}</p>}
            {r.reports?.length > 0 && <p className="mt-1 text-xs text-[#7A4A05]">▲ Reported ({r.reports.map((x) => x.status).join(', ')})</p>}
            <div className="mt-2 flex flex-wrap gap-3 text-xs font-semibold">
              {!r.reply && reply[r.id] === undefined && (
                <button type="button" className="text-forest underline" onClick={() => setReply((x) => ({ ...x, [r.id]: '' }))}>
                  Reply
                </button>
              )}
              {!r.reports?.length && (
                <button type="button" className="text-[#8A2414] underline" onClick={() => setReport(r.id)}>
                  Report
                </button>
              )}
            </div>
            {reply[r.id] !== undefined && (
              <div className="mt-2 space-y-2">
                <label className="sr-only" htmlFor={`reply-${r.id}`}>
                  Reply to {r.author}
                </label>
                <textarea id={`reply-${r.id}`} rows={2} maxLength={1000} value={reply[r.id]} onChange={(e) => setReply((x) => ({ ...x, [r.id]: e.target.value }))} className={inputClass()} />
                <div className="flex gap-2">
                  <button type="button" className="btn-primary px-3 py-1.5 text-xs" disabled={!reply[r.id]?.trim()} onClick={() => sendReply(r.id)}>
                    Post reply
                  </button>
                  <button type="button" className="btn-outline px-3 py-1.5 text-xs" onClick={() => setReply((x) => ({ ...x, [r.id]: undefined }))}>
                    Cancel
                  </button>
                </div>
              </div>
            )}
          </ReviewItem>
        ))}
      </ul>
      <ConfirmDialog open={!!report} title="Report this review" confirmLabel="Report" onConfirm={sendReport} onCancel={() => setReport(null)}>
        <label className="block text-sm font-semibold">
          Why? (the admins see this)
          <input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} className={`${inputClass()} mt-1`} />
        </label>
      </ConfirmDialog>
    </section>
  )
}

/**
 * STEP 17: the Recycling Center Manager's workspace. No center yet: apply (an admin verifies it).
 * Live: changes to the manager's centers (by an admin, another tab, a review) arrive on their
 * own channel and refresh the page.
 */
export default function ManageRecyclingCenter() {
  const { user } = useAuth()
  const toast = useToast()
  const live = useLiveVersion(['recycling-centers'])
  const [centers, setCenters] = useState(null)
  const [error, setError] = useState('')
  const [chosen, setChosen] = useState(null)
  const [tab, setTab] = useState('overview')
  const [bump, setBump] = useState(0)
  const [applying, setApplying] = useState(false)
  const refresh = useCallback(() => setBump((b) => b + 1), [])
  const version = live + bump

  useEffect(() => {
    myCenters()
      .then((rows) => (setCenters(rows), setError('')))
      .catch((e) => setError(e.message))
  }, [version])
  const center = useMemo(() => centers?.find((c) => c.id === chosen) ?? centers?.find((c) => c.verification_status === 'verified') ?? centers?.[0] ?? null, [centers, chosen])
  const verified = center?.verification_status === 'verified'
  const tabs = verified ? TABS : TABS.filter(([k]) => ['overview', 'details'].includes(k))
  const can = (p) => hasPermission(user, p)
  const loadStats = useCallback((range) => centerStatistics(center?.id, range), [center?.id])
  const download = useCallback((range) => downloadCenterStatistics(center?.id, range), [center?.id])

  const applyForm = (
    <section className={`${panel} p-5`}>
      <h2 className="font-serif text-2xl text-forest">Register a recycling center</h2>
      <p className="mb-4 text-sm text-ink/65">An admin checks every new center. Residents see it only after it is verified.</p>
      <CenterForm
        submitLabel="Send application"
        onSubmit={async (fields, files) => {
          await applyCenter(fields, files)
          toast('Application sent')
          setApplying(false)
          refresh()
        }}
      />
    </section>
  )

  return (
    <DashboardShell active="My Recycling Center">
      <div className="space-y-4">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">{center ? center.name : 'My recycling center'}</h1>
            {center && (
              <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-ink/60">
                <span>{center.center_code}</span>
                <VerificationBadge status={center.verification_status} />
                {verified && <OperatingBadge status={center.operating_status} />}
              </div>
            )}
          </div>
          <div className="flex flex-wrap gap-2">
            {centers?.length > 1 && (
              <label className="text-xs font-semibold text-ink/70">
                Center{' '}
                <select value={center?.id ?? ''} onChange={(e) => (setChosen(Number(e.target.value)), setTab('overview'))} className={`${selectClass()} ml-1 inline-block w-56 py-1.5`}>
                  {centers.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </label>
            )}
            {centers?.length > 0 && !applying && (
              <button type="button" className="btn-outline px-4 py-2 text-xs" onClick={() => setApplying(true)}>
                + Register another center
              </button>
            )}
          </div>
        </header>

        <FormError message={error} />
        {!centers && !error && <Loading h="h-64" />}
        {(centers?.length === 0 || applying) && applyForm}

        {center && !applying && (
          <>
            {center.verification_status === 'pending' && (
              <p className="rounded-xl bg-[#FDF3E1] px-4 py-3 text-sm text-[#7A4A05]" role="status">
                … Waiting for an admin to verify this center. Residents cannot see it yet.
              </p>
            )}
            {center.verification_status === 'rejected' && (
              <p className="rounded-xl bg-[#FDE8E4] px-4 py-3 text-sm text-[#8A2414]" role="status">
                ✕ Not approved: {center.rejection_reason}. Fix the details below and save to send it again.
              </p>
            )}
            <nav aria-label="Center sections" className="-mx-1 overflow-x-auto">
              <ul className="flex min-w-max gap-1 px-1" role="tablist">
                {tabs.map(([k, label]) => (
                  <li key={k}>
                    <button type="button" role="tab" aria-selected={tab === k} onClick={() => setTab(k)} className={`rounded-xl px-3.5 py-2 text-sm font-semibold transition ${tab === k ? 'bg-forest text-white' : 'bg-white text-forest ring-1 ring-ink/10 hover:bg-sage-50'}`}>
                      {label}
                    </button>
                  </li>
                ))}
              </ul>
            </nav>

            <div role="tabpanel">
              {tab === 'overview' && <Overview center={center} go={setTab} />}
              {tab === 'details' && (
                <section className={`${panel} p-5`}>
                  <CenterForm
                    key={`${center.id}-${center.pending_changes_at}-${center.verification_status}`}
                    center={center}
                    needsApproval={verified}
                    onSubmit={async (fields, files) => {
                      const r = await updateMyCenter(center.id, fields, files)
                      toast(r.pending_changes ? 'Saved. Some changes wait for an admin.' : 'Center updated')
                      refresh()
                    }}
                  />
                  {center.pending_changes && (
                    <div className="mt-4 rounded-xl bg-[#FDF3E1] p-3 text-sm text-[#7A4A05]">
                      <p className="font-semibold">Waiting for an admin since {fmtDateTime(center.pending_changes_at)}:</p>
                      <ul className="mt-1 list-disc pl-5">
                        {Object.entries(center.pending_changes).map(([k, v]) => (
                          <li key={k}>
                            {k.replaceAll('_', ' ')}: {String(v ?? '–')}
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}
                </section>
              )}
              {tab === 'hours' && (
                <div className="space-y-4">
                  <section className={`${panel} p-5`}>
                    <h2 className="mb-1 font-serif text-xl text-forest">Weekly hours</h2>
                    <p className="mb-2 text-sm text-ink/60">Bangladesh time. Add several periods for a break; a closing time earlier than the opening time runs past midnight.</p>
                    <HoursEditor
                      hours={center.hours}
                      onSave={async (periods) => {
                        await saveCenterHours(center.id, periods)
                        refresh()
                      }}
                    />
                  </section>
                  <SpecialDates center={center} onSaved={refresh} />
                </div>
              )}
              {tab === 'materials' && (
                <section className={`${panel} p-5`}>
                  <h2 className="mb-1 font-serif text-xl text-forest">Accepted materials</h2>
                  <p className="mb-3 text-sm text-ink/60">A whole category accepts all its items. Hazardous, e-waste and medical waste wait for an admin.</p>
                  <MaterialsEditor
                    materials={center.materials}
                    onSave={async (rows) => {
                      await saveCenterMaterials(center.id, rows)
                      toast('Materials saved')
                      refresh()
                    }}
                  />
                </section>
              )}
              {tab === 'status' && <StatusTab key={center.operating_status} center={center} onSaved={refresh} />}
              {tab === 'incoming' && (can('incoming-waste.view') ? <Incoming center={center} version={version} onReceived={refresh} /> : <Empty title="No access">You cannot view incoming waste.</Empty>)}
              {tab === 'records' && <Records center={center} version={version} canMove={can('processing.update-status')} onChanged={refresh} />}
              {tab === 'statistics' && <StatisticsView load={loadStats} download={download} version={version} />}
              {tab === 'reviews' && <Reviews center={center} version={version} />}
            </div>
            {verified && (
              <p className="text-xs text-ink/55">
                Residents see this center at{' '}
                <Link to={`/recycling-centers/${center.id}`} className="font-semibold text-forest underline">
                  its public page
                </Link>
                .
              </p>
            )}
          </>
        )}
      </div>
    </DashboardShell>
  )
}
