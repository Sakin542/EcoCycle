import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, publicBin, publicBins, reportBin } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BinsMap, ConditionBadge } from '../components/bins/binKit'
import { PhotoInput, RESIDENT_TYPES, firstError, getPosition } from '../components/bins/monitorKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { useLiveVersion } from '../live'

const distance = (m) => (m == null ? null : m < 1000 ? `${m} m away` : `${(m / 1000).toFixed(1)} km away`)

/** Report one bin: what is wrong, a photo (required for full / overflowing), a note, optional location. */
function ReportForm({ binId, onBack }) {
  const toast = useToast()
  // Live: a report sent from another tab, or a change to this bin, shows here at once.
  const mine = useLiveVersion(['bin-reports'])
  const binChanged = useLiveVersion(['public-bins'], { staff: true, id: binId })
  const [bin, setBin] = useState(null)
  const [error, setError] = useState('')
  const [type, setType] = useState('full')
  const [note, setNote] = useState('')
  const [photo, setPhoto] = useState(null)
  const [share, setShare] = useState(false)
  const [busy, setBusy] = useState(false)
  const [sent, setSent] = useState(null)

  useEffect(() => {
    publicBin(binId)
      .then((b) => (setBin(b), setError('')))
      .catch((e) => setError(e.status === 404 ? 'This bin is not in use any more.' : e.message))
  }, [binId, mine, binChanged])

  const chosen = RESIDENT_TYPES.find((t) => t.value === type)
  const already = bin?.my_open_report_types?.includes(type)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const where = share ? await getPosition() : null
      if (share && !where) toast('Location was not available, so the report is sent without it.')
      const r = await reportBin(binId, { type, note: note.trim() || null, ...(where || {}) }, photo)
      setSent(r)
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  if (error && !bin) return <FormError message={error} />
  if (!bin) return <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" />

  if (sent) {
    return (
      <section className={`${panel} space-y-3 p-6 text-center`} aria-live="polite">
        <p className="text-4xl" aria-hidden="true">
          ✓
        </p>
        <h2 className="font-serif text-2xl text-forest">Thank you</h2>
        <p className="text-sm text-ink/70">
          {sent.people_reported > 1 ? `${sent.people_reported} people reported this bin. ` : ''}
          A collector or staff member will check it. You will see the result under My bin reports.
        </p>
        <div className="flex flex-wrap justify-center gap-2">
          <Link to="/dashboard/bin-reports" className="btn-primary px-5 py-2.5 text-sm">
            My bin reports
          </Link>
          <button type="button" onClick={onBack} className="btn-outline px-5 py-2.5 text-sm">
            Back to bins
          </button>
        </div>
      </section>
    )
  }

  return (
    <div className="space-y-3">
      <button type="button" onClick={onBack} className="text-xs font-semibold text-forest underline">
        ← All bins
      </button>
      <section className={`${panel} space-y-2 p-4`}>
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <p className="text-xs font-semibold text-ink/50">
              {bin.bin_code} · {bin.bin_type_label}
              {bin.category ? ` · ${bin.category.name}` : ''}
            </p>
            <h1 className="font-serif text-2xl text-forest">{bin.name || bin.bin_code}</h1>
            <p className="text-sm text-ink/65">{bin.location_text}</p>
          </div>
          <span className="shrink-0"><ConditionBadge condition={bin.condition} /></span>
        </div>
      </section>

      <form onSubmit={submit} className={`${panel} space-y-4 p-4`} aria-label="Report this bin">
        <fieldset>
          <legend className="mb-2 text-sm font-semibold text-forest">What is wrong?</legend>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
            {RESIDENT_TYPES.map((t) => (
              <label key={t.value} className={`flex cursor-pointer flex-col items-center justify-center rounded-xl px-2 py-3 text-center text-sm font-semibold ring-1 transition ${type === t.value ? 'bg-forest text-white ring-forest' : 'bg-white ring-ink/15 hover:bg-sage-50'}`}>
                <input type="radio" name="type" value={t.value} checked={type === t.value} onChange={() => setType(t.value)} className="sr-only" />
                <span aria-hidden="true" className="text-lg leading-none">
                  {t.icon}
                </span>
                <span className="mt-1">{t.label}</span>
                <span className={`text-[10px] font-normal ${type === t.value ? 'text-white/80' : 'text-ink/55'}`}>{t.hint}</span>
              </label>
            ))}
          </div>
        </fieldset>
        {already && <p className="rounded-xl bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]">You already reported this. You will see the result under My bin reports.</p>}
        <PhotoInput file={photo} onChange={setPhoto} required={chosen?.photo} label="Photo of the bin" />
        <label className="block text-xs font-semibold text-ink/70">
          Note (optional)
          <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={2} maxLength={1000} placeholder="e.g. Bags left next to it since the morning" className={`${inputClass()} mt-1`} />
        </label>
        <label className="flex items-start gap-2 text-xs text-ink/70">
          <input type="checkbox" checked={share} onChange={(e) => setShare(e.target.checked)} className="mt-0.5" />
          <span>
            Share my location with this report (optional). It helps staff check the right bin. Your photo&apos;s own location data is always removed.
          </span>
        </label>
        <FormError message={error} />
        <button type="submit" disabled={busy || already || (chosen?.photo && !photo)} className="btn-primary w-full justify-center py-3 text-base disabled:opacity-50">
          {busy ? 'Sending…' : chosen?.photo && !photo ? 'Add a photo to send' : 'Send report'}
        </button>
        <p className="text-center text-[11px] text-ink/55">Your report does not change the bin&apos;s level. A collector or staff member checks it first.</p>
      </form>
    </div>
  )
}

/** /dashboard/bins (STEP 15): public bins near the resident, as a list and a map. */
export default function ResidentBins() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.report')
  const [here, setHere] = useState(undefined) // undefined = asking, null = no location
  const [area, setArea] = useState('')
  const [term, setTerm] = useState('')
  const [bins, setBins] = useState(null)
  const [error, setError] = useState('')
  const [view, setView] = useState('list')
  const [openId, setOpenId] = useState(null)
  const version = useLiveVersion(['public-bins'], { staff: true })

  useEffect(() => {
    if (can && !isDemoMode) getPosition().then(setHere)
  }, [can])
  useEffect(() => {
    const t = setTimeout(() => setTerm(area.trim()), 300)
    return () => clearTimeout(t)
  }, [area])

  const load = useCallback(() => {
    if (!can || isDemoMode || here === undefined) return
    const params = term ? { area: term } : here ? { ...here } : {}
    publicBins(params)
      .then((b) => (setBins(b), setError('')))
      .catch((e) => setError(e.message))
  }, [can, here, term])
  useEffect(() => {
    load()
  }, [load, version])

  return (
    <DashboardShell active="Report a Bin">
      {!can ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for residents.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Bins need the EcoCycle API.</p>
      ) : openId ? (
        <div className="mx-auto max-w-xl">
          <ReportForm binId={openId} onBack={() => (setOpenId(null), load())} />
        </div>
      ) : (
        <div className="mx-auto max-w-5xl space-y-3">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h1 className="font-serif text-3xl text-forest">Bins near you</h1>
              <p className="text-sm text-ink/70">Is a bin full, overflowing or broken? Tap it and tell us. A collector checks every report.</p>
            </div>
            <Link to="/dashboard/bin-reports" className="btn-outline px-4 py-2 text-sm">
              My bin reports
            </Link>
          </div>
          <div className="flex flex-wrap gap-2">
            <input value={area} onChange={(e) => setArea(e.target.value)} placeholder="Search an area, street or bin code" aria-label="Search bins" className={`${inputClass()} min-w-0 flex-1 py-2.5`} />
            <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="View">
              {[
                ['list', 'List'],
                ['map', 'Map'],
              ].map(([v, l]) => (
                <button key={v} type="button" role="tab" aria-selected={view === v} onClick={() => setView(v)} className={`rounded-full px-4 py-1.5 text-sm font-semibold ${view === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                  {l}
                </button>
              ))}
            </div>
          </div>
          {here === null && !term && <p className="text-xs text-ink/60">Location is off, so these are all public bins. Turn on location, or search an area, to see the nearest first.</p>}
          {error ? (
            <FormError message={error} />
          ) : !bins ? (
            <div className={`${panel} h-[320px] animate-pulse`} aria-busy="true" />
          ) : bins.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{term ? 'No public bins match.' : 'No public bins near you yet.'}</p>
          ) : view === 'map' ? (
            <div className={`${panel} h-[60vh] min-h-[360px] overflow-hidden p-0`}>
              <BinsMap bins={bins} onSelect={setOpenId} focus={here && !term ? here : null} />
            </div>
          ) : (
            <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              {bins.map((b) => (
                <li key={b.id} className="min-w-0">
                  <button type="button" onClick={() => setOpenId(b.id)} className={`${panel} flex w-full min-w-0 items-start justify-between gap-2 p-4 text-left transition active:scale-[0.99]`}>
                    <div className="min-w-0 flex-1">
                      <p className="text-xs font-semibold text-ink/50">
                        {b.bin_code}
                        {distance(b.distance_m) && ` · ${distance(b.distance_m)}`}
                      </p>
                      <p className="truncate font-semibold text-forest">{b.name || b.bin_code}</p>
                      <p className="line-clamp-2 text-xs text-ink/60 sm:line-clamp-1" title={b.location_text}>{b.location_text}</p>
                      <p className="mt-1 text-[11px] text-ink/55">
                        {b.bin_type_label}
                        {b.category ? ` · ${b.category.name}` : ''}
                      </p>
                    </div>
                    <span className="shrink-0"><ConditionBadge condition={b.condition} /></span>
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
