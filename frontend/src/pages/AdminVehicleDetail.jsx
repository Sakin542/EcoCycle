import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import {
  adminAddFuelLog,
  adminAddMaintenance,
  adminAddUsageLog,
  adminAddVehicleDocument,
  adminArchiveVehicle,
  adminArchiveVehicleDocument,
  adminAssignVehicle,
  adminCancelMaintenance,
  adminCompleteMaintenance,
  adminEndUsageLog,
  adminReleaseVehicle,
  adminRenewVehicleDocument,
  adminRestoreVehicle,
  adminRetireVehicle,
  adminStartMaintenance,
  adminVehicle,
  adminVehicleAssignments,
  adminVehicleCollectorOptions,
  adminVehicleCostReport,
  adminVehicleDocumentLink,
  adminVehicleDocuments,
  adminVehicleFuelLogs,
  adminVehicleMaintenance,
  adminVehicleStatus,
  adminVehicleUsageLogs,
  adminVoidFuelLog,
  adminVoidUsageLog,
  isDemoMode,
} from '../api'
import { useAuth } from '../auth'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { errorText } from '../components/collection/collectionKit'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import {
  ConfirmBox,
  DocBadge,
  DOCUMENT_TYPES,
  fmtDate,
  km,
  label,
  MAINTENANCE_TYPES,
  money,
  nextServiceText,
  nowLocal,
  PURPOSES,
  StatusPill,
  toIso,
  useVehicleLive,
  VEHICLE_TYPES,
} from '../components/vehicles/vehicleKit'
import { hasPermission } from '../components/waste/catalogue'
import { VehicleForm } from './AdminVehicles'

const TABS = [
  ['overview', 'Overview'],
  ['assignment', 'Assignment'],
  ['documents', 'Documents'],
  ['maintenance', 'Maintenance'],
  ['logs', 'Fuel & trips'],
  ['costs', 'Costs'],
]

/** Runs an action, shows success or the error, and asks for confirmation on a 409 "please confirm". */
function useAction(onDone) {
  const toast = useToast()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [confirm, setConfirm] = useState(null) // { message, details, retry }
  const run = async (fn, message, retry) => {
    setBusy(true)
    setError('')
    try {
      const out = await fn()
      if (message) toast(message)
      setConfirm(null)
      onDone?.(out)
      return out
    } catch (err) {
      if (err.requiresConfirmation && retry) setConfirm({ message: err.message, details: err.details, retry })
      else setError(errorText(err))
      return null
    } finally {
      setBusy(false)
    }
  }
  return { busy, error, setError, confirm, setConfirm, run }
}

const Section = ({ title, children, action }) => (
  <section className={`${panel} space-y-3 p-4 sm:p-5`}>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h2 className="font-serif text-xl text-forest">{title}</h2>
      {action}
    </div>
    {children}
  </section>
)

// ------------------------------------------------------------------ overview

function Overview({ v, canManage, onChanged }) {
  const [editing, setEditing] = useState(false)
  const [dialog, setDialog] = useState(null) // 'retire' | 'archive' | 'restore'
  const [reason, setReason] = useState('')
  const act = useAction(() => (setDialog(null), onChanged()))

  if (editing) return <VehicleForm vehicle={v} onCancel={() => setEditing(false)} onDone={() => (setEditing(false), onChanged())} />
  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
      <Section
        title="Details"
        action={
          canManage &&
          !v.archived && (
            <button type="button" onClick={() => setEditing(true)} className="btn-outline px-4 py-1.5 text-xs">
              Edit
            </button>
          )
        }
      >
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-[180px_minmax(0,1fr)]">
          {v.photo_url ? (
            <img src={v.photo_url} alt={`${v.vehicle_code}`} className="h-36 w-full rounded-xl object-cover ring-1 ring-ink/10" />
          ) : (
            <div className="grid h-36 place-items-center rounded-xl bg-sage-50 text-xs text-ink/50 ring-1 ring-ink/10">No photo</div>
          )}
          <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-3">
            {[
              ['Type', label(VEHICLE_TYPES, v.vehicle_type)],
              ['Energy', v.energy_label ?? '—'],
              ['Capacity', `${v.capacity_kg} kg${v.volume_capacity_m3 ? ` · ${v.volume_capacity_m3} m³` : ''}`],
              ['Odometer', km(v.odometer_km)],
              ['Brand / model', [v.brand, v.model].filter(Boolean).join(' ') || '—'],
              ['Year', v.manufacture_year ?? '—'],
              ['Colour', v.colour ?? '—'],
              ['Chassis', v.chassis_number ?? '—'],
              ['Bought', fmtDate(v.purchase_date)],
            ].map(([k, val]) => (
              <div key={k} className="min-w-0">
                <dt className="text-xs text-ink/55">{k}</dt>
                <dd className="truncate font-medium text-ink">{val}</dd>
              </div>
            ))}
          </dl>
        </div>
        {v.notes && <p className="rounded-xl bg-white/70 p-3 text-sm text-ink/75 ring-1 ring-ink/[0.06]">{v.notes}</p>}
        {v.retired_at && (
          <p className="rounded-xl bg-ink/[0.05] p-3 text-sm text-ink/70">
            Retired {fmtDate(v.retired_at)}: {v.retired_reason}
          </p>
        )}
        {canManage && (
          <div className="flex flex-wrap gap-2 border-t border-ink/10 pt-3">
            {!v.archived && ['available', 'in_service'].includes(v.status) && (
              <button type="button" disabled={act.busy} onClick={() => act.run(() => adminVehicleStatus(v.id, v.status === 'available' ? 'in_service' : 'available'), 'Status updated')} className="btn-outline px-4 py-1.5 text-xs">
                Mark {v.status === 'available' ? 'in service' : 'available'}
              </button>
            )}
            {!v.archived && v.status !== 'retired' && (
              <button type="button" onClick={() => setDialog('retire')} className="rounded-full px-4 py-1.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                Retire
              </button>
            )}
            {!v.archived ? (
              <button type="button" onClick={() => setDialog('archive')} className="rounded-full px-4 py-1.5 text-xs font-semibold text-ink/70 ring-1 ring-ink/15 hover:bg-ink/5">
                Archive
              </button>
            ) : (
              <button type="button" onClick={() => setDialog('restore')} className="btn-outline px-4 py-1.5 text-xs">
                Restore
              </button>
            )}
          </div>
        )}
        <FormError message={act.error} />
      </Section>

      <div className={`space-y-5 ${fillColumn}`}>
        <Section title="Papers">
          {v.documents?.items?.length ? (
            <ul className="space-y-2">
              {v.documents.items.map((d) => (
                <li key={d.type} className="flex items-center justify-between gap-2 text-sm">
                  <span className="min-w-0">
                    <span className="block truncate text-ink/85">{d.label}</span>
                    <span className="text-[11px] text-ink/55">{d.expires_on ? `Expires ${fmtDate(d.expires_on)}` : d.document_id ? 'Does not expire' : 'Not on file'}</span>
                  </span>
                  <DocBadge state={d.state} />
                </li>
              ))}
            </ul>
          ) : (
            <p className="text-sm text-ink/60">No papers on file.</p>
          )}
          {v.documents?.blocking && <p className="rounded-lg bg-red-50 p-2.5 text-xs text-red-800">Expired papers block new jobs for this vehicle until they are renewed.</p>}
        </Section>
        <Section title="Next service">
          <p className="text-sm text-ink/80">{nextServiceText(v.next_service)}</p>
          {['due_soon', 'overdue'].includes(v.next_service?.state) && (
            <p className={`rounded-lg p-2.5 text-xs ${v.next_service.state === 'overdue' ? 'bg-red-50 text-red-800' : 'bg-[#FCEFD9] text-[#6E3B08]'}`}>{v.next_service.state === 'overdue' ? '✕ Service overdue' : '! Service due soon'}</p>
          )}
        </Section>
        <Section title="Active jobs">
          {v.active_work?.length ? (
            <ul className="space-y-1 text-sm">
              {v.active_work.map((w) => (
                <li key={`${w.type}${w.id}`} className="flex justify-between gap-2">
                  <span className="truncate">{w.label}</span>
                  <span className="shrink-0 text-xs text-ink/55">{fmtDate(w.date)}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="text-sm text-ink/60">No pickups or cleanups use this vehicle.</p>
          )}
        </Section>
      </div>

      {dialog === 'retire' && (
        <ConfirmBox title={`Retire ${v.vehicle_code}?`} danger busy={act.busy} confirmLabel="Retire" onCancel={() => setDialog(null)} onConfirm={() => act.run(() => adminRetireVehicle(v.id, reason), `${v.vehicle_code} retired`)}>
          <p>A retired vehicle cannot be assigned or used again. Its history stays. Vehicles with active pickups or cleanups cannot be retired.</p>
          <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Reason (at least 5 characters)" aria-label="Reason" className={inputClass()} />
          <FormError message={act.error} />
        </ConfirmBox>
      )}
      {dialog === 'archive' && (
        <ConfirmBox title={`Archive ${v.vehicle_code}?`} busy={act.busy} confirmLabel="Archive" onCancel={() => setDialog(null)} onConfirm={() => act.run(() => adminArchiveVehicle(v.id), `${v.vehicle_code} archived`)}>
          <p>The vehicle is hidden from lists and forms. Its code and plate stay reserved, and you can restore it later.</p>
          <FormError message={act.error} />
        </ConfirmBox>
      )}
      {dialog === 'restore' && (
        <ConfirmBox title={`Restore ${v.vehicle_code}?`} busy={act.busy} confirmLabel="Restore" onCancel={() => setDialog(null)} onConfirm={() => act.run(() => adminRestoreVehicle(v.id), `${v.vehicle_code} restored`)}>
          <p>The vehicle comes back as available.</p>
        </ConfirmBox>
      )}
    </div>
  )
}

// ---------------------------------------------------------------- assignment

function Assignment({ v, canManage, tick, onChanged }) {
  const [history, setHistory] = useState(null)
  const [options, setOptions] = useState([])
  const [collector, setCollector] = useState('')
  const [notes, setNotes] = useState('')
  const [releasing, setReleasing] = useState(false)
  const act = useAction(() => (setReleasing(false), setNotes(''), onChanged()))

  useEffect(() => {
    adminVehicleAssignments(v.id).then(setHistory).catch(() => setHistory([]))
    if (canManage) adminVehicleCollectorOptions().then(setOptions).catch(() => {})
  }, [v.id, tick, canManage])

  const assign = (confirm = false) => act.run(() => adminAssignVehicle(v.id, Number(collector), notes, confirm), `${v.vehicle_code} assigned`, () => assign(true))

  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
      <Section title="Current driver">
        {v.current_collector ? (
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm">
              <span className="font-semibold">{v.current_collector.name}</span> <span className="text-ink/55">{v.current_collector.employee_code}</span>
              <span className="block text-xs text-ink/55">Since {fmtDate(v.current_collector.since, true)}</span>
            </p>
            {canManage && (
              <button type="button" onClick={() => setReleasing(true)} className="rounded-full px-4 py-1.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                Release
              </button>
            )}
          </div>
        ) : (
          <p className="text-sm text-ink/60">Nobody has this vehicle.</p>
        )}
        {canManage && !v.archived && v.status !== 'retired' && (
          <div className="space-y-2 border-t border-ink/10 pt-3">
            <label className="block text-xs font-semibold text-ink/70">
              {v.current_collector ? 'Hand over to' : 'Assign to'}
              <select value={collector} onChange={(e) => setCollector(e.target.value)} className={`${inputClass()} mt-1`}>
                <option value="">Choose a verified collector…</option>
                {options.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name} · {c.employee_code}
                    {c.current_vehicle ? ` (drives ${c.current_vehicle})` : ''}
                  </option>
                ))}
              </select>
            </label>
            <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={255} placeholder="Note (optional)" aria-label="Assignment note" className={inputClass()} />
            <button type="button" disabled={!collector || act.busy} onClick={() => assign(false)} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
              {act.busy ? 'Saving…' : 'Assign'}
            </button>
          </div>
        )}
        <FormError message={act.error} />
      </Section>

      <Section title="History">
        {!history ? (
          <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
        ) : history.length === 0 ? (
          <p className="text-sm text-ink/60">Never assigned.</p>
        ) : (
          <ol className="space-y-2 text-sm">
            {history.map((h) => (
              <li key={h.id} className="rounded-xl bg-white/70 p-3 ring-1 ring-ink/[0.06]">
                <p className="font-medium">
                  {h.collector.name} {h.current && <span className="ml-1 rounded-full bg-[#E3EED8] px-2 py-0.5 text-[10px] font-semibold text-[#2F6B2A]">Current</span>}
                </p>
                <p className="text-xs text-ink/55">
                  {fmtDate(h.assigned_at, true)} → {h.released_at ? fmtDate(h.released_at, true) : 'now'}
                </p>
                {h.notes && <p className="mt-1 text-xs text-ink/65">{h.notes}</p>}
              </li>
            ))}
          </ol>
        )}
      </Section>

      {releasing && (
        <ConfirmBox title={`Release ${v.vehicle_code}?`} danger busy={act.busy} confirmLabel="Release" onCancel={() => setReleasing(false)} onConfirm={() => act.run(() => adminReleaseVehicle(v.id, notes), `${v.vehicle_code} released`)}>
          <p>{v.current_collector?.name} will no longer have this vehicle. Pickups already planned keep it until you change them.</p>
          <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={200} placeholder="Note (optional)" aria-label="Release note" className={inputClass()} />
        </ConfirmBox>
      )}
      {act.confirm && (
        <ConfirmBox title="Replace the current driver?" busy={act.busy} confirmLabel="Yes, replace" onCancel={() => act.setConfirm(null)} onConfirm={act.confirm.retry}>
          <p>{act.confirm.message}</p>
        </ConfirmBox>
      )}
    </div>
  )
}

// ----------------------------------------------------------------- documents

function DocForm({ v, renew, onDone, onCancel }) {
  const [form, setForm] = useState({ type: renew?.type ?? 'insurance', document_number: '', issuer: renew?.issuer ?? '', starts_on: '', expires_on: '', cost: '' })
  const [file, setFile] = useState(null)
  const [errors, setErrors] = useState({})
  const act = useAction(onDone)
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        const fields = Object.fromEntries(Object.entries(form).map(([k, val]) => [k, val === '' ? null : val]))
        if (renew) delete fields.type
        act.run(() => (renew ? adminRenewVehicleDocument(v.id, renew.id, fields, file) : adminAddVehicleDocument(v.id, fields, file)).catch((err) => (setErrors(err.fields || {}), Promise.reject(err))), renew ? 'Document renewed' : 'Document added')
      }}
      className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10"
    >
      <p className="text-sm font-semibold text-forest">{renew ? `Renew ${renew.type_label}` : 'Add a document'}</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        {!renew && (
          <Field label="Type" id="d-type" error={errors.type}>
            <select id="d-type" value={form.type} onChange={set('type')} className={inputClass()}>
              {DOCUMENT_TYPES.map(([val, l]) => (
                <option key={val} value={val}>
                  {l}
                </option>
              ))}
            </select>
          </Field>
        )}
        <Field label="Number" id="d-no" error={errors.document_number}>
          <input id="d-no" value={form.document_number} onChange={set('document_number')} className={inputClass()} />
        </Field>
        <Field label="Issuer" id="d-issuer" error={errors.issuer}>
          <input id="d-issuer" value={form.issuer} onChange={set('issuer')} placeholder="BRTA" className={inputClass()} />
        </Field>
        <Field label="Valid from" id="d-start" error={errors.starts_on}>
          <input id="d-start" type="date" value={form.starts_on} onChange={set('starts_on')} className={inputClass()} />
        </Field>
        <Field label="Expires (empty = never)" id="d-exp" error={errors.expires_on}>
          <input id="d-exp" type="date" value={form.expires_on} onChange={set('expires_on')} className={inputClass()} />
        </Field>
        <Field label="Cost (BDT)" id="d-cost" error={errors.cost}>
          <input id="d-cost" type="number" min="0" step="0.01" value={form.cost} onChange={set('cost')} className={inputClass()} inputMode="decimal" />
        </Field>
      </div>
      <Field label="File (PDF, JPG, PNG or WebP, up to 5 MB)" id="d-file" error={errors.file}>
        <input id="d-file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" onChange={(e) => setFile(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
      </Field>
      <FormError message={act.error} />
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={act.busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {act.busy ? 'Saving…' : 'Save'}
        </button>
      </div>
    </form>
  )
}

function Documents({ v, canManage, tick, onChanged }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [form, setForm] = useState(null) // 'new' | document (renew)
  const [archiving, setArchiving] = useState(null)
  const act = useAction(() => (setArchiving(null), onChanged()))

  useEffect(() => {
    adminVehicleDocuments(v.id).then((d) => (setData(d), setError(''))).catch((e) => setError(e.message))
  }, [v.id, tick])

  const open = async (d) => {
    try {
      const { url } = await adminVehicleDocumentLink(v.id, d.id)
      window.open(url, '_blank', 'noopener')
    } catch (e) {
      act.setError(e.message)
    }
  }

  if (error) return <FormError message={error} />
  if (!data) return <div className={`${panel} h-60 animate-pulse`} />
  return (
    <Section
      title="Documents"
      action={
        canManage &&
        !form && (
          <button type="button" onClick={() => setForm('new')} className="btn-primary px-4 py-1.5 text-xs">
            Add document
          </button>
        )
      }
    >
      <div className="flex flex-wrap gap-2">
        {data.summary.items.map((i) => (
          <span key={i.type} className="flex items-center gap-1.5 rounded-full bg-white/70 py-1 pl-3 pr-1 text-xs ring-1 ring-ink/[0.06]">
            {i.label}
            <DocBadge state={i.state} />
          </span>
        ))}
      </div>
      {form && <DocForm v={v} renew={form === 'new' ? null : form} onCancel={() => setForm(null)} onDone={() => (setForm(null), onChanged())} />}
      <FormError message={act.error} />
      {data.documents.length === 0 ? (
        <p className="rounded-xl bg-sage-50 p-5 text-center text-sm text-ink/60">No documents yet. A missing registration or insurance is a warning only.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[720px] text-left text-sm">
            <thead className="text-xs text-ink/55">
              <tr>
                {['Document', 'Number', 'Valid', 'Cost', 'State', ''].map((h) => (
                  <th key={h} scope="col" className="px-3 py-2 font-semibold">
                    {h}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-ink/[0.07]">
              {data.documents.map((d) => (
                <tr key={d.id} className={d.archived_at || d.renewed_by_id ? 'text-ink/55' : ''}>
                  <td className="px-3 py-2">{d.type_label}</td>
                  <td className="px-3 py-2 text-xs">
                    {d.document_number ?? '—'}
                    <span className="block text-ink/50">{d.issuer}</span>
                  </td>
                  <td className="px-3 py-2 text-xs">
                    {fmtDate(d.starts_on)} → {d.expires_on ? fmtDate(d.expires_on) : 'no expiry'}
                  </td>
                  <td className="px-3 py-2 text-xs tabular-nums">{money(d.cost)}</td>
                  <td className="px-3 py-2">
                    <DocBadge state={d.state} />
                  </td>
                  <td className="space-x-2 whitespace-nowrap px-3 py-2 text-right text-xs font-semibold">
                    {d.has_file && (
                      <button type="button" onClick={() => open(d)} className="text-forest hover:underline">
                        Open
                      </button>
                    )}
                    {canManage && !d.archived_at && !d.renewed_by_id && (
                      <>
                        <button type="button" onClick={() => setForm(d)} className="text-forest hover:underline">
                          Renew
                        </button>
                        <button type="button" onClick={() => setArchiving(d)} className="text-ink/60 hover:underline">
                          Archive
                        </button>
                      </>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {archiving && (
        <ConfirmBox title={`Archive this ${archiving.type_label.toLowerCase()}?`} busy={act.busy} confirmLabel="Archive" onCancel={() => setArchiving(null)} onConfirm={() => act.run(() => adminArchiveVehicleDocument(v.id, archiving.id), 'Document archived')}>
          <p>Use this for a document entered by mistake. To replace an expiring one, use Renew instead, so the history stays.</p>
        </ConfirmBox>
      )}
    </Section>
  )
}

// --------------------------------------------------------------- maintenance

function Maintenance({ v, canManage, tick, onChanged }) {
  const [rows, setRows] = useState(null)
  const [adding, setAdding] = useState(false)
  const [form, setForm] = useState({ type: 'service', title: '', scheduled_for: '', workshop: '', description: '' })
  const [completing, setCompleting] = useState(null)
  const [done, setDone] = useState({ cost: '', odometer_km: '', next_due_on: '', next_due_km: '' })
  const [cancelling, setCancelling] = useState(null)
  const act = useAction(() => (setAdding(false), setCompleting(null), setCancelling(null), onChanged()))
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const setDoneField = (k) => (e) => setDone((f) => ({ ...f, [k]: e.target.value }))
  const clean = (o) => Object.fromEntries(Object.entries(o).map(([k, val]) => [k, val === '' ? null : val]))

  useEffect(() => {
    adminVehicleMaintenance(v.id, { per_page: 50 }).then(({ data }) => setRows(data)).catch(() => setRows([]))
  }, [v.id, tick])

  const start = (r, confirm = false) => act.run(() => adminStartMaintenance(v.id, r.id, confirm), 'Maintenance started', () => start(r, true))

  return (
    <Section
      title="Maintenance"
      action={
        canManage &&
        !adding &&
        !v.archived && (
          <button type="button" onClick={() => setAdding(true)} className="btn-primary px-4 py-1.5 text-xs">
            Plan maintenance
          </button>
        )
      }
    >
      <p className="text-sm text-ink/70">Next service: {nextServiceText(v.next_service)}</p>
      {adding && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            act.run(() => adminAddMaintenance(v.id, clean(form)), 'Maintenance planned')
          }}
          className="grid grid-cols-1 gap-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10 sm:grid-cols-2"
        >
          <select value={form.type} onChange={set('type')} aria-label="Type" className={inputClass()}>
            {MAINTENANCE_TYPES.map(([val, l]) => (
              <option key={val} value={val}>
                {l}
              </option>
            ))}
          </select>
          <input required value={form.title} onChange={set('title')} maxLength={150} placeholder="What needs doing" aria-label="Title" className={inputClass()} />
          <input type="date" value={form.scheduled_for} onChange={set('scheduled_for')} aria-label="Planned for" className={inputClass()} />
          <input value={form.workshop} onChange={set('workshop')} maxLength={150} placeholder="Workshop" aria-label="Workshop" className={inputClass()} />
          <textarea value={form.description} onChange={set('description')} maxLength={2000} placeholder="Details (optional)" aria-label="Details" className={`${inputClass()} sm:col-span-2`} />
          <div className="flex justify-end gap-2 sm:col-span-2">
            <button type="button" onClick={() => setAdding(false)} className="btn-outline px-4 py-2 text-xs">
              Cancel
            </button>
            <button type="submit" disabled={act.busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
              Save
            </button>
          </div>
        </form>
      )}
      <FormError message={act.error} />
      {!rows ? (
        <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
      ) : rows.length === 0 ? (
        <p className="rounded-xl bg-sage-50 p-5 text-center text-sm text-ink/60">No maintenance yet.</p>
      ) : (
        <ul className="space-y-2">
          {rows.map((r) => (
            <li key={r.id} className="space-y-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/[0.06]">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="font-medium">
                    {r.title} <span className="text-xs text-ink/50">· {label(MAINTENANCE_TYPES, r.type)}</span>
                  </p>
                  <p className="text-xs text-ink/55">
                    {r.status === 'completed' ? `Done ${fmtDate(r.completed_at)} · ${money(r.cost)}` : r.status === 'in_progress' ? `Started ${fmtDate(r.started_at, true)}` : r.status === 'cancelled' ? 'Cancelled' : `Planned ${fmtDate(r.scheduled_for)}`}
                    {r.workshop ? ` · ${r.workshop}` : ''}
                    {r.odometer_km != null ? ` · ${km(r.odometer_km)}` : ''}
                  </p>
                </div>
                <span className={`rounded-full px-2.5 py-1 text-[11px] font-semibold ${r.status === 'in_progress' ? 'bg-[#FCEFD9] text-[#6E3B08]' : r.status === 'completed' ? 'bg-[#E3EED8] text-[#2F6B2A]' : 'bg-ink/[0.07] text-ink/65'}`}>
                  {r.status.replace('_', ' ')}
                </span>
              </div>
              {canManage && ['scheduled', 'in_progress'].includes(r.status) && (
                <div className="flex flex-wrap gap-2 text-xs">
                  {r.status === 'scheduled' && (
                    <button type="button" disabled={act.busy} onClick={() => start(r)} className="btn-primary px-3 py-1.5 text-xs">
                      Start
                    </button>
                  )}
                  {r.status === 'in_progress' && (
                    <button type="button" onClick={() => setCompleting(r)} className="btn-primary px-3 py-1.5 text-xs">
                      Complete
                    </button>
                  )}
                  <button type="button" onClick={() => setCancelling(r)} className="rounded-full px-3 py-1.5 font-semibold text-ink/70 ring-1 ring-ink/15">
                    Cancel
                  </button>
                </div>
              )}
              {completing?.id === r.id && (
                <form
                  onSubmit={(e) => {
                    e.preventDefault()
                    act.run(() => adminCompleteMaintenance(v.id, r.id, clean(done)), 'Maintenance completed')
                  }}
                  className="grid grid-cols-2 gap-2 sm:grid-cols-4"
                >
                  <input required type="number" min="0" step="0.01" value={done.cost} onChange={setDoneField('cost')} placeholder="Cost ৳ (0 is fine)" aria-label="Cost" className={inputClass()} inputMode="decimal" />
                  <input type="number" min="0" step="0.1" value={done.odometer_km} onChange={setDoneField('odometer_km')} placeholder="Odometer km" aria-label="Odometer" className={inputClass()} inputMode="decimal" />
                  <input type="date" value={done.next_due_on} onChange={setDoneField('next_due_on')} aria-label="Next service date" className={inputClass()} />
                  <input type="number" min="0" step="1" value={done.next_due_km} onChange={setDoneField('next_due_km')} placeholder="Next service at km" aria-label="Next service km" className={inputClass()} inputMode="decimal" />
                  <button type="submit" disabled={act.busy} className="btn-primary col-span-2 px-4 py-2 text-xs sm:col-span-1">
                    Save
                  </button>
                </form>
              )}
            </li>
          ))}
        </ul>
      )}
      {act.confirm && (
        <ConfirmBox title="Start maintenance anyway?" busy={act.busy} confirmLabel="Start maintenance" onCancel={() => act.setConfirm(null)} onConfirm={act.confirm.retry}>
          <p>{act.confirm.message}</p>
          <ul className="list-disc pl-5 text-xs">
            {act.confirm.details?.upcoming_work?.map((w) => (
              <li key={`${w.type}${w.id}`}>
                {w.label} {w.date ? `(${fmtDate(w.date)})` : ''}
              </li>
            ))}
          </ul>
        </ConfirmBox>
      )}
      {cancelling && (
        <ConfirmBox title={`Cancel "${cancelling.title}"?`} busy={act.busy} confirmLabel="Cancel job" danger onCancel={() => setCancelling(null)} onConfirm={() => act.run(() => adminCancelMaintenance(v.id, cancelling.id), 'Maintenance cancelled')}>
          <p>{cancelling.status === 'in_progress' ? 'The vehicle leaves maintenance and can be used again.' : 'The planned job is dropped.'}</p>
        </ConfirmBox>
      )}
    </Section>
  )
}

// ---------------------------------------------------------------- fuel & trips

function Logs({ v, canManage, tick, onChanged }) {
  const [fuel, setFuel] = useState(null)
  const [trips, setTrips] = useState(null)
  const [mode, setMode] = useState(null) // 'fuel' | 'trip'
  const [f, setF] = useState({ filled_at: nowLocal(), quantity: '', unit_price: '', odometer_km: '', is_full_tank: true, station: '' })
  const [t, setT] = useState({ started_at: nowLocal(), ended_at: '', start_odometer_km: '', end_odometer_km: '', purpose: 'collection' })
  const [receipt, setReceipt] = useState(null)
  const [voiding, setVoiding] = useState(null) // { kind, log }
  const [reason, setReason] = useState('')
  const [ending, setEnding] = useState(null)
  const [endKm, setEndKm] = useState('')
  const act = useAction(() => (setMode(null), setVoiding(null), setReason(''), setEnding(null), onChanged()))

  useEffect(() => {
    adminVehicleFuelLogs(v.id, { per_page: 30 }).then(({ data }) => setFuel(data)).catch(() => setFuel([]))
    adminVehicleUsageLogs(v.id, { per_page: 30 }).then(({ data }) => setTrips(data)).catch(() => setTrips([]))
  }, [v.id, tick])

  const total = f.quantity && f.unit_price ? (Number(f.quantity) * Number(f.unit_price)).toFixed(2) : null

  return (
    <div className="space-y-5">
      {canManage && !v.archived && (
        <div className="flex flex-wrap gap-2">
          {!v.is_manual && (
            <button type="button" onClick={() => setMode('fuel')} className="btn-primary px-4 py-2 text-xs">
              Add fuel
            </button>
          )}
          <button type="button" onClick={() => setMode('trip')} className="btn-outline px-4 py-2 text-xs">
            Add trip
          </button>
          {v.is_manual && <p className="self-center text-xs text-ink/55">Manual vehicle: no fuel logs, odometer optional.</p>}
        </div>
      )}
      {mode === 'fuel' && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            act.run(() => adminAddFuelLog(v.id, { ...f, filled_at: toIso(f.filled_at) }, receipt), 'Fuel log added')
          }}
          className={`${panel} grid grid-cols-1 gap-3 p-4 sm:grid-cols-3`}
        >
          <input type="datetime-local" value={f.filled_at} onChange={(e) => setF({ ...f, filled_at: e.target.value })} aria-label="Filled at" className={inputClass()} />
          <input required type="number" min="0.001" step="0.001" value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} placeholder={`Quantity (${v.fuel_unit ?? 'litre'})`} aria-label="Quantity" className={inputClass()} inputMode="decimal" />
          <input required type="number" min="0" step="0.01" value={f.unit_price} onChange={(e) => setF({ ...f, unit_price: e.target.value })} placeholder="Price per unit ৳" aria-label="Unit price" className={inputClass()} inputMode="decimal" />
          <input required type="number" min="0" step="0.1" value={f.odometer_km} onChange={(e) => setF({ ...f, odometer_km: e.target.value })} placeholder="Odometer km" aria-label="Odometer" className={inputClass()} inputMode="decimal" />
          <input value={f.station} onChange={(e) => setF({ ...f, station: e.target.value })} placeholder="Station" aria-label="Station" className={inputClass()} />
          <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
            <input type="checkbox" checked={f.is_full_tank} onChange={(e) => setF({ ...f, is_full_tank: e.target.checked })} /> Full tank
          </label>
          <label className="text-xs text-ink/60 sm:col-span-2">
            Receipt (optional)
            <input type="file" accept="application/pdf,image/jpeg,image/png,image/webp" onChange={(e) => setReceipt(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
          </label>
          <div className="flex items-center justify-end gap-2">
            {total && <span className="text-xs text-ink/60">Total {money(total)}</span>}
            <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
              Cancel
            </button>
            <button type="submit" disabled={act.busy} className="btn-primary px-5 py-2 text-xs">
              Save
            </button>
          </div>
        </form>
      )}
      {mode === 'trip' && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            act.run(() => adminAddUsageLog(v.id, { ...t, started_at: toIso(t.started_at), ended_at: toIso(t.ended_at), start_odometer_km: t.start_odometer_km || null, end_odometer_km: t.end_odometer_km || null }), 'Trip saved')
          }}
          className={`${panel} grid grid-cols-1 gap-3 p-4 sm:grid-cols-3`}
        >
          <label className="text-xs text-ink/60">
            Started
            <input type="datetime-local" value={t.started_at} onChange={(e) => setT({ ...t, started_at: e.target.value })} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs text-ink/60">
            Ended (empty = still out)
            <input type="datetime-local" value={t.ended_at} onChange={(e) => setT({ ...t, ended_at: e.target.value })} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs text-ink/60">
            Purpose
            <select value={t.purpose} onChange={(e) => setT({ ...t, purpose: e.target.value })} className={`${inputClass()} mt-1`}>
              {PURPOSES.map(([val, l]) => (
                <option key={val} value={val}>
                  {l}
                </option>
              ))}
            </select>
          </label>
          <input type="number" min="0" step="0.1" value={t.start_odometer_km} onChange={(e) => setT({ ...t, start_odometer_km: e.target.value })} placeholder={`Start km${v.is_manual ? ' (optional)' : ''}`} aria-label="Start odometer" className={inputClass()} inputMode="decimal" />
          <input type="number" min="0" step="0.1" value={t.end_odometer_km} onChange={(e) => setT({ ...t, end_odometer_km: e.target.value })} placeholder="End km" aria-label="End odometer" className={inputClass()} inputMode="decimal" />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
              Cancel
            </button>
            <button type="submit" disabled={act.busy} className="btn-primary px-5 py-2 text-xs">
              Save
            </button>
          </div>
        </form>
      )}
      <FormError message={act.error} />

      <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
        <Section title="Fuel">
          {!fuel ? (
            <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
          ) : fuel.length === 0 ? (
            <p className="text-sm text-ink/60">{v.is_manual ? 'Manual vehicles have no fuel logs.' : 'No fuel logged yet.'}</p>
          ) : (
            <ul className="divide-y divide-ink/[0.07]">
              {fuel.map((l) => (
                <li key={l.id} className={`flex flex-wrap items-center justify-between gap-2 py-2 text-sm ${l.voided ? 'opacity-50' : ''}`}>
                  <div className="min-w-0">
                    <p className={l.voided ? 'line-through' : ''}>
                      {l.quantity} {l.unit} × {money(l.unit_price)} = <span className="font-semibold">{money(l.total_cost)}</span>
                    </p>
                    <p className="text-xs text-ink/55">
                      {fmtDate(l.filled_at, true)} · {km(l.odometer_km)}
                      {l.is_full_tank ? ' · full tank' : ''}
                      {l.km_per_unit ? ` · ${l.km_per_unit} km/${l.unit}` : ''}
                      {l.collector ? ` · ${l.collector.name}` : ''}
                      {l.voided ? ` · voided: ${l.void_reason}` : ''}
                    </p>
                  </div>
                  <div className="flex gap-2 text-xs font-semibold">
                    {l.receipt_url && (
                      <a href={l.receipt_url} target="_blank" rel="noreferrer" className="text-forest hover:underline">
                        Receipt
                      </a>
                    )}
                    {canManage && !l.voided && (
                      <button type="button" onClick={() => setVoiding({ kind: 'fuel', log: l })} className="text-red-700 hover:underline">
                        Void
                      </button>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Section>
        <Section title="Trips">
          {!trips ? (
            <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
          ) : trips.length === 0 ? (
            <p className="text-sm text-ink/60">No trips logged yet.</p>
          ) : (
            <ul className="divide-y divide-ink/[0.07]">
              {trips.map((l) => (
                <li key={l.id} className={`flex flex-wrap items-center justify-between gap-2 py-2 text-sm ${l.voided ? 'opacity-50' : ''}`}>
                  <div className="min-w-0">
                    <p className={l.voided ? 'line-through' : ''}>
                      {fmtDate(l.started_at, true)} → {l.ended_at ? fmtDate(l.ended_at, true) : <span className="font-semibold text-[#1E5B6E]">on the road</span>}
                    </p>
                    <p className="text-xs text-ink/55">
                      {label(PURPOSES, l.purpose)}
                      {l.distance_km != null ? ` · ${km(l.distance_km)}` : ''}
                      {l.collector ? ` · ${l.collector.name}` : ''}
                      {l.voided ? ` · voided: ${l.void_reason}` : ''}
                    </p>
                  </div>
                  {canManage && !l.voided && (
                    <div className="flex gap-2 text-xs font-semibold">
                      {l.in_progress && (
                        <button type="button" onClick={() => (setEnding(l), setEndKm(''))} className="text-forest hover:underline">
                          End
                        </button>
                      )}
                      <button type="button" onClick={() => setVoiding({ kind: 'trip', log: l })} className="text-red-700 hover:underline">
                        Void
                      </button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Section>
      </div>

      {voiding && (
        <ConfirmBox
          title={`Void this ${voiding.kind === 'fuel' ? 'fuel log' : 'trip'}?`}
          danger
          busy={act.busy}
          confirmLabel="Void"
          onCancel={() => setVoiding(null)}
          onConfirm={() => act.run(() => (voiding.kind === 'fuel' ? adminVoidFuelLog(v.id, voiding.log.id, reason) : adminVoidUsageLog(v.id, voiding.log.id, reason)), 'Entry voided')}
        >
          <p>The entry stays in the history but no longer counts for the odometer or the costs.</p>
          <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Reason (at least 5 characters)" aria-label="Reason" className={inputClass()} />
          <FormError message={act.error} />
        </ConfirmBox>
      )}
      {ending && (
        <ConfirmBox title="End this trip" busy={act.busy} confirmLabel="End trip" onCancel={() => setEnding(null)} onConfirm={() => act.run(() => adminEndUsageLog(v.id, ending.id, { end_odometer_km: endKm || null }), 'Trip ended')}>
          <input type="number" min="0" step="0.1" value={endKm} onChange={(e) => setEndKm(e.target.value)} placeholder={`End odometer km (start ${km(ending.start_odometer_km)})`} aria-label="End odometer" className={inputClass()} inputMode="decimal" />
          <FormError message={act.error} />
        </ConfirmBox>
      )}
    </div>
  )
}

// ---------------------------------------------------------------------- costs

function Costs({ v, tick }) {
  const month = new Date().toISOString().slice(0, 7)
  const [from, setFrom] = useState(`${month}-01`)
  const [to, setTo] = useState(new Date(new Date().getFullYear(), new Date().getMonth() + 1, 0).toLocaleDateString('en-CA'))
  const [report, setReport] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    adminVehicleCostReport({ from, to, vehicle_id: v.id }).then((r) => (setReport(r), setError(''))).catch((e) => setError(e.message))
  }, [v.id, from, to, tick])
  const r = report?.vehicles?.[0]
  return (
    <Section
      title="Costs"
      action={
        <div className="flex flex-wrap items-center gap-2 text-xs text-ink/60">
          <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" className={`${inputClass()} w-auto`} />
          to
          <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} aria-label="To" className={`${inputClass()} w-auto`} />
        </div>
      }
    >
      {error ? (
        <FormError message={error} />
      ) : !r ? (
        <div className="h-32 animate-pulse rounded-xl bg-ink/[0.04]" />
      ) : (
        <>
          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[
              ['Distance', km(r.distance_km)],
              ['Fuel', money(r.fuel_cost)],
              ['Maintenance', money(r.maintenance_cost)],
              ['Papers', money(r.document_cost)],
              ['Running / km', r.running_cost_per_km == null ? 'Not enough data' : money(r.running_cost_per_km)],
              ['Total / km', r.total_cost_per_km == null ? 'Not enough data' : money(r.total_cost_per_km)],
              ['Per unit', r.km_per_unit ? `${r.km_per_unit} km/${r.fuel_unit}` : '—'],
              ['Change', r.change_percent == null ? '—' : `${r.change_percent > 0 ? '+' : ''}${r.change_percent}%`],
            ].map(([k, val]) => (
              <div key={k} className="rounded-xl bg-white/70 p-3 ring-1 ring-ink/[0.06]">
                <dd className="font-serif text-xl text-forest">{val}</dd>
                <dt className="text-[11px] text-ink/60">{k}</dt>
              </div>
            ))}
          </dl>
          {r.reason && <p className="rounded-lg bg-[#FCEFD9] p-3 text-xs text-[#6E3B08]">Not enough data: {r.reason}</p>}
          <Link to={`/admin/vehicles/cost-report?vehicle_id=${v.id}`} className="text-xs font-semibold text-forest hover:underline">
            Full cost report →
          </Link>
        </>
      )}
    </Section>
  )
}

/** /admin/vehicles/:id (STEP 12). Live: reloads when this vehicle changes. */
export default function AdminVehicleDetail() {
  const { id } = useParams()
  const { user } = useAuth()
  const canManage = hasPermission(user, 'vehicles.manage')
  const canReports = hasPermission(user, 'vehicles.reports')
  const [tab, setTab] = useState('overview')
  const [v, setV] = useState(null)
  const [error, setError] = useState('')
  const [tick, setTick] = useState(0)

  const load = useCallback(() => {
    if (isDemoMode) return
    adminVehicle(id).then((d) => (setV(d), setError(''))).catch((e) => setError(e.message))
  }, [id])
  useEffect(load, [load, tick])
  useVehicleLive((e) => String(e.vehicle_id) === String(id) && setTick((t) => t + 1))
  const changed = () => setTick((t) => t + 1)

  const tabs = TABS.filter(([k]) => k !== 'costs' || canReports)
  return (
    <DashboardShell active="Vehicles">
      <Link to="/admin/vehicles" className="text-xs font-semibold text-forest hover:underline">
        ← All vehicles
      </Link>
      {error ? (
        <FormError message={error} />
      ) : !v ? (
        <div className={`${panel} mt-4 h-[400px] animate-pulse`} />
      ) : (
        <>
          <div className="mb-5 mt-2 flex flex-wrap items-end justify-between gap-3">
            <div>
              <h1 className="font-serif text-4xl text-forest">{v.vehicle_code}</h1>
              <p className="mt-1 text-sm text-ink/70">
                {v.registration_number} · {label(VEHICLE_TYPES, v.vehicle_type)}
                {v.current_collector ? ` · with ${v.current_collector.name}` : ''}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <DocBadge state={v.documents?.overall} />
              <StatusPill status={v.status} archived={v.archived} />
            </div>
          </div>
          <div className="mb-5 flex max-w-full gap-1 overflow-x-auto rounded-2xl bg-ink/[0.04] p-1" role="tablist" aria-label="Vehicle sections">
            {tabs.map(([k, l]) => (
              <button key={k} type="button" role="tab" aria-selected={tab === k} onClick={() => setTab(k)} className={`shrink-0 rounded-full px-4 py-1.5 text-xs font-semibold ${tab === k ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
              </button>
            ))}
          </div>
          {tab === 'overview' && <Overview v={v} canManage={canManage} onChanged={changed} />}
          {tab === 'assignment' && <Assignment v={v} canManage={canManage} tick={tick} onChanged={changed} />}
          {tab === 'documents' && <Documents v={v} canManage={canManage} tick={tick} onChanged={changed} />}
          {tab === 'maintenance' && <Maintenance v={v} canManage={canManage} tick={tick} onChanged={changed} />}
          {tab === 'logs' && <Logs v={v} canManage={canManage} tick={tick} onChanged={changed} />}
          {tab === 'costs' && canReports && <Costs v={v} tick={tick} />}
        </>
      )}
    </DashboardShell>
  )
}
