import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { collectorNearbyBins, collectorSmartBin, collectorSmartBins, isDemoMode, markBinEmptied, recordBinLevel, reportBinProblem } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BinStatusBadge, ConditionBadge, LastUpdated, LevelBar, PROBLEM_TYPES, fmtWhen, patchBins, useBinLive } from '../components/bins/binKit'
import { QuickUpdate, ReportChecks } from '../components/bins/CollectorBinTools'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const firstError = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'
const QUICK = [0, 25, 50, 75, 100]

const position = () =>
  new Promise((resolve) => {
    if (!navigator.geolocation) return resolve(null)
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ latitude: Number(p.coords.latitude.toFixed(7)), longitude: Number(p.coords.longitude.toFixed(7)) }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    )
  })

function ProblemForm({ bin, onDone, onCancel }) {
  const toast = useToast()
  const [type, setType] = useState('damaged')
  const [text, setText] = useState('')
  const [photo, setPhoto] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const r = await reportBinProblem(bin.id, { type, description: text || null }, photo)
      toast(r.created === false ? 'Already reported: staff are on it.' : 'Problem reported. Thank you.')
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={submit} className="space-y-3 rounded-2xl bg-white/80 p-4 ring-1 ring-ink/10" aria-label="Report a problem">
      <p className="text-sm font-semibold text-forest">What is wrong?</p>
      <div className="grid grid-cols-2 gap-2">
        {PROBLEM_TYPES.map(([v, l]) => (
          <label key={v} className={`flex cursor-pointer items-center justify-center rounded-xl px-3 py-3 text-sm font-semibold ring-1 ${type === v ? 'bg-forest text-white ring-forest' : 'bg-white ring-ink/15'}`}>
            <input type="radio" name="problem" value={v} checked={type === v} onChange={() => setType(v)} className="sr-only" />
            {l}
          </label>
        ))}
      </div>
      <textarea value={text} onChange={(e) => setText(e.target.value)} rows={2} maxLength={1000} required={type === 'other'} placeholder={type === 'other' ? 'Describe the problem *' : 'Details (optional)'} aria-label="Details" className={inputClass()} />
      <label className="block text-xs font-semibold text-ink/70">
        Photo (optional)
        <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
      </label>
      <FormError message={error} />
      <div className="flex gap-2">
        <button type="button" onClick={onCancel} className="btn-outline flex-1 justify-center py-3 text-sm">
          Back
        </button>
        <button type="submit" disabled={busy || (type === 'other' && !text.trim())} className="btn-primary flex-1 justify-center py-3 text-sm disabled:opacity-50">
          {busy ? 'Sending…' : 'Send report'}
        </button>
      </div>
    </form>
  )
}

/** One bin, big buttons: 0 / 25 / 50 / 75 / 100 %, an exact number, emptied, report a problem. */
function BinPanel({ id, onBack }) {
  const toast = useToast()
  const [bin, setBin] = useState(null)
  const [error, setError] = useState('')
  const [exact, setExact] = useState('')
  const [busy, setBusy] = useState(false)
  const [reporting, setReporting] = useState(false)

  const load = useCallback(() => collectorSmartBin(id).then((b) => (setBin(b), setError(''))).catch((e) => setError(e.status === 404 ? 'This bin is not in use any more.' : e.message)), [id])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => {
    if (e.bin_id === id) load()
  })

  const send = async (work, message) => {
    setBusy(true)
    try {
      const r = await work()
      toast(r.applied === false ? 'Saved in the history only: a newer level was already recorded' : message)
      setExact('')
      load()
    } catch (err) {
      toast(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  if (error) return <FormError message={error} />
  if (!bin) return <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" />

  return (
    <div className="space-y-3">
      <button type="button" onClick={onBack} className="text-xs font-semibold text-forest underline">
        ← All bins
      </button>
      <section className={`${panel} space-y-3 p-4`}>
        <div className="flex items-start justify-between gap-2">
          <div>
            <p className="text-xs font-semibold text-ink/50">
              {bin.bin_code} · {bin.bin_type_label} · {bin.capacity_litres} L
            </p>
            <h1 className="font-serif text-2xl text-forest">{bin.name || bin.bin_code}</h1>
            <p className="text-sm text-ink/65">{bin.location_text}</p>
          </div>
          <ConditionBadge condition={bin.condition} size="lg" />
        </div>
        <LevelBar bin={bin} large />
        <div className="flex flex-wrap items-center justify-between gap-2">
          <LastUpdated bin={bin} />
          {bin.status !== 'active' && <BinStatusBadge status={bin.status} label={bin.status_label} />}
        </div>
        <a href={`https://www.google.com/maps/dir/?api=1&destination=${bin.latitude},${bin.longitude}`} target="_blank" rel="noopener noreferrer" className="btn-outline w-full justify-center py-2.5 text-sm">
          Navigate to the bin
        </a>
      </section>

      {reporting ? (
        <ProblemForm bin={bin} onCancel={() => setReporting(false)} onDone={() => (setReporting(false), load())} />
      ) : (
        <section className={`${panel} space-y-3 p-4`} aria-label="Record the fill level">
          <p className="text-sm font-semibold text-forest">How full is it now?</p>
          <div className="grid grid-cols-5 gap-2">
            {QUICK.map((v) => (
              <button key={v} type="button" disabled={busy} onClick={() => send(() => recordBinLevel(bin.id, { fill_percentage: v }), `Saved: ${v}%`)} className="rounded-2xl bg-white py-5 text-lg font-bold tabular-nums text-forest ring-1 ring-ink/15 transition active:scale-95 enabled:hover:bg-sage-50 disabled:opacity-50" aria-label={`${v} percent full`}>
                {v}%
              </button>
            ))}
          </div>
          <form
            onSubmit={(e) => {
              e.preventDefault()
              send(() => recordBinLevel(bin.id, { fill_percentage: Number(exact) }), `Saved: ${exact}%`)
            }}
            className="flex gap-2"
          >
            <input type="number" inputMode="numeric" min={0} max={100} required value={exact} onChange={(e) => setExact(e.target.value)} placeholder="Exact %" aria-label="Exact fill level in percent" className={`${inputClass()} flex-1 py-3 text-base`} />
            <button type="submit" disabled={busy || exact === ''} className="btn-primary px-6 py-3 text-sm disabled:opacity-50">
              Save
            </button>
          </form>
          <button type="button" disabled={busy} onClick={() => send(() => markBinEmptied(bin.id), 'Marked as emptied')} className="btn-primary w-full justify-center py-4 text-base disabled:opacity-50">
            I emptied it
          </button>
          <button type="button" onClick={() => setReporting(true)} className="w-full rounded-full py-3 text-sm font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
            Report a problem
          </button>
        </section>
      )}

      {(bin.open_problems?.length > 0 || bin.recent_readings?.length > 0) && (
        <section className={`${panel} space-y-2 p-4 text-sm`}>
          {bin.open_problems?.map((p) => (
            <p key={p.id} className="rounded-xl bg-red-50 px-3 py-2 text-xs text-red-800">
              ⚑ {p.type_label} · {p.status_label}
              {p.description ? ` · ${p.description}` : ''}
            </p>
          ))}
          {bin.recent_readings?.length > 0 && (
            <>
              <p className="pt-1 text-xs font-semibold text-ink/60">Recent levels</p>
              <ul className="space-y-1">
                {bin.recent_readings.map((r) => (
                  <li key={r.id} className="flex justify-between text-xs text-ink/70">
                    <span>
                      {r.source === 'emptied' ? 'Emptied' : `${r.fill_percentage}%`} · {r.recorded_by}
                    </span>
                    <span>{fmtWhen(r.recorded_at)}</span>
                  </li>
                ))}
              </ul>
            </>
          )}
        </section>
      )}
    </div>
  )
}

/**
 * /collector/smart-bins (STEP 14): bins near the collector or by search; record levels, emptied, problems.
 * STEP 15 adds two tabs: Quick update (oldest update first, one tap per bin) and residents' reports to check.
 */
export default function CollectorSmartBins() {
  const { user } = useAuth()
  const canWork = hasPermission(user, 'smart-bins.update-level')
  const [mode, setMode] = useState('nearby') // nearby | all | quick | reports
  const [here, setHere] = useState(undefined) // undefined = asking, null = no location
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [needs, setNeeds] = useState(false)
  const [bins, setBins] = useState(null)
  const [error, setError] = useState('')
  const [openId, setOpenId] = useState(null)

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => {
    if (mode !== 'all' && here === undefined) position().then((p) => (setHere(p), p || mode !== 'nearby' || setMode('all')))
  }, [mode, here])

  const load = useCallback(() => {
    if (isDemoMode || !canWork || mode === 'quick' || mode === 'reports') return
    if (mode === 'nearby' && !here) return
    setError('')
    const req = mode === 'nearby' ? collectorNearbyBins({ ...here, radius_km: 3 }) : collectorSmartBins({ search: term, needs_emptying: needs ? 1 : undefined, per_page: 50 }).then((r) => r.data)
    req.then(setBins).catch((e) => setError(e.message))
  }, [mode, here, term, needs, canWork])
  useEffect(() => {
    setBins(null)
    load()
  }, [load])
  useBinLive((e) => setBins((list) => patchBins(list, e)))

  return (
    <DashboardShell active="Bin Levels">
      {!canWork ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Smart bins need the EcoCycle API.</p>
      ) : openId ? (
        <div className="mx-auto max-w-xl">
          <BinPanel id={openId} onBack={() => (setOpenId(null), load())} />
        </div>
      ) : (
        <div className="mx-auto max-w-xl space-y-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Smart bins</h1>
            <p className="text-sm text-ink/70">Tap a bin, then tap how full it is. Changes show up for everyone straight away.</p>
            <Link to="/collector/bin-inspections" className="mt-1 inline-block text-xs font-semibold text-forest underline">
              My bin inspections →
            </Link>
          </div>
          <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which bins">
            {[
              ['nearby', 'Near me'],
              ['all', 'Search'],
              ['quick', 'Quick update'],
              ['reports', 'Reports'],
            ].map(([v, l]) => (
              <button key={v} type="button" role="tab" aria-selected={mode === v} onClick={() => setMode(v)} className={`flex-1 whitespace-nowrap rounded-full px-1 py-2 text-xs font-semibold sm:text-sm ${mode === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
              </button>
            ))}
          </div>
          {mode === 'all' && (
            <div className="flex gap-2">
              <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Code, name or place" aria-label="Search bins" className={`${inputClass()} flex-1 py-3`} />
              <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
                <input type="checkbox" checked={needs} onChange={(e) => setNeeds(e.target.checked)} /> Needs emptying
              </label>
            </div>
          )}
          {mode === 'nearby' && here === null && <p className="text-xs text-ink/60">Location is off, so here is the full list. Turn on location to see the nearest bins first.</p>}
          {(mode === 'quick' || mode === 'reports') && here === null && <p className="text-xs text-ink/60">Location is off: {mode === 'quick' ? 'showing bins in your service area' : 'turn it on to confirm reports at the bin'}.</p>}
          {mode === 'quick' || mode === 'reports' ? (
            here === undefined ? (
              <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
            ) : mode === 'quick' ? (
              <QuickUpdate here={here} />
            ) : (
              <ReportChecks here={here} />
            )
          ) : error ? (
            <FormError message={error} />
          ) : (mode === 'nearby' && here === undefined) || !bins ? (
            <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
          ) : bins.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{mode === 'nearby' ? 'No bins within 3 km.' : 'No bins match.'}</p>
          ) : (
            <ul className="space-y-2">
              {bins.map((b) => (
                <li key={b.id}>
                  <button type="button" onClick={() => setOpenId(b.id)} className={`${panel} w-full space-y-2 p-4 text-left transition active:scale-[0.99]`}>
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="text-xs font-semibold text-ink/50">
                          {b.bin_code}
                          {b.distance_m != null && ` · ${b.distance_m < 1000 ? `${b.distance_m} m` : `${(b.distance_m / 1000).toFixed(1)} km`}`}
                        </p>
                        <p className="truncate font-semibold text-forest">{b.name || b.bin_code}</p>
                        <p className="truncate text-xs text-ink/60">{b.location_text}</p>
                      </div>
                      <ConditionBadge condition={b.condition} />
                    </div>
                    <LevelBar bin={b} />
                    <LastUpdated bin={b} className="text-[11px] text-ink/55" />
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
