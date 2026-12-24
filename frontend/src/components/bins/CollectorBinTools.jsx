// STEP 15 collector tools inside the Bin Levels page: "Quick update" (one tap, next bin) and
// checking residents' reports at the bin. Residents' names are never shown here.
import { useCallback, useEffect, useState } from 'react'
import { collectorBinReports, collectorReviewBinReport, newUpdateKey, quickUpdateBins, recordBinLevel } from '../../api'
import { FormError, inputClass } from '../AuthLayout'
import { panel } from '../dashboard/DashboardShell'
import { useToast } from '../ui/Toast'
import { ConditionBadge, LevelBar, patchBins, useBinLive } from './binKit'
import { EstimateNote, UpdatedLine, firstError, getPosition } from './monitorKit'

const QUICK = [0, 25, 50, 75, 100]
const away = (m) => (m == null ? '' : m < 1000 ? `${m} m` : `${(m / 1000).toFixed(1)} km`)
// No answer from the server (offline, timeout) or a server error: the value is kept for Retry.
const isNetwork = (err) => !err?.status || err.status >= 500

/**
 * Bins near the collector (or in their area), oldest update first. One tap saves the level and
 * moves to the next. Every update carries a unique key: Retry after a failed request sends the
 * same key, so the server never saves it twice.
 */
export function QuickUpdate({ here }) {
  const toast = useToast()
  const [bins, setBins] = useState(null)
  const [error, setError] = useState('')
  const [index, setIndex] = useState(0)
  const [exact, setExact] = useState('')
  const [pending, setPending] = useState(null) // { binId, level, key, state: 'saving' | 'failed', message }
  const [done, setDone] = useState({})

  const load = useCallback(() => {
    setError('')
    quickUpdateBins(here || {})
      .then((b) => (setBins(b), setIndex(0)))
      .catch((e) => setError(e.message))
  }, [here])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => setBins((list) => patchBins(list, e)))

  const bin = bins?.[index]

  const send = async (p) => {
    setPending({ ...p, state: 'saving' })
    try {
      const r = await recordBinLevel(p.binId, { fill_percentage: p.level, client_key: p.key })
      setPending(null)
      setExact('')
      setDone((d) => ({ ...d, [p.binId]: p.level }))
      setBins((list) => list?.map((b) => (b.id === p.binId ? { ...b, ...r.bin } : b)))
      toast(r.duplicate ? `Already saved: ${p.level}%` : r.applied === false ? 'Saved in the history only: a newer level was already recorded' : `Saved ${p.level}% · next bin`)
      setIndex((i) => i + 1)
    } catch (err) {
      if (isNetwork(err)) setPending({ ...p, state: 'failed', message: err.message })
      else {
        setPending(null)
        toast(firstError(err))
      }
    }
  }
  const save = (level) => send({ binId: bin.id, level, key: newUpdateKey() })

  if (error) return <FormError message={error} />
  if (!bins) return <div className={`${panel} h-[360px] animate-pulse`} aria-busy="true" />
  if (bins.length === 0) return <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{here ? 'No bins in use within 3 km.' : 'No bins in your area. Turn on location to see bins near you.'}</p>

  if (!bin) {
    return (
      <section className={`${panel} space-y-3 p-6 text-center`}>
        <p className="text-3xl" aria-hidden="true">
          ✓
        </p>
        <p className="font-semibold text-forest">All {bins.length} bins done</p>
        <p className="text-sm text-ink/65">{Object.keys(done).length} updated.</p>
        <button type="button" onClick={load} className="btn-primary px-5 py-2.5 text-sm">
          Load the list again
        </button>
      </section>
    )
  }

  const busy = pending?.state === 'saving'
  const failed = pending?.state === 'failed' && pending.binId === bin.id

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between text-xs text-ink/60">
        <span>
          Bin {index + 1} of {bins.length} · oldest update first
        </span>
        <div className="flex gap-3">
          <button type="button" disabled={index === 0 || busy} onClick={() => (setPending(null), setIndex((i) => i - 1))} className="font-semibold text-forest underline disabled:opacity-40">
            Previous
          </button>
          <button type="button" disabled={busy} onClick={() => (setPending(null), setIndex((i) => i + 1))} className="font-semibold text-forest underline disabled:opacity-40">
            Skip
          </button>
        </div>
      </div>
      <section className={`${panel} space-y-3 p-4`} aria-live="polite">
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <p className="text-xs font-semibold text-ink/50">
              {bin.bin_code}
              {bin.distance_m != null && ` · ${away(bin.distance_m)}`}
            </p>
            <h2 className="truncate font-serif text-2xl text-forest">{bin.name || bin.bin_code}</h2>
            <p className="truncate text-sm text-ink/65">{bin.location_text}</p>
          </div>
          <ConditionBadge condition={bin.condition} size="lg" />
        </div>
        <LevelBar bin={bin} large />
        <UpdatedLine bin={bin} />
        <EstimateNote estimate={bin.estimate} compact />
        {bin.waiting_reports_count > 0 && <p className="rounded-xl bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]">! {bin.waiting_reports_count} resident report(s) waiting: see the Reports tab.</p>}
      </section>

      {failed ? (
        <section className="space-y-3 rounded-2xl bg-red-50 p-4 ring-1 ring-red-200" role="alert">
          <p className="text-sm font-semibold text-red-800">Not saved yet: {pending.level}%</p>
          <p className="text-xs text-red-800/80">{pending.message} Your value is kept. Retry is safe: it can never be saved twice.</p>
          <div className="flex gap-2">
            <button type="button" onClick={() => send(pending)} className="btn-primary flex-1 justify-center py-3 text-sm">
              Retry
            </button>
            <button type="button" onClick={() => setPending(null)} className="btn-outline flex-1 justify-center py-3 text-sm">
              Cancel
            </button>
          </div>
        </section>
      ) : (
        <section className={`${panel} space-y-3 p-4`} aria-label="How full is it now?">
          <p className="text-sm font-semibold text-forest">How full is it now?</p>
          <div className="grid grid-cols-5 gap-2">
            {QUICK.map((v) => (
              <button key={v} type="button" disabled={busy} onClick={() => save(v)} className="rounded-2xl bg-white py-5 text-lg font-bold tabular-nums text-forest ring-1 ring-ink/15 transition active:scale-95 enabled:hover:bg-sage-50 disabled:opacity-50" aria-label={`${v} percent full`}>
                {busy && pending.level === v ? '…' : `${v}%`}
              </button>
            ))}
          </div>
          <form
            onSubmit={(e) => {
              e.preventDefault()
              save(Number(exact))
            }}
            className="flex gap-2"
          >
            <input type="number" inputMode="numeric" min={0} max={100} required value={exact} onChange={(e) => setExact(e.target.value)} placeholder="Exact %" aria-label="Exact fill level in percent" className={`${inputClass()} flex-1 py-3 text-base`} />
            <button type="submit" disabled={busy || exact === ''} className="btn-primary px-6 py-3 text-sm disabled:opacity-50">
              Save
            </button>
          </form>
        </section>
      )}
    </div>
  )
}

/** One resident report to check at the bin: confirm (with the real level) or not confirmed. */
function ReportCard({ report, onDone }) {
  const toast = useToast()
  const [mode, setMode] = useState(null) // null | 'confirm' | 'reject'
  const [level, setLevel] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const fill = report.type === 'full' || report.type === 'overflowing'

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const where = await getPosition()
      if (!where) throw new Error('Turn on location: you need to be at the bin to check a report.')
      await collectorReviewBinReport(report.id, mode, { fill_percentage: level === '' ? null : Number(level), note: note.trim() || null, ...where })
      toast(mode === 'confirm' ? 'Report confirmed. The level is saved.' : 'Marked as not confirmed.')
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  const photos = (report.reporters || []).filter((r) => r.photo_url)
  return (
    <li className={`${panel} space-y-3 p-4`}>
      <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0">
          <p className="text-xs font-semibold text-ink/50">
            {report.bin?.bin_code}
            {report.distance_m != null && ` · ${away(report.distance_m)}`}
          </p>
          <p className="truncate font-semibold text-forest">{report.bin?.name || report.bin?.bin_code}</p>
          <p className="truncate text-xs text-ink/60">{report.bin?.location_text}</p>
        </div>
        <span className="inline-flex items-center gap-1 self-start whitespace-nowrap rounded-full bg-[#FDF3E1] px-2.5 py-1 text-[11px] font-semibold text-[#7A4A05] ring-1 ring-[#E9A23B]/60">
          <span aria-hidden="true">!</span>
          {report.review_label}
        </span>
      </div>
      <p className="text-xs text-ink/70">
        {report.reporter_count} {report.reporter_count === 1 ? 'resident' : 'residents'} reported · last real level {report.bin?.fill_percentage == null ? 'none yet' : `${report.bin.fill_percentage}%`}
      </p>
      {report.far_warning && <p className="rounded-lg bg-ink/[0.05] px-2 py-1 text-[11px] text-ink/70">⚑ {report.far_warning}</p>}
      {photos.length > 0 && (
        <div className="flex gap-2 overflow-x-auto">
          {photos.map((p) => (
            <img key={p.id} src={p.photo_url} alt="Resident photo of the bin" className="h-24 w-32 shrink-0 rounded-xl object-cover ring-1 ring-ink/10" />
          ))}
        </div>
      )}
      {(report.reporters || []).filter((r) => r.note).map((r) => (
        <p key={r.id} className="text-xs text-ink/70">
          “{r.note}”
        </p>
      ))}

      {mode ? (
        <form onSubmit={submit} className="space-y-2">
          <label className="block text-xs font-semibold text-ink/70">
            Real level at the bin {mode === 'confirm' && fill ? '*' : '(optional)'}
            <input type="number" inputMode="numeric" min={0} max={100} required={mode === 'confirm' && fill} value={level} onChange={(e) => setLevel(e.target.value)} placeholder="%" className={`${inputClass()} mt-1 py-3 text-base`} />
          </label>
          <label className="block text-xs font-semibold text-ink/70">
            {mode === 'reject' ? 'Why not? * (the resident sees this)' : 'Note (optional)'}
            <input value={note} onChange={(e) => setNote(e.target.value)} required={mode === 'reject'} maxLength={255} className={`${inputClass()} mt-1`} />
          </label>
          <FormError message={error} />
          <div className="flex gap-2">
            <button type="button" onClick={() => setMode(null)} className="btn-outline flex-1 justify-center py-3 text-sm">
              Back
            </button>
            <button type="submit" disabled={busy} className="btn-primary flex-1 justify-center py-3 text-sm disabled:opacity-50">
              {busy ? 'Saving…' : mode === 'confirm' ? 'Confirm' : 'Not confirmed'}
            </button>
          </div>
        </form>
      ) : (
        <div className="flex gap-2">
          <button type="button" onClick={() => setMode('confirm')} className="btn-primary flex-1 justify-center py-3 text-sm">
            Confirm
          </button>
          <button type="button" onClick={() => setMode('reject')} className="btn-outline flex-1 justify-center py-3 text-sm">
            Not confirmed
          </button>
        </div>
      )}
    </li>
  )
}

/** Residents' reports waiting for a check, nearest first. Live: a new report shows up at once. */
export function ReportChecks({ here }) {
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const load = useCallback(() => {
    collectorBinReports(here || {})
      .then((r) => (setRows(r), setError('')))
      .catch((e) => setError(e.message))
  }, [here])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => {
    if (e.parts?.includes('report') || e.parts?.includes('problem')) load()
  })

  if (error) return <FormError message={error} />
  if (!rows) return <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
  if (rows.length === 0) return <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No resident reports waiting. Thank you!</p>
  return (
    <div className="space-y-2">
      <p className="text-xs text-ink/60">Check at the bin, then confirm with the real level or mark as not confirmed. Your location is checked (within 200 m).</p>
      <ul className="space-y-2">
        {rows.map((r) => (
          <ReportCard key={r.id} report={r} onDone={load} />
        ))}
      </ul>
    </div>
  )
}
