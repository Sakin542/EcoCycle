// Shared pieces for report verification and cleanup (STEP 09). Values match the
// backend enums: ReportVerificationStatus, CleanupAssignmentStatus, CompletionReviewStatus.
import { useEffect, useMemo, useRef, useState } from 'react'
import { formatDate } from '../reports/reportKit'

export const VERIFICATION_STATUSES = [
  ['pending', 'Pending verification'],
  ['under_review', 'Under review'],
  ['needs_more_evidence', 'Needs more evidence'],
  ['approved', 'Approved'],
  ['rejected', 'Rejected'],
  ['duplicate', 'Duplicate'],
]

const verificationTone = {
  pending: 'bg-[#E4E3F1] text-[#433E7A]',
  under_review: 'bg-[#F8E5CF] text-[#8A4B0F]',
  needs_more_evidence: 'bg-[#FCEFD9] text-[#6E3B08] ring-1 ring-[#E9A23B]/50',
  approved: 'bg-forest text-white',
  rejected: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  duplicate: 'bg-ink/[0.08] text-ink/70',
}

export function VerificationBadge({ status, label }) {
  return (
    <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${verificationTone[status] ?? verificationTone.duplicate}`}>
      {label ?? VERIFICATION_STATUSES.find(([v]) => v === status)?.[1] ?? status}
    </span>
  )
}

export const CLEANUP_STATUSES = [
  ['pending_assignment', 'Pending assignment'],
  ['assigned', 'Assigned'],
  ['scheduled', 'Scheduled'],
  ['in_progress', 'In progress'],
  ['completed', 'Completed'],
  ['cancelled', 'Cancelled'],
  ['reassigned', 'Reassigned'],
]

const cleanupTone = {
  pending_assignment: 'bg-[#E4E3F1] text-[#433E7A]',
  assigned: 'bg-[#EEF0D9] text-[#55611B]',
  scheduled: 'bg-[#DCEBF0] text-[#1E5B6E]',
  in_progress: 'bg-[#E3EED8] text-[#2F6B2A]',
  completed: 'bg-forest text-white',
  cancelled: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  reassigned: 'bg-ink/[0.08] text-ink/70',
}

export function CleanupBadge({ status, label }) {
  return (
    <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${cleanupTone[status] ?? cleanupTone.reassigned}`}>
      {label ?? CLEANUP_STATUSES.find(([v]) => v === status)?.[1] ?? status}
    </span>
  )
}

const reviewTone = {
  awaiting_review: 'bg-[#FCEFD9] text-[#6E3B08]',
  completion_approved: 'bg-forest text-white',
  completion_rejected: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  evidence_required: 'bg-[#F8E5CF] text-[#8A4B0F]',
}

export function ReviewBadge({ review }) {
  if (!review) return null
  return (
    <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${reviewTone[review.status] ?? ''}`}>{review.status_label}</span>
  )
}

/** "2 Mar 2026, 09:00" for an ISO string, in local time. */
export const formatDateTime = (iso) => formatDate(iso, true)

/** Value for <input type="datetime-local"> from an ISO string, and back. */
export const toLocalInput = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
export const fromLocalInput = (value) => (value ? new Date(value).toISOString() : null)

export const errorText = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'

function PhotoMeta({ photo }) {
  return (
    <div className="space-y-0.5 px-2 py-1.5 text-[11px] leading-snug text-ink/60">
      <p>
        Uploaded {formatDateTime(photo.uploaded_at)}
        {photo.uploaded_by ? ` · ${photo.uploaded_by.name}` : ''}
      </p>
      {photo.captured_at && <p>Taken {formatDateTime(photo.captured_at)}</p>}
      {photo.latitude != null && (
        <p className="tabular-nums">
          {photo.latitude.toFixed(5)}, {photo.longitude.toFixed(5)}
        </p>
      )}
      {photo.description && <p className="text-ink/75">{photo.description}</p>}
    </div>
  )
}

function Gallery({ title, photos, onRemove, tone }) {
  return (
    <section className="min-w-0" aria-label={title}>
      <h4 className={`mb-2 flex items-center gap-2 text-sm font-semibold ${tone}`}>
        {title} <span className="rounded-full bg-ink/[0.06] px-2 py-0.5 text-[11px] text-ink/60">{photos.length}</span>
      </h4>
      {photos.length === 0 ? (
        <p className="grid h-28 place-items-center rounded-xl bg-ink/[0.03] text-xs text-ink/50 ring-1 ring-dashed ring-ink/10">No photos yet</p>
      ) : (
        <ul className="grid grid-cols-2 gap-2">
          {photos.map((photo, i) => (
            <li key={photo.id} className="overflow-hidden rounded-xl bg-white ring-1 ring-ink/10">
              {photo.url ? (
                <a href={photo.url} target="_blank" rel="noreferrer" className="block focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-leaf/30">
                  <img src={photo.url} alt={`${title} photo ${i + 1}`} className="aspect-[4/3] w-full object-cover" loading="lazy" />
                </a>
              ) : (
                <div className="grid aspect-[4/3] place-items-center bg-ink/[0.04] text-xs text-ink/50">Photo unavailable</div>
              )}
              <PhotoMeta photo={photo} />
              {onRemove && photo.can_delete && (
                <button type="button" onClick={() => onRemove(photo)} className="mx-2 mb-2 text-[11px] font-semibold text-red-700 hover:underline">
                  Remove
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

/**
 * Before and after galleries, plus a side-by-side slider for one chosen pair.
 * Photos are evidence for a person to judge: they never mark a site clean by themselves.
 */
export function BeforeAfter({ evidence, onRemove }) {
  const before = evidence?.before ?? []
  const after = evidence?.after ?? []
  const [pick, setPick] = useState({ before: 0, after: 0 })
  const [split, setSplit] = useState(50)
  const b = before[Math.min(pick.before, before.length - 1)]
  const a = after[Math.min(pick.after, after.length - 1)]

  return (
    <div className="space-y-5">
      {b?.url && a?.url && (
        <section aria-label="Side-by-side comparison" className="space-y-2">
          <div className="relative aspect-[16/10] overflow-hidden rounded-2xl bg-ink/[0.06] ring-1 ring-ink/10">
            <img src={a.url} alt="After cleanup" className="absolute inset-0 h-full w-full object-cover" />
            <div className="absolute inset-0 overflow-hidden" style={{ clipPath: `inset(0 ${100 - split}% 0 0)` }}>
              <img src={b.url} alt="Before cleanup" className="h-full w-full object-cover" />
            </div>
            <span className="absolute left-3 top-3 rounded-full bg-ink/70 px-2.5 py-1 text-[11px] font-semibold text-white">Before</span>
            <span className="absolute right-3 top-3 rounded-full bg-forest px-2.5 py-1 text-[11px] font-semibold text-white">After</span>
            <span className="pointer-events-none absolute inset-y-0 w-0.5 bg-white shadow" style={{ left: `${split}%` }} aria-hidden="true" />
          </div>
          <label className="flex items-center gap-3 text-xs text-ink/60">
            <span className="shrink-0">Before</span>
            <input type="range" min="0" max="100" value={split} onChange={(e) => setSplit(Number(e.target.value))} className="w-full accent-[#1F4A2E]" aria-label="Compare before and after" />
            <span className="shrink-0">After</span>
          </label>
          {(before.length > 1 || after.length > 1) && (
            <div className="flex flex-wrap gap-3 text-xs">
              {[
                ['before', before],
                ['after', after],
              ].map(
                ([key, list]) =>
                  list.length > 1 && (
                    <label key={key} className="flex items-center gap-2">
                      <span className="capitalize text-ink/60">{key} photo</span>
                      <select
                        value={pick[key]}
                        onChange={(e) => setPick((p) => ({ ...p, [key]: Number(e.target.value) }))}
                        className="rounded-lg border border-ink/15 bg-white px-2 py-1"
                      >
                        {list.map((_, i) => (
                          <option key={i} value={i}>
                            {i + 1} of {list.length}
                          </option>
                        ))}
                      </select>
                    </label>
                  ),
              )}
            </div>
          )}
        </section>
      )}
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <Gallery title="Before cleanup" photos={before} onRemove={onRemove} tone="text-[#8A4B0F]" />
        <Gallery title="After cleanup" photos={after} onRemove={onRemove} tone="text-forest" />
      </div>
      <p className="text-xs text-ink/55">Photos help staff judge the work; a cleanup is only accepted once a team member approves it.</p>
    </div>
  )
}

const MAX_MB = 5

/** Pick and send several JPG/PNG/WebP photos of one type, with an optional note and the device location. */
export function EvidenceUploader({ type, onUpload, disabled = false }) {
  const [files, setFiles] = useState([])
  const [description, setDescription] = useState('')
  const [position, setPosition] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const input = useRef(null)
  const previews = useMemo(() => files.map((f) => URL.createObjectURL(f)), [files])
  useEffect(() => () => previews.forEach((u) => URL.revokeObjectURL(u)), [previews])

  const choose = (e) => {
    const picked = Array.from(e.target.files || [])
    e.target.value = ''
    const bad = picked.find((f) => !['image/jpeg', 'image/png', 'image/webp'].includes(f.type) || f.size > MAX_MB * 1024 * 1024)
    if (bad) {
      setError(`${bad.name}: use a JPG, PNG or WebP photo up to ${MAX_MB} MB.`)
      return
    }
    setError('')
    setFiles((current) => [...current, ...picked].slice(0, 10))
  }

  const locate = () => {
    if (!navigator.geolocation) return setError('This device cannot share its location.')
    navigator.geolocation.getCurrentPosition(
      (p) => setPosition({ latitude: p.coords.latitude.toFixed(7), longitude: p.coords.longitude.toFixed(7) }),
      () => setError('We could not get your location. You can upload without it.'),
      { enableHighAccuracy: true, timeout: 10000 },
    )
  }

  const send = async () => {
    setBusy(true)
    setError('')
    try {
      await onUpload(files, { description, ...(position || {}) })
      setFiles([])
      setDescription('')
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const label = type === 'before' ? 'before' : 'after'
  return (
    <div className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
      <div className="flex flex-wrap items-center gap-2">
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" multiple capture="environment" className="sr-only" onChange={choose} id={`ev-${type}`} />
        <label
          htmlFor={`ev-${type}`}
          className={`btn-outline cursor-pointer px-4 py-2 text-xs ${disabled ? 'pointer-events-none opacity-50' : ''}`}
          aria-disabled={disabled}
        >
          Choose {label} photos
        </label>
        <button type="button" onClick={locate} disabled={disabled} className="rounded-full px-3 py-2 text-xs font-semibold text-forest hover:bg-sage-100 disabled:opacity-50">
          {position ? `📍 ${position.latitude}, ${position.longitude}` : 'Add my location'}
        </button>
      </div>
      {files.length > 0 && (
        <>
          <ul className="flex flex-wrap gap-2">
            {previews.map((url, i) => (
              <li key={url} className="relative">
                <img src={url} alt={`New ${label} photo ${i + 1}`} className="h-16 w-16 rounded-lg object-cover ring-1 ring-ink/10" />
                <button
                  type="button"
                  onClick={() => setFiles((f) => f.filter((_, j) => j !== i))}
                  className="absolute -right-1.5 -top-1.5 grid h-5 w-5 place-items-center rounded-full bg-ink text-[11px] text-white"
                  aria-label={`Remove new photo ${i + 1}`}
                >
                  ×
                </button>
              </li>
            ))}
          </ul>
          <input
            type="text"
            value={description}
            onChange={(e) => setDescription(e.target.value)}
            maxLength={500}
            placeholder="Optional note about these photos"
            className="w-full rounded-xl border border-ink/15 bg-white px-3 py-2 text-sm"
            aria-label="Photo note"
          />
          <button type="button" onClick={send} disabled={busy || disabled} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
            {busy ? 'Uploading…' : `Upload ${files.length} ${label} photo${files.length > 1 ? 's' : ''}`}
          </button>
        </>
      )}
      {error && (
        <p className="text-xs font-medium text-red-700" role="alert">
          {error}
        </p>
      )}
      <p className="text-[11px] text-ink/50">JPG, PNG or WebP, up to {MAX_MB} MB each. Photos are kept as evidence exactly as uploaded.</p>
    </div>
  )
}

/** A small card for dashboard statistics. */
export function StatCard({ value, label, active, onClick, tone = 'default' }) {
  const toneClass = tone === 'warn' ? 'bg-[#FCEFD9] ring-[#E9A23B]/40 text-[#6E3B08]' : 'bg-[#FBFAF5] ring-ink/[0.06] text-forest'
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      className={`rounded-2xl p-3 text-left shadow-card ring-1 transition hover:ring-forest/30 ${toneClass} ${active ? 'ring-2 ring-forest' : ''}`}
    >
      <span className="block font-serif text-3xl leading-none tabular-nums">{value ?? '–'}</span>
      <span className="mt-1 block text-xs opacity-75">{label}</span>
    </button>
  )
}
