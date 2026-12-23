import { useCallback, useEffect, useState } from 'react'
import { addMyFuelLog, correctMyFuelLog, endMyTrip, isDemoMode, myVehicle, myVehicleLogs, startMyTrip } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { errorText } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { DocBadge, fmtDate, km, label, money, PURPOSES, useVehicleLive, VEHICLE_TYPES } from '../components/vehicles/vehicleKit'
import { hasPermission } from '../components/waste/catalogue'

/** /collector/vehicle (STEP 12): a simple phone page for the collector's own vehicle. Live. */
export default function CollectorVehicle() {
  const { user } = useAuth()
  const toast = useToast()
  const allowed = hasPermission(user, 'vehicles.log-usage')
  const [data, setData] = useState(null)
  const [logs, setLogs] = useState(null)
  const [error, setError] = useState('')
  const [mode, setMode] = useState(null) // 'fuel' | 'start' | 'end' | {edit: log}
  const [form, setForm] = useState({})
  const [receipt, setReceipt] = useState(null)
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    if (isDemoMode || !allowed) return
    myVehicle().then((d) => (setData(d), setError(''))).catch((e) => setError(e.message))
    myVehicleLogs().then(setLogs).catch(() => setLogs({ fuel: [], trips: [] }))
  }, [allowed])
  useEffect(load, [load])
  // Live: staff changes to my vehicle (papers, maintenance, assignment) show at once.
  useVehicleLive(load, { staff: false })

  const open = (m, initial = {}) => {
    setMode(m)
    setForm(initial)
    setReceipt(null)
    setFormError('')
  }
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }))
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setFormError('')
    try {
      if (mode === 'fuel') await addMyFuelLog(form, receipt)
      if (mode === 'start') await startMyTrip(form)
      if (mode === 'end') await endMyTrip(data.open_trip.id, form)
      if (mode?.edit) await correctMyFuelLog(mode.edit.id, form)
      toast(mode === 'start' ? 'Trip started' : mode === 'end' ? 'Trip ended' : 'Saved')
      setMode(null)
      load()
    } catch (err) {
      setFormError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  if (!allowed) {
    return (
      <DashboardShell active="My Vehicle">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      </DashboardShell>
    )
  }

  const v = data?.vehicle
  const trip = data?.open_trip
  const problems = v?.documents?.items?.filter((d) => d.state !== 'valid') ?? []

  return (
    <DashboardShell active="My Vehicle">
      <div className="mx-auto max-w-xl space-y-4">
        <h1 className="font-serif text-4xl text-forest">My vehicle</h1>
        {isDemoMode ? (
          <p className={`${panel} p-6 text-sm text-ink/75`}>This page needs the EcoCycle API.</p>
        ) : error ? (
          <FormError message={error} />
        ) : !data ? (
          <div className={`${panel} h-60 animate-pulse`} />
        ) : !v ? (
          <p className={`${panel} p-6 text-center text-sm text-ink/70`}>{data.message}</p>
        ) : (
          <>
            <section className={`${panel} space-y-3 p-4`}>
              <div className="flex items-start gap-3">
                {v.photo_url && <img src={v.photo_url} alt="" className="h-16 w-20 shrink-0 rounded-lg object-cover" />}
                <div className="min-w-0 flex-1">
                  <p className="font-serif text-2xl leading-tight text-forest">{v.vehicle_code}</p>
                  <p className="text-sm text-ink/70">{v.registration_number}</p>
                  <p className="text-xs text-ink/55">
                    {label(VEHICLE_TYPES, v.vehicle_type)} · {v.capacity_kg} kg · {km(v.odometer_km)}
                  </p>
                </div>
                <DocBadge state={v.documents?.overall} />
              </div>
              {v.status === 'maintenance' && <p className="rounded-lg bg-[#FCEFD9] p-3 text-sm text-[#6E3B08]">! This vehicle is in maintenance. Do not take it out.</p>}
              {problems.length > 0 && (
                <ul className="space-y-1.5">
                  {problems.map((d) => (
                    <li key={d.type} className="flex items-center justify-between gap-2 rounded-lg bg-white/70 p-2.5 text-sm ring-1 ring-ink/[0.06]">
                      <span>
                        {d.label}
                        <span className="block text-[11px] text-ink/55">{d.expires_on ? `${d.state === 'expired' ? 'Expired' : 'Expires'} ${fmtDate(d.expires_on)}` : 'Not on file'}</span>
                      </span>
                      <DocBadge state={d.state} />
                    </li>
                  ))}
                </ul>
              )}
            </section>

            <section className={`${panel} space-y-3 p-4`}>
              {trip ? (
                <p className="text-sm">
                  <span className="font-semibold text-[#1E5B6E]">On the road</span> since {fmtDate(trip.started_at, true)}
                  {trip.start_odometer_km != null ? ` (start ${km(trip.start_odometer_km)})` : ''}
                </p>
              ) : (
                <p className="text-sm text-ink/70">No trip in progress.</p>
              )}
              <div className="grid grid-cols-2 gap-2">
                {trip ? (
                  <button type="button" disabled={!trip.mine} onClick={() => open('end', { end_odometer_km: '' })} className="btn-primary py-3 text-sm disabled:opacity-50">
                    End trip
                  </button>
                ) : (
                  <button type="button" disabled={v.status === 'maintenance'} onClick={() => open('start', { start_odometer_km: v.odometer_km ?? '', purpose: 'collection' })} className="btn-primary py-3 text-sm disabled:opacity-50">
                    Start trip
                  </button>
                )}
                {!v.is_manual && (
                  <button type="button" onClick={() => open('fuel', { quantity: '', unit_price: '', odometer_km: v.odometer_km ?? '', is_full_tank: true, station: '' })} className="btn-outline py-3 text-sm">
                    Add fuel
                  </button>
                )}
              </div>

              {mode && (
                <form onSubmit={submit} className="space-y-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10">
                  {mode === 'start' && (
                    <>
                      <input type="number" inputMode="decimal" min="0" step="0.1" value={form.start_odometer_km} onChange={set('start_odometer_km')} placeholder={`Odometer km${v.is_manual ? ' (optional)' : ''}`} aria-label="Odometer at start" className={inputClass()} required={!v.is_manual} />
                      <select value={form.purpose} onChange={set('purpose')} aria-label="Purpose" className={inputClass()}>
                        {PURPOSES.map(([val, l]) => (
                          <option key={val} value={val}>
                            {l}
                          </option>
                        ))}
                      </select>
                    </>
                  )}
                  {mode === 'end' && (
                    <input type="number" inputMode="decimal" min="0" step="0.1" value={form.end_odometer_km} onChange={set('end_odometer_km')} placeholder={`Odometer km${v.is_manual ? ' (optional)' : ''}`} aria-label="Odometer at end" className={inputClass()} required={!v.is_manual} />
                  )}
                  {(mode === 'fuel' || mode?.edit) && (
                    <>
                      <div className="grid grid-cols-2 gap-2">
                        <input type="number" inputMode="decimal" min="0.001" step="0.001" value={form.quantity} onChange={set('quantity')} placeholder={`Amount (${v.fuel_unit})`} aria-label="Amount" className={inputClass()} required />
                        <input type="number" inputMode="decimal" min="0" step="0.01" value={form.unit_price} onChange={set('unit_price')} placeholder="Price per unit ৳" aria-label="Price per unit" className={inputClass()} required />
                      </div>
                      <input type="number" inputMode="decimal" min="0" step="0.1" value={form.odometer_km} onChange={set('odometer_km')} placeholder="Odometer km" aria-label="Odometer" className={inputClass()} required />
                      {mode === 'fuel' && (
                        <>
                          <input value={form.station} onChange={set('station')} placeholder="Station (optional)" aria-label="Station" className={inputClass()} />
                          <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={!!form.is_full_tank} onChange={set('is_full_tank')} /> I filled the tank
                          </label>
                          <label className="block text-xs text-ink/60">
                            Receipt photo (optional)
                            <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" capture="environment" onChange={(e) => setReceipt(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
                          </label>
                        </>
                      )}
                      {form.quantity && form.unit_price && <p className="text-xs text-ink/60">Total {money(Number(form.quantity) * Number(form.unit_price))}</p>}
                    </>
                  )}
                  <FormError message={formError} />
                  <div className="grid grid-cols-2 gap-2">
                    <button type="button" onClick={() => setMode(null)} className="btn-outline py-2.5 text-sm">
                      Cancel
                    </button>
                    <button type="submit" disabled={busy} className="btn-primary py-2.5 text-sm disabled:opacity-50">
                      {busy ? 'Saving…' : 'Save'}
                    </button>
                  </div>
                </form>
              )}
            </section>

            <section className={`${panel} space-y-2 p-4`}>
              <h2 className="font-serif text-xl text-forest">My recent entries</h2>
              {!logs ? (
                <div className="h-20 animate-pulse rounded-xl bg-ink/[0.04]" />
              ) : logs.fuel.length + logs.trips.length === 0 ? (
                <p className="text-sm text-ink/60">Nothing yet.</p>
              ) : (
                <ul className="divide-y divide-ink/[0.07] text-sm">
                  {logs.trips.slice(0, 5).map((t) => (
                    <li key={`t${t.id}`} className={`py-2 ${t.voided ? 'opacity-50' : ''}`}>
                      Trip {fmtDate(t.started_at, true)}
                      <span className="block text-xs text-ink/55">
                        {t.in_progress ? 'on the road' : t.distance_km != null ? km(t.distance_km) : 'ended'}
                        {t.voided ? ` · voided: ${t.void_reason}` : ''}
                      </span>
                    </li>
                  ))}
                  {logs.fuel.slice(0, 5).map((f) => (
                    <li key={`f${f.id}`} className={`flex items-center justify-between gap-2 py-2 ${f.voided ? 'opacity-50' : ''}`}>
                      <span>
                        Fuel {f.quantity} {f.unit} · {money(f.total_cost)}
                        <span className="block text-xs text-ink/55">
                          {fmtDate(f.filled_at, true)} · {km(f.odometer_km)}
                          {f.voided ? ` · voided: ${f.void_reason}` : ''}
                        </span>
                      </span>
                      {f.can_correct && (
                        <button type="button" onClick={() => open({ edit: f }, { quantity: f.quantity, unit_price: f.unit_price, odometer_km: f.odometer_km ?? '' })} className="shrink-0 text-xs font-semibold text-forest hover:underline">
                          Correct
                        </button>
                      )}
                    </li>
                  ))}
                </ul>
              )}
              <p className="text-[11px] text-ink/50">You can correct your own entries for 24 hours. After that, ask a staff member.</p>
            </section>
          </>
        )}
      </div>
    </DashboardShell>
  )
}
