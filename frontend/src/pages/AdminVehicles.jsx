import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { adminCreateVehicle, adminUpdateVehicle, adminVehicleSummary, adminVehicles, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { errorText } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { useToast } from '../components/ui/Toast'
import { DocBadge, ENERGY_TYPES, km, label, StatusPill, useVehicleLive, VEHICLE_STATUSES, VEHICLE_TYPES } from '../components/vehicles/vehicleKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

const EMPTY = { vehicle_code: '', registration_number: '', chassis_number: '', vehicle_type: 'van', brand: '', model: '', manufacture_year: '', colour: '', energy_type: 'diesel', capacity: '', volume_capacity_m3: '', purchase_date: '', notes: '' }

/** Add or edit a vehicle. Used here and on the vehicle page. */
export function VehicleForm({ vehicle, onDone, onCancel }) {
  const toast = useToast()
  const [form, setForm] = useState(() => (vehicle ? Object.fromEntries(Object.keys(EMPTY).map((k) => [k, vehicle[k === 'capacity' ? 'capacity_kg' : k] ?? ''])) : EMPTY))
  const [photo, setPhoto] = useState(null)
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError('')
    try {
      const fields = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]))
      const saved = vehicle ? await adminUpdateVehicle(vehicle.id, fields, photo) : await adminCreateVehicle(fields, photo)
      toast(vehicle ? 'Vehicle updated' : `${saved.vehicle_code} registered`)
      saved.warnings?.forEach((w) => toast(w, 'error'))
      onDone(saved)
    } catch (err) {
      setErrors(err.fields || {})
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const input = (k, props = {}) => <input id={`vf-${k}`} value={form[k]} onChange={set(k)} className={inputClass(errors[k])} {...props} />
  const select = (k, list) => (
    <select id={`vf-${k}`} value={form[k]} onChange={set(k)} className={inputClass(errors[k])}>
      {list.map(([v, l]) => (
        <option key={v} value={v}>
          {l}
        </option>
      ))}
    </select>
  )

  return (
    <form onSubmit={submit} className={`${panel} space-y-4 p-4 sm:p-5`} aria-label={vehicle ? 'Edit vehicle' : 'Register a vehicle'}>
      <h2 className="font-serif text-2xl text-forest">{vehicle ? `Edit ${vehicle.vehicle_code}` : 'Register a vehicle'}</h2>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <Field label="Registration number *" id="vf-registration_number" error={errors.registration_number}>
          {input('registration_number', { required: true, placeholder: 'DHAKA METRO-TA 11-0001' })}
        </Field>
        <Field label="Vehicle code" id="vf-vehicle_code" error={errors.vehicle_code} hint="Leave empty for the next VEH-0000 code.">
          {input('vehicle_code', { placeholder: 'VEH-0005' })}
        </Field>
        <Field label="Type *" id="vf-vehicle_type" error={errors.vehicle_type}>
          {select('vehicle_type', VEHICLE_TYPES)}
        </Field>
        <Field label="Energy" id="vf-energy_type" error={errors.energy_type}>
          {select('energy_type', ENERGY_TYPES)}
        </Field>
        <Field label="Capacity (kg) *" id="vf-capacity" error={errors.capacity}>
          {input('capacity', { type: 'number', min: '0.1', step: '0.1', required: true, inputMode: 'decimal' })}
        </Field>
        <Field label="Volume (m³)" id="vf-volume_capacity_m3" error={errors.volume_capacity_m3}>
          {input('volume_capacity_m3', { type: 'number', min: '0.1', step: '0.1', inputMode: 'decimal' })}
        </Field>
        <Field label="Brand" id="vf-brand" error={errors.brand}>
          {input('brand')}
        </Field>
        <Field label="Model" id="vf-model" error={errors.model}>
          {input('model')}
        </Field>
        <Field label="Year" id="vf-manufacture_year" error={errors.manufacture_year}>
          {input('manufacture_year', { type: 'number', min: 1950, max: new Date().getFullYear() + 1 })}
        </Field>
        <Field label="Colour" id="vf-colour" error={errors.colour}>
          {input('colour')}
        </Field>
        <Field label="Chassis number" id="vf-chassis_number" error={errors.chassis_number}>
          {input('chassis_number')}
        </Field>
        <Field label="Purchase date" id="vf-purchase_date" error={errors.purchase_date}>
          {input('purchase_date', { type: 'date' })}
        </Field>
      </div>
      <Field label="Notes (staff only)" id="vf-notes" error={errors.notes}>
        <textarea id="vf-notes" value={form.notes} onChange={set('notes')} maxLength={2000} className={`${inputClass()} min-h-[60px]`} />
      </Field>
      <Field label="Photo (JPG, PNG or WebP, up to 5 MB)" id="vf-photo" error={errors.photo}>
        <input id="vf-photo" type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
      </Field>
      <FormError message={error} />
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Saving…' : vehicle ? 'Save changes' : 'Register vehicle'}
        </button>
      </div>
    </form>
  )
}

const CARDS = [
  ['total', 'Total', 'table', {}],
  ['available', 'Available', 'leaf', { status: 'available' }],
  ['in_service', 'In service', 'trash', { status: 'in_service' }],
  ['maintenance', 'Maintenance', 'gear', { status: 'maintenance' }],
  ['documents_expiring_soon', 'Expiring soon', 'clock', { document_state: 'expiring_soon' }],
  ['documents_expired', 'Expired papers', 'bell', { document_state: 'expired' }],
]

/** /admin/vehicles (STEP 12): live list of the fleet. */
export default function AdminVehicles() {
  const { user } = useAuth()
  const canView = hasPermission(user, 'vehicles.view') || hasPermission(user, 'vehicles.manage')
  const canManage = hasPermission(user, 'vehicles.manage')
  const navigate = useNavigate()
  const [summary, setSummary] = useState(null)
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ vehicle_type: '', status: '', energy_type: '', document_state: '', maintenance_due: '', available_on: '', archived: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [adding, setAdding] = useState(false)
  const [tick, setTick] = useState(0)

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, filters])

  const load = useCallback(() => {
    if (isDemoMode || !canView) return
    adminVehicleSummary().then(setSummary).catch(() => {})
    adminVehicles({ search: term, ...filters, page, per_page: 15 })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [term, filters, page, canView])
  useEffect(load, [load, tick])
  // Live: any vehicle change anywhere reloads the list and the cards.
  useVehicleLive(() => setTick((t) => t + 1))

  if (!canView) {
    return (
      <DashboardShell active="Vehicles">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Vehicles need the vehicle permission.</p>
      </DashboardShell>
    )
  }

  const set = (k) => (e) => setFilters((f) => ({ ...f, [k]: e.target.value }))
  const rows = result?.data
  return (
    <DashboardShell active="Vehicles">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Vehicles</h1>
          <p className="mt-1 text-sm text-ink/70">The fleet, its papers, maintenance and running costs. Changes appear live.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {hasPermission(user, 'vehicles.reports') && (
            <Link to="/admin/vehicles/cost-report" className="btn-outline px-4 py-2.5 text-sm">
              Cost per km
            </Link>
          )}
          {canManage && !adding && (
            <button type="button" onClick={() => setAdding(true)} className="btn-primary px-5 py-2.5 text-sm">
              Register a vehicle
            </button>
          )}
        </div>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Vehicles need the EcoCycle API.</p>
      ) : (
        <div className="space-y-5">
          {adding && <VehicleForm onCancel={() => setAdding(false)} onDone={(v) => navigate(`/admin/vehicles/${v.id}`)} />}

          <section className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6" aria-label="Fleet summary">
            {CARDS.map(([key, text, icon, filter]) => (
              <button
                key={key}
                type="button"
                onClick={() => setFilters((f) => ({ ...f, status: '', document_state: '', ...filter }))}
                className={`${panel} flex items-center gap-3 p-3 text-left transition hover:-translate-y-0.5 hover:shadow-lg`}
              >
                <span className={`grid h-10 w-10 shrink-0 place-items-center rounded-full ${key === 'documents_expired' ? 'bg-red-50 text-red-700' : key === 'documents_expiring_soon' ? 'bg-amber-100 text-amber-700' : 'bg-sage-100 text-forest'}`}>
                  <DIcon name={icon} className="h-5 w-5" />
                </span>
                <span className="min-w-0">
                  <span className="block font-serif text-2xl leading-none text-ink">{summary ? summary[key] : '…'}</span>
                  <span className="block truncate text-[11px] text-ink/60">{text}</span>
                </span>
              </button>
            ))}
          </section>

          <div className={`${panel} grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4`} role="search">
            <div className="relative sm:col-span-2">
              <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
              <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Code, plate, brand or chassis" aria-label="Search vehicles" className={`${inputClass()} pl-9`} />
            </div>
            {[
              ['vehicle_type', 'Any type', VEHICLE_TYPES],
              ['status', 'Any status', VEHICLE_STATUSES],
              ['energy_type', 'Any energy', ENERGY_TYPES],
              ['document_state', 'Any papers', [['valid', 'Valid'], ['expiring_soon', 'Expiring soon'], ['expired', 'Expired'], ['missing', 'Missing']]],
              ['maintenance_due', 'Any service', [['1', 'Service due']]],
              ['archived', 'Active vehicles', [['with', 'Include archived'], ['only', 'Archived only']]],
            ].map(([k, any, list]) => (
              <select key={k} value={filters[k]} onChange={set(k)} aria-label={any} className={inputClass()}>
                <option value="">{any}</option>
                {list.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
            ))}
            <label className="flex items-center gap-2 text-xs text-ink/60">
              Free on
              <input type="date" value={filters.available_on} onChange={set('available_on')} className={`${inputClass()} min-w-0 flex-1`} aria-label="Free on date" />
            </label>
          </div>

          {error ? (
            <FormError message={error} />
          ) : !rows ? (
            <div className={`${panel} h-[300px] animate-pulse`} />
          ) : rows.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No vehicles match.{canManage ? ' Register one to get started.' : ''}</p>
          ) : (
            <>
              <div className={`${panel} overflow-x-auto`}>
                <table className="w-full min-w-[880px] text-left text-sm">
                  <thead className="border-b border-ink/10 text-xs text-ink/55">
                    <tr>
                      {['Vehicle', 'Type', 'Capacity', 'Odometer', 'Driver', 'Papers', 'Status'].map((h, i) => (
                        <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-ink/[0.07]">
                    {rows.map((v) => (
                      <tr key={v.id} className="cursor-pointer hover:bg-sage-100/40" onClick={() => navigate(`/admin/vehicles/${v.id}`)}>
                        <td className="px-5 py-3">
                          <Link to={`/admin/vehicles/${v.id}`} onClick={(e) => e.stopPropagation()} className="font-semibold text-ink hover:text-forest hover:underline">
                            {v.vehicle_code}
                          </Link>
                          <p className="text-xs text-ink/55">{v.registration_number}</p>
                        </td>
                        <td className="px-3 py-3 text-xs">
                          {label(VEHICLE_TYPES, v.vehicle_type)}
                          <span className="block text-ink/50">{[v.brand, v.model].filter(Boolean).join(' ') || v.energy_label}</span>
                        </td>
                        <td className="px-3 py-3 text-xs tabular-nums">{v.capacity_kg} kg</td>
                        <td className="px-3 py-3 text-xs tabular-nums">{km(v.odometer_km)}</td>
                        <td className="px-3 py-3 text-xs">{v.current_collector?.name ?? '—'}</td>
                        <td className="px-3 py-3">
                          <DocBadge state={v.documents?.overall} />
                        </td>
                        <td className="px-3 py-3">
                          <StatusPill status={v.status} archived={v.archived} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
            </>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
