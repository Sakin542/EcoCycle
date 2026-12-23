import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { adminGenerateRoute, adminRouteTemplates, adminSaveRouteTemplate, adminSchedulingOptions, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { WEEKDAYS } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { allErrors, dhakaToday } from '../components/routes/routeKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const blank = { name: '', weekdays: [], pickup_time_slot_id: '', preferred_collector_id: '', preferred_vehicle_id: '', notes: '', is_active: true, start: {}, end: {}, areas: [{ district: '', upazila: '', area: '' }] }

const fromTemplate = (t) => ({
  name: t.name,
  weekdays: t.weekdays,
  pickup_time_slot_id: t.pickup_time_slot_id ?? '',
  preferred_collector_id: t.preferred_collector?.id ?? '',
  preferred_vehicle_id: t.preferred_vehicle?.id ?? '',
  notes: t.notes ?? '',
  is_active: t.is_active,
  start: t.start_point ?? {},
  end: t.end_point ?? {},
  areas: t.areas?.length ? t.areas.map((a) => ({ district: a.district, upazila: a.upazila ?? '', area: a.area ?? '' })) : [{ district: '', upazila: '', area: '' }],
})

const num = (v) => (v === '' || v == null ? null : Number(v))

function TemplateForm({ template, options, onSaved, onCancel }) {
  const toast = useToast()
  const [f, setF] = useState(template ? fromTemplate(template) : blank)
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }))
  const setArea = (i, k, v) => set('areas', f.areas.map((a, j) => (j === i ? { ...a, [k]: v } : a)))

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors([])
    try {
      await adminSaveRouteTemplate(template?.id, {
        name: f.name,
        weekdays: f.weekdays,
        pickup_time_slot_id: num(f.pickup_time_slot_id),
        preferred_collector_id: num(f.preferred_collector_id),
        preferred_vehicle_id: num(f.preferred_vehicle_id),
        notes: f.notes || null,
        is_active: f.is_active,
        start_label: f.start.label || null,
        start_latitude: num(f.start.latitude),
        start_longitude: num(f.start.longitude),
        end_label: f.end.label || null,
        end_latitude: num(f.end.latitude),
        end_longitude: num(f.end.longitude),
        areas: f.areas.filter((a) => a.district.trim()).map((a) => ({ district: a.district.trim(), upazila: a.upazila.trim() || null, area: a.area.trim() || null })),
      })
      toast(template ? 'Template saved. Routes already made from it are not changed.' : 'Template saved')
      onSaved()
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className={`${panel} space-y-3 p-4 sm:p-5`} aria-label={template ? `Edit ${template.name}` : 'New template'}>
      <h2 className="font-serif text-xl text-forest">{template ? `Edit “${template.name}”` : 'New template'}</h2>
      <input required value={f.name} onChange={(e) => set('name', e.target.value)} maxLength={120} placeholder="Name *" aria-label="Name" className={inputClass()} />
      <fieldset>
        <legend className="mb-1 text-xs font-semibold text-ink/70">Runs on *</legend>
        <div className="flex flex-wrap gap-2">
          {WEEKDAYS.map(([d, label]) => (
            <label key={d} className={`cursor-pointer rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ${f.weekdays.includes(d) ? 'bg-forest text-white ring-forest' : 'bg-white ring-ink/15'}`}>
              <input type="checkbox" className="sr-only" checked={f.weekdays.includes(d)} onChange={() => set('weekdays', f.weekdays.includes(d) ? f.weekdays.filter((x) => x !== d) : [...f.weekdays, d].sort())} />
              {label.slice(0, 3)}
            </label>
          ))}
        </div>
      </fieldset>
      <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
        <select value={f.pickup_time_slot_id} onChange={(e) => set('pickup_time_slot_id', e.target.value)} aria-label="Slot" className={inputClass()}>
          <option value="">Whole day</option>
          {options?.slots?.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name} {s.window}
            </option>
          ))}
        </select>
        <select value={f.preferred_collector_id} onChange={(e) => set('preferred_collector_id', e.target.value)} aria-label="Preferred collector" className={inputClass()}>
          <option value="">Any collector</option>
          {options?.collectors?.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </select>
        <select value={f.preferred_vehicle_id} onChange={(e) => set('preferred_vehicle_id', e.target.value)} aria-label="Preferred vehicle" className={inputClass()}>
          <option value="">Any vehicle</option>
          {options?.vehicles?.map((v) => (
            <option key={v.id} value={v.id}>
              {v.vehicle_code} · {v.vehicle_type}
            </option>
          ))}
        </select>
      </div>
      {['start', 'end'].map((p) => (
        <div key={p} className="grid grid-cols-1 gap-2 sm:grid-cols-[1.3fr_1fr_1fr]">
          <input value={f[p].label ?? ''} onChange={(e) => set(p, { ...f[p], label: e.target.value })} placeholder={p === 'start' ? 'Start point name' : 'End point name'} aria-label={`${p} point name`} className={inputClass()} />
          <input type="number" step="0.0000001" value={f[p].latitude ?? ''} onChange={(e) => set(p, { ...f[p], latitude: e.target.value })} placeholder="Latitude" aria-label={`${p} latitude`} className={inputClass()} />
          <input type="number" step="0.0000001" value={f[p].longitude ?? ''} onChange={(e) => set(p, { ...f[p], longitude: e.target.value })} placeholder="Longitude" aria-label={`${p} longitude`} className={inputClass()} />
        </div>
      ))}
      <fieldset className="space-y-2">
        <legend className="text-xs font-semibold text-ink/70">Areas covered (leave upazila / area empty for the whole district)</legend>
        {f.areas.map((a, i) => (
          <div key={i} className="grid grid-cols-[1fr_1fr_1fr_auto] gap-2">
            <input value={a.district} onChange={(e) => setArea(i, 'district', e.target.value)} placeholder="District" aria-label={`Area ${i + 1} district`} className={inputClass()} />
            <input value={a.upazila} onChange={(e) => setArea(i, 'upazila', e.target.value)} placeholder="Upazila" aria-label={`Area ${i + 1} upazila`} className={inputClass()} />
            <input value={a.area} onChange={(e) => setArea(i, 'area', e.target.value)} placeholder="Area" aria-label={`Area ${i + 1} area`} className={inputClass()} />
            <button type="button" onClick={() => set('areas', f.areas.filter((_, j) => j !== i))} disabled={f.areas.length === 1} className="rounded-lg px-2 text-xs text-red-700 ring-1 ring-red-200 disabled:opacity-30" aria-label={`Remove area ${i + 1}`}>
              ✕
            </button>
          </div>
        ))}
        <button type="button" onClick={() => set('areas', [...f.areas, { district: '', upazila: '', area: '' }])} className="text-xs font-semibold text-forest underline">
          Add an area
        </button>
      </fieldset>
      <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
        <input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> Active
      </label>
      {errors.length > 0 && (
        <ul className="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
          {errors.map((e) => (
            <li key={e}>{e}</li>
          ))}
        </ul>
      )}
      <div className="flex gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy || !f.name || !f.weekdays.length} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Saving…' : 'Save template'}
        </button>
      </div>
    </form>
  )
}

function Generate({ template }) {
  const navigate = useNavigate()
  const toast = useToast()
  const [date, setDate] = useState(dhakaToday(1))
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const go = async () => {
    setBusy(true)
    setError('')
    try {
      const route = await adminGenerateRoute(template.id, date)
      toast(route.created ? `Draft route created with ${route.stops.length} pickups` : 'A route from this template already exists for that date')
      navigate(`/admin/collection-routes/${route.id}`)
    } catch (err) {
      setError(allErrors(err)[0])
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-2">
      <input type="date" value={date} onChange={(e) => setDate(e.target.value)} aria-label={`Date for ${template.name}`} className={`${inputClass()} w-auto py-1.5`} />
      <button type="button" disabled={busy || !template.is_active} onClick={go} className="btn-primary px-3 py-1.5 text-xs disabled:opacity-50">
        {busy ? 'Making…' : 'Make route'}
      </button>
      {error && <p className="w-full text-xs text-red-700">{error}</p>}
    </div>
  )
}

/** /admin/collection-routes/templates (STEP 13): reusable rounds; "Make route" makes a draft for a date. */
export default function AdminRouteTemplates() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'routes.manage')
  const [list, setList] = useState(null)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null) // null | 'new' | template
  const options = useOptionsToday()

  const load = useCallback(() => {
    adminRouteTemplates()
      .then((d) => (setList(d), setError('')))
      .catch((e) => setError(e.message))
  }, [])
  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [load, canManage])

  return (
    <DashboardShell active="Collection Routes">
      <Link to="/admin/collection-routes" className="mb-3 inline-block text-xs font-semibold text-forest underline">
        ← All routes
      </Link>
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Route templates</h1>
          <p className="mt-1 text-sm text-ink/70">Reusable rounds. Making a route copies the template, so editing it later never changes routes already made.</p>
        </div>
        {canManage && !editing && (
          <button type="button" onClick={() => setEditing('new')} className="btn-primary px-4 py-2 text-xs">
            New template
          </button>
        )}
      </div>
      {!canManage ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/70`}>You need the route management permission for this page.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Templates need the EcoCycle API.</p>
      ) : (
        <div className="space-y-4">
          {editing && (
            <TemplateForm
              key={editing === 'new' ? 'new' : editing.id}
              template={editing === 'new' ? null : editing}
              options={options}
              onCancel={() => setEditing(null)}
              onSaved={() => {
                setEditing(null)
                load()
              }}
            />
          )}
          {error ? (
            <FormError message={error} />
          ) : !list ? (
            <div className={`${panel} h-[200px] animate-pulse`} aria-busy="true" />
          ) : list.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No templates yet.</p>
          ) : (
            <ul className="space-y-2">
              {list.map((t) => (
                <li key={t.id} className={`${panel} grid grid-cols-1 gap-3 p-4 md:grid-cols-[1fr_auto] md:items-center`}>
                  <div className="text-sm">
                    <p className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold text-forest">{t.name}</span>
                      {!t.is_active && <span className="rounded-full bg-ink/[0.08] px-2 py-0.5 text-[11px] font-semibold text-ink/70">Paused</span>}
                    </p>
                    <p className="text-xs text-ink/65">
                      {t.weekdays.map((d) => WEEKDAYS.find(([n]) => n === d)?.[1].slice(0, 3)).join(', ')} · {t.time_slot ? `${t.time_slot.name} ${t.time_slot.window}` : 'whole day'}
                      {t.preferred_collector && ` · ${t.preferred_collector.name}`}
                      {t.preferred_vehicle && ` · ${t.preferred_vehicle.vehicle_code}`}
                    </p>
                    <p className="text-xs text-ink/55">
                      {t.areas.map((a) => [a.district, a.upazila, a.area].filter(Boolean).join(' › ')).join('; ') || 'Every area'} · {t.routes_count} route{t.routes_count === 1 ? '' : 's'} made
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    <Generate template={t} />
                    <button type="button" onClick={() => setEditing(t)} className="btn-outline px-3 py-1.5 text-xs">
                      Edit
                    </button>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </DashboardShell>
  )
}

function useOptionsToday() {
  const [options, setOptions] = useState(null)
  useEffect(() => {
    if (isDemoMode) return
    adminSchedulingOptions({ date: dhakaToday() })
      .then(setOptions)
      .catch(() => setOptions(null))
  }, [])
  return options
}
