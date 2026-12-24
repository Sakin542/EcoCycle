import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { acknowledgeBinAlert, acknowledgeBinAlerts, binAlertPreferences, binAlertSummary, binAlerts, isDemoMode, resolveBinAlert, saveBinAlertPreferences } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { ALERT_TYPES, SEVERITY, SeverityBadge, TaskStatusBadge, fmtAge, useAlertLive } from '../components/bins/alertKit'
import { fmtWhen } from '../components/bins/binKit'
import { firstError } from '../components/bins/monitorKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

/** In-app and email per alert type, for the signed-in admin. Overflow in-app can't be switched off. */
function Preferences({ onClose }) {
  const toast = useToast()
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    binAlertPreferences()
      .then(setRows)
      .catch((e) => setError(e.message))
  }, [])
  const set = (type, key, value) => setRows((r) => r.map((x) => (x.type === type ? { ...x, [key]: value } : x)))
  const save = async () => {
    setBusy(true)
    try {
      setRows(await saveBinAlertPreferences(Object.fromEntries(rows.map((r) => [r.type, { in_app: r.in_app, email: r.email }]))))
      toast('Alert preferences saved')
      onClose()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <section className={`${panel} space-y-3 p-4`} aria-label="My alert preferences">
      <div className="flex items-center justify-between">
        <h2 className="font-serif text-lg text-forest">My alert preferences</h2>
        <button type="button" onClick={onClose} className="text-xs font-semibold text-ink/60 underline">
          Close
        </button>
      </div>
      {error && <FormError message={error} />}
      {!rows ? (
        <div className="h-32 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full min-w-[520px] text-sm">
              <thead>
                <tr className="text-left text-[11px] uppercase tracking-wide text-ink/55">
                  <th className="py-1">Alert</th>
                  <th className="py-1">In-app</th>
                  <th className="py-1">Email</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.06]">
                {rows.map((r) => (
                  <tr key={r.type}>
                    <td className="py-2">
                      <span className="flex items-center gap-2">
                        <SeverityBadge severity={r.severity} /> {r.label}
                      </span>
                    </td>
                    <td className="py-2">
                      <label className="flex items-center gap-2 text-xs">
                        <input type="checkbox" checked={r.in_app} disabled={r.in_app_locked} onChange={(e) => set(r.type, 'in_app', e.target.checked)} />
                        {r.in_app_locked ? 'Always on' : r.in_app ? 'On' : 'Off'}
                      </label>
                    </td>
                    <td className="py-2">
                      <label className="flex items-center gap-2 text-xs">
                        <input type="checkbox" checked={r.email} onChange={(e) => set(r.type, 'email', e.target.checked)} />
                        {r.email_when}
                      </label>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <button type="button" disabled={busy} onClick={save} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
            {busy ? 'Saving…' : 'Save preferences'}
          </button>
        </>
      )}
    </section>
  )
}

function AlertRow({ alert, selected, onSelect, onChanged }) {
  const toast = useToast()
  const [resolving, setResolving] = useState(false)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const sev = SEVERITY[alert.severity] ?? SEVERITY.info
  const act = async (work, message) => {
    setBusy(true)
    setError('')
    try {
      await work()
      toast(message)
      setResolving(false)
      onChanged()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <li className={`${panel} space-y-2 border-l-4 p-3 ${sev.bar}`}>
      <div className="flex items-start gap-3">
        {alert.can.acknowledge && <input type="checkbox" checked={selected} onChange={(e) => onSelect(alert.id, e.target.checked)} className="mt-1" aria-label={`Select ${alert.title}`} />}
        <div className="min-w-0 flex-1 space-y-1">
          <div className="flex flex-wrap items-center gap-2">
            <SeverityBadge severity={alert.severity} />
            <span className="rounded-full bg-ink/[0.05] px-2 py-0.5 text-[11px] font-semibold text-ink/70">{alert.type_label}</span>
            <span className="text-[11px] text-ink/55">
              {alert.status_label}
              {alert.acknowledged_by ? ` by ${alert.acknowledged_by}` : ''} · {alert.resolved_at ? `lasted ${fmtAge(alert.age_minutes)}` : `open ${fmtAge(alert.age_minutes)}`}
            </span>
          </div>
          <p className="font-semibold text-forest">{alert.title}</p>
          <p className="text-xs text-ink/65">{alert.details}</p>
          <p className="flex flex-wrap items-center gap-2 text-[11px] text-ink/55">
            <span>Opened {fmtWhen(alert.opened_at)}</span>
            {alert.bin && (
              <Link to={`/admin/smart-bins/${alert.bin.id}`} className="font-semibold text-forest underline">
                Open {alert.bin.bin_code}
              </Link>
            )}
            {alert.bin?.active_task && (
              <span className="flex items-center gap-1">
                Task {alert.bin.active_task.task_code} <TaskStatusBadge status={alert.bin.active_task.status} label={alert.bin.active_task.status_label} />
              </span>
            )}
          </p>
          {alert.resolved_at && (
            <p className="text-[11px] text-ink/60">
              Resolved {fmtWhen(alert.resolved_at)} · {alert.resolved_by}
              {alert.resolution_note ? ` · ${alert.resolution_note}` : ''}
            </p>
          )}
        </div>
        <div className="flex shrink-0 flex-col gap-1">
          {alert.can.acknowledge && (
            <button type="button" disabled={busy} onClick={() => act(() => acknowledgeBinAlert(alert.id), 'Acknowledged')} className="btn-outline px-3 py-1.5 text-xs disabled:opacity-50">
              Acknowledge
            </button>
          )}
          {alert.can.resolve && (
            <button type="button" disabled={busy} onClick={() => setResolving((x) => !x)} className="px-3 py-1.5 text-xs font-semibold text-forest underline">
              Resolve…
            </button>
          )}
        </div>
      </div>
      {resolving && (
        <div className="flex flex-col gap-2 sm:flex-row">
          <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} placeholder="Note (needed while the cause is still there)" aria-label="Resolution note" className={`${inputClass()} flex-1`} />
          <button type="button" disabled={busy} onClick={() => act(() => resolveBinAlert(alert.id, note.trim()), 'Alert resolved')} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
            Resolve
          </button>
        </div>
      )}
      {error && <FormError message={error} />}
    </li>
  )
}

/** /admin/smart-bin-alerts (STEP 16): cards, filters, alerts by severity then age, quick actions. Live. */
export default function AdminSmartBinAlerts() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.manage')
  const toast = useToast()
  const [params] = useSearchParams()
  const [filters, setFilters] = useState({ status: 'unresolved', type: '', severity: '', search: '', smart_bin_id: params.get('bin') || '' })
  const [term, setTerm] = useState('')
  const [page, setPage] = useState(1)
  const [summary, setSummary] = useState(null)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState([])
  const [prefs, setPrefs] = useState(false)

  useEffect(() => {
    const t = setTimeout(() => setTerm(filters.search.trim()), 300)
    return () => clearTimeout(t)
  }, [filters.search])
  const query = useMemo(() => Object.fromEntries(Object.entries({ ...filters, search: term, page, per_page: 25 }).filter(([, v]) => v !== '' && v != null)), [filters, term, page])
  useEffect(() => setPage(1), [filters.status, filters.type, filters.severity, term, filters.smart_bin_id])

  const load = useCallback(() => {
    if (!can || isDemoMode) return
    binAlerts(query)
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
    binAlertSummary()
      .then(setSummary)
      .catch(() => {})
  }, [can, query])
  useEffect(() => {
    load()
  }, [load])
  useAlertLive(load, ['alert', 'task'], can && !isDemoMode)

  const ackMany = async () => {
    try {
      const r = await acknowledgeBinAlerts(selected)
      toast(`${r.acknowledged} acknowledged`)
      setSelected([])
      load()
    } catch (err) {
      toast(firstError(err))
    }
  }
  const set = (k, v) => setFilters((f) => ({ ...f, [k]: v }))
  const openRows = res?.data.filter((a) => a.can.acknowledge) ?? []

  if (!can) {
    return (
      <DashboardShell active="Bin Alerts">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the smart bin management permission for this page.</p>
      </DashboardShell>
    )
  }

  return (
    <DashboardShell active="Bin Alerts">
      <div className="space-y-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Bin alerts</h1>
            <p className="text-sm text-ink/70">From real readings, overflows, the "no recent update" rule and confirmed damage. No sensors. This page updates by itself.</p>
          </div>
          <div className="flex gap-2">
            <Link to="/admin/bin-collection-tasks" className="btn-outline px-4 py-2 text-xs">
              Bin tasks
            </Link>
            <button type="button" onClick={() => setPrefs((x) => !x)} className="btn-outline px-4 py-2 text-xs">
              My alert preferences
            </button>
          </div>
        </div>
        {prefs && <Preferences onClose={() => setPrefs(false)} />}

        {isDemoMode ? (
          <p className={`${panel} p-6 text-sm text-ink/75`}>Bin alerts need the EcoCycle API.</p>
        ) : (
          <>
            <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
              {[
                ['Unresolved', summary?.unresolved, '◉', 'text-forest'],
                ['Critical', summary?.by_severity?.critical, SEVERITY.critical.icon, 'text-red-800'],
                ['Warning', summary?.by_severity?.warning, SEVERITY.warning.icon, 'text-[#7A4A05]'],
                ['Info', summary?.by_severity?.info, SEVERITY.info.icon, 'text-[#1E5B6E]'],
                ['Not acknowledged', summary?.open, '○', 'text-ink/75'],
                ['Resolved today', summary?.resolved_today, '✓', 'text-[#2F6B2A]'],
              ].map(([label, value, icon, tone]) => (
                <div key={label} className={`${panel} p-3`}>
                  <dt className="flex items-center gap-1 text-[11px] font-semibold text-ink/60">
                    <span aria-hidden="true" className={tone}>
                      {icon}
                    </span>
                    {label}
                  </dt>
                  <dd className={`text-2xl font-semibold tabular-nums ${tone}`}>{value ?? '…'}</dd>
                </div>
              ))}
            </dl>

            <div className={`${panel} grid grid-cols-1 gap-2 p-3 sm:grid-cols-2 lg:grid-cols-4`}>
              <select value={filters.status} onChange={(e) => set('status', e.target.value)} aria-label="Status" className={inputClass()}>
                <option value="unresolved">Unresolved</option>
                <option value="open">Not acknowledged</option>
                <option value="acknowledged">Acknowledged</option>
                <option value="resolved">Resolved</option>
                <option value="all">All</option>
              </select>
              <select value={filters.type} onChange={(e) => set('type', e.target.value)} aria-label="Type" className={inputClass()}>
                <option value="">Any type</option>
                {ALERT_TYPES.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
              <select value={filters.severity} onChange={(e) => set('severity', e.target.value)} aria-label="Severity" className={inputClass()}>
                <option value="">Any severity</option>
                {Object.entries(SEVERITY).map(([v, s]) => (
                  <option key={v} value={v}>
                    {s.icon} {s.label}
                  </option>
                ))}
              </select>
              <input value={filters.search} onChange={(e) => set('search', e.target.value)} placeholder="Bin code, name or title" aria-label="Search" className={inputClass()} />
            </div>
            {filters.smart_bin_id && (
              <p className="text-xs text-ink/65">
                Showing one bin only.{' '}
                <button type="button" onClick={() => set('smart_bin_id', '')} className="font-semibold text-forest underline">
                  Show all bins
                </button>
              </p>
            )}

            {openRows.length > 0 && (
              <div className="flex flex-wrap items-center gap-2 text-xs">
                <label className="flex items-center gap-2">
                  <input type="checkbox" checked={selected.length === openRows.length} onChange={(e) => setSelected(e.target.checked ? openRows.map((a) => a.id) : [])} />
                  Select all not acknowledged on this page
                </label>
                <button type="button" disabled={!selected.length} onClick={ackMany} className="btn-outline px-3 py-1.5 text-xs disabled:opacity-40">
                  Acknowledge {selected.length || ''}
                </button>
              </div>
            )}

            {error ? (
              <FormError message={error} />
            ) : !res ? (
              <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
            ) : res.data.length === 0 ? (
              <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{filters.status === 'unresolved' ? 'No open bin alerts. ✓' : 'No alerts match.'}</p>
            ) : (
              <>
                <ul className="space-y-2">
                  {res.data.map((a) => (
                    <AlertRow key={a.id} alert={a} selected={selected.includes(a.id)} onSelect={(id, on) => setSelected((s) => (on ? [...s, id] : s.filter((x) => x !== id)))} onChanged={load} />
                  ))}
                </ul>
                {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
              </>
            )}
          </>
        )}
      </div>
    </DashboardShell>
  )
}
