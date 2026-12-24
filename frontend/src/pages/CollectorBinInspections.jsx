import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { collectorBinInspections, collectorCompleteInspection, collectorSkipInspection, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { useBinLive } from '../components/bins/binKit'
import { CHECKLIST, PhotoInput, RESULTS, firstError } from '../components/bins/monitorKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const QUICK = [0, 25, 50, 75, 100]
const fmtDay = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })

/** One inspection: the level (a normal reading), six checks, the result, notes and a photo. */
function InspectionForm({ inspection, onDone, onBack }) {
  const toast = useToast()
  const [level, setLevel] = useState('')
  const [checks, setChecks] = useState(Object.fromEntries(CHECKLIST.map(([k]) => [k, 'ok'])))
  const [result, setResult] = useState('good')
  const [notes, setNotes] = useState('')
  const [photo, setPhoto] = useState(null)
  const [skipping, setSkipping] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const run = async (work, message) => {
    setBusy(true)
    setError('')
    try {
      await work()
      toast(message)
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  const submit = (e) => {
    e.preventDefault()
    if (skipping) return run(() => collectorSkipInspection(inspection.id, notes.trim()), 'Inspection skipped')
    return run(() => collectorCompleteInspection(inspection.id, { fill_percentage: Number(level), checklist: checks, result, notes: notes.trim() || null }, photo), 'Inspection saved')
  }
  const bin = inspection.bin

  return (
    <form onSubmit={submit} className="space-y-3" aria-label={`Inspect ${bin?.bin_code}`}>
      <button type="button" onClick={onBack} className="text-xs font-semibold text-forest underline">
        ← All inspections
      </button>
      <section className={`${panel} space-y-1 p-4`}>
        <p className="text-xs font-semibold text-ink/50">
          {bin?.bin_code} · due {fmtDay(inspection.due_on)} {inspection.overdue && <span className="font-bold text-red-700">· overdue</span>}
        </p>
        <h1 className="font-serif text-2xl text-forest">{bin?.name || bin?.bin_code}</h1>
        <p className="text-sm text-ink/65">{bin?.location_text}</p>
        {bin && (
          <a href={`https://www.google.com/maps/dir/?api=1&destination=${bin.latitude},${bin.longitude}`} target="_blank" rel="noopener noreferrer" className="inline-block pt-1 text-xs font-semibold text-forest underline">
            Navigate to the bin
          </a>
        )}
      </section>

      {skipping ? (
        <section className={`${panel} space-y-2 p-4`}>
          <label className="block text-sm font-semibold text-forest">
            Why skip it? *
            <input value={notes} onChange={(e) => setNotes(e.target.value)} required maxLength={255} placeholder="e.g. Road closed for repairs" className={`${inputClass()} mt-1`} />
          </label>
          <p className="text-[11px] text-ink/55">The next inspection is counted from today.</p>
        </section>
      ) : (
        <>
          <section className={`${panel} space-y-2 p-4`}>
            <p className="text-sm font-semibold text-forest">How full is it? *</p>
            <div className="grid grid-cols-5 gap-2">
              {QUICK.map((v) => (
                <button key={v} type="button" onClick={() => setLevel(String(v))} aria-pressed={level === String(v)} className={`rounded-2xl py-4 text-base font-bold tabular-nums ring-1 transition active:scale-95 ${level === String(v) ? 'bg-forest text-white ring-forest' : 'bg-white text-forest ring-ink/15'}`}>
                  {v}%
                </button>
              ))}
            </div>
            <input type="number" inputMode="numeric" min={0} max={100} required value={level} onChange={(e) => setLevel(e.target.value)} placeholder="Exact %" aria-label="Fill level in percent" className={`${inputClass()} py-3 text-base`} />
            <p className="text-[11px] text-ink/55">Saved as a normal reading.</p>
          </section>
          <section className={`${panel} space-y-2 p-4`}>
            <p className="text-sm font-semibold text-forest">Checklist</p>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
              {CHECKLIST.map(([k, label]) => (
                <button key={k} type="button" onClick={() => setChecks((c) => ({ ...c, [k]: c[k] === 'ok' ? 'problem' : 'ok' }))} aria-pressed={checks[k] === 'problem'} className={`flex items-center justify-between rounded-xl px-3 py-3 text-sm font-semibold ring-1 ${checks[k] === 'ok' ? 'bg-[#E3EED8] text-[#2F6B2A] ring-[#2F6B2A]/25' : 'bg-red-50 text-red-800 ring-red-300'}`}>
                  {label}
                  <span>{checks[k] === 'ok' ? '✓ OK' : '✕ Problem'}</span>
                </button>
              ))}
            </div>
          </section>
          <section className={`${panel} space-y-2 p-4`}>
            <p className="text-sm font-semibold text-forest">Result *</p>
            <div className="grid grid-cols-3 gap-2">
              {RESULTS.map(([v, label, icon]) => (
                <label key={v} className={`flex cursor-pointer flex-col items-center rounded-xl px-2 py-3 text-center text-xs font-semibold ring-1 ${result === v ? 'bg-forest text-white ring-forest' : 'bg-white ring-ink/15'}`}>
                  <input type="radio" name="result" value={v} checked={result === v} onChange={() => setResult(v)} className="sr-only" />
                  <span aria-hidden="true" className="text-lg">
                    {icon}
                  </span>
                  {label}
                </label>
              ))}
            </div>
            {result === 'needs_repair' && <p className="text-[11px] text-ink/60">A problem report is opened for staff.</p>}
            {result === 'needs_cleaning' && <p className="text-[11px] text-ink/60">Staff get a suggestion to schedule a cleaning job.</p>}
            <label className="block text-xs font-semibold text-ink/70">
              Notes {result === 'good' ? '(optional)' : '*'}
              <textarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={2} maxLength={1000} required={result !== 'good'} className={`${inputClass()} mt-1`} />
            </label>
            <PhotoInput file={photo} onChange={setPhoto} />
          </section>
        </>
      )}
      <FormError message={error} />
      <div className="flex gap-2">
        <button type="button" onClick={() => (setSkipping((s) => !s), setNotes(''))} className="btn-outline flex-1 justify-center py-3 text-sm">
          {skipping ? 'Inspect instead' : 'Skip'}
        </button>
        <button type="submit" disabled={busy || (!skipping && level === '')} className="btn-primary flex-1 justify-center py-3 text-sm disabled:opacity-50">
          {busy ? 'Saving…' : skipping ? 'Skip inspection' : 'Save inspection'}
        </button>
      </div>
    </form>
  )
}

/** /collector/bin-inspections (STEP 15): my due and overdue bin inspections. */
export default function CollectorBinInspections() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.update-level')
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [open, setOpen] = useState(null)

  const load = useCallback(() => {
    if (!can || isDemoMode) return
    collectorBinInspections()
      .then((r) => (setRows(r), setError('')))
      .catch((e) => setError(e.message))
  }, [can])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => {
    if (e.parts?.includes('inspection')) load()
  })

  const overdue = rows?.filter((r) => r.overdue) ?? []
  const due = rows?.filter((r) => !r.overdue) ?? []

  return (
    <DashboardShell active="Bin Inspections">
      {!can ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Inspections need the EcoCycle API.</p>
      ) : open ? (
        <div className="mx-auto max-w-xl">
          <InspectionForm inspection={open} onBack={() => setOpen(null)} onDone={() => (setOpen(null), load())} />
        </div>
      ) : (
        <div className="mx-auto max-w-xl space-y-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Bin inspections</h1>
            <p className="text-sm text-ink/70">Inspections due for you (and ones without a collector). Overdue first.</p>
            <Link to="/collector/smart-bins" className="mt-1 inline-block text-xs font-semibold text-forest underline">
              ← Bin levels
            </Link>
          </div>
          {error ? (
            <FormError message={error} />
          ) : !rows ? (
            <div className={`${panel} h-[260px] animate-pulse`} aria-busy="true" />
          ) : rows.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No inspections due. 🎉</p>
          ) : (
            [
              ['Overdue', overdue],
              ['Due', due],
            ]
              .filter(([, list]) => list.length)
              .map(([title, list]) => (
                <section key={title} className="space-y-2">
                  <h2 className={`text-xs font-bold uppercase tracking-wide ${title === 'Overdue' ? 'text-red-700' : 'text-ink/55'}`}>
                    {title} ({list.length})
                  </h2>
                  <ul className="space-y-2">
                    {list.map((i) => (
                      <li key={i.id}>
                        <button type="button" onClick={() => setOpen(i)} className={`${panel} flex w-full items-center justify-between gap-3 p-4 text-left transition active:scale-[0.99]`}>
                          <div className="min-w-0">
                            <p className="text-xs font-semibold text-ink/50">
                              {i.bin?.bin_code} · every {i.every_days} days
                            </p>
                            <p className="truncate font-semibold text-forest">{i.bin?.name || i.bin?.bin_code}</p>
                            <p className="truncate text-xs text-ink/60">{i.bin?.location_text}</p>
                          </div>
                          <span className={`whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${i.overdue ? 'bg-red-50 text-red-800 ring-1 ring-red-300' : 'bg-ink/[0.06] text-ink/75'}`}>
                            {i.overdue ? '⚠ ' : ''}
                            {fmtDay(i.due_on)}
                          </span>
                        </button>
                      </li>
                    ))}
                  </ul>
                </section>
              ))
          )}
        </div>
      )}
    </DashboardShell>
  )
}
