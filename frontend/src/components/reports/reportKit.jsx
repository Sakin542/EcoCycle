// Shared labels and small pieces for waste reports. Values match the backend
// enums (App\Enums\WasteReportType, WasteReportPriority, WasteReportStatus).

export const REPORT_TYPES = [
  ['general', 'General waste report', 'Waste that needs attention but fits no other type.'],
  ['illegal_dumping', 'Illegal dumping', 'Waste dumped where it should not be: empty plots, canals, roadsides.'],
  ['overflowing', 'Overflowing waste', 'A bin or collection point that is full and spilling over.'],
  ['roadside', 'Roadside waste', 'Waste left along a road or footpath.'],
  ['public_area', 'Public area waste', 'Waste in a park, market, school ground or other shared space.'],
  ['uncollected', 'Uncollected waste', 'Household waste that was not picked up on collection day.'],
  ['other', 'Other waste issue', 'Anything else about waste in your area.'],
]

export const typeLabel = (value) => REPORT_TYPES.find(([v]) => v === value)?.[1] ?? value

export const PRIORITIES = [
  ['low', 'Low', 'A small amount of waste or minor littering. Not urgent.'],
  ['medium', 'Medium', 'Built-up household waste, missed collection, or waste affecting a public area.'],
  ['high', 'High', 'Significant dumping, a large pile causing immediate public concern, or possibly hazardous waste.'],
]

export const STATUSES = [
  ['submitted', 'Submitted'],
  ['under_review', 'Under review'],
  ['verified', 'Verified'],
  ['assigned', 'Assigned'],
  ['in_progress', 'In progress'],
  ['resolved', 'Resolved'],
  ['closed', 'Closed'],
  ['rejected', 'Rejected'],
]

export const statusLabel = (value) => STATUSES.find(([v]) => v === value)?.[1] ?? value

// The happy path, for the progress bar on the details page.
export const WORKFLOW = ['submitted', 'under_review', 'verified', 'assigned', 'in_progress', 'resolved', 'closed']

const statusTone = {
  submitted: 'bg-[#E4E3F1] text-[#433E7A]',
  under_review: 'bg-[#F8E5CF] text-[#8A4B0F]',
  verified: 'bg-[#DCEBF0] text-[#1E5B6E]',
  assigned: 'bg-[#EEF0D9] text-[#55611B]',
  in_progress: 'bg-[#E3EED8] text-[#2F6B2A]',
  resolved: 'bg-forest text-white',
  closed: 'bg-ink/[0.08] text-ink/70',
  rejected: 'bg-red-50 text-red-800 ring-1 ring-red-200',
}

export function StatusBadge({ status, label }) {
  return (
    <span className={`inline-flex rounded-full px-2.5 py-1 text-[11px] font-semibold ${statusTone[status] ?? statusTone.closed}`}>
      {label ?? statusLabel(status)}
    </span>
  )
}

const priorityTone = {
  low: 'text-ink/60',
  medium: 'text-[#8A4B0F]',
  high: 'text-red-700',
}

/** Bars read faster than words in a long table: one, two or three filled bars. */
export function PriorityBadge({ priority }) {
  const level = { low: 1, medium: 2, high: 3 }[priority] ?? 0
  return (
    <span className={`inline-flex items-center gap-1.5 text-xs font-semibold ${priorityTone[priority] ?? ''}`}>
      <span className="flex items-end gap-[2px]" aria-hidden="true">
        {[1, 2, 3].map((i) => (
          <span key={i} className={`w-[3px] rounded-sm ${i <= level ? 'bg-current' : 'bg-ink/15'}`} style={{ height: 4 + i * 3 }} />
        ))}
      </span>
      {PRIORITIES.find(([v]) => v === priority)?.[1] ?? priority}
    </span>
  )
}

export const formatDate = (iso, withTime = false) =>
  iso
    ? new Date(iso).toLocaleString(
        'en-GB',
        withTime
          ? { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }
          : { day: 'numeric', month: 'short', year: 'numeric' },
      )
    : ''

/** Status changes, newest last. `staff` shows names and internal notes. */
export function StatusTimeline({ history, staff = false }) {
  if (!history?.length) return <p className="text-sm text-ink/60">No updates yet.</p>
  return (
    <ol className="relative space-y-4 border-l-2 border-sage-100 pl-5">
      {history.map((h) => (
        <li key={h.id} className="relative">
          <span
            className={`absolute -left-[27px] top-1 h-3 w-3 rounded-full ring-4 ring-[#FBFAF5] ${h.event === 'status' ? 'bg-forest' : 'bg-ink/30'}`}
            aria-hidden="true"
          />
          <p className="text-sm font-semibold text-ink">
            {h.event === 'note' ? 'Internal note' : h.event === 'assignment' ? 'Reassigned' : h.new_status_label}
          </p>
          <p className="text-xs text-ink/55">
            {formatDate(h.created_at, true)} · {staff ? (h.changed_by?.name ?? 'System') : h.changed_by_label}
          </p>
          {h.reason && <p className="mt-1 rounded-lg bg-white/70 px-3 py-2 text-sm text-ink/80 ring-1 ring-ink/[0.06]">{h.reason}</p>}
          {staff && h.internal_note && <p className="mt-1 rounded-lg bg-[#FCEFD9] px-3 py-2 text-sm text-[#6E3B08]">{h.internal_note}</p>}
        </li>
      ))}
    </ol>
  )
}

/** Photo grid; each photo opens full size in a new tab (signed links expire after 30 minutes). */
export function ImageGallery({ images }) {
  if (!images?.length) return <p className="text-sm text-ink/60">No photos were added.</p>
  return (
    <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3">
      {images.map((img, i) => (
        <li key={img.id}>
          {img.url ? (
            <a
              href={img.url}
              target="_blank"
              rel="noreferrer"
              className="group block overflow-hidden rounded-xl ring-1 ring-ink/10 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-leaf/30"
            >
              <img
                src={img.url}
                alt={`Report photo ${i + 1}`}
                className="aspect-[4/3] w-full object-cover transition group-hover:scale-[1.02]"
                loading="lazy"
              />
            </a>
          ) : (
            <div className="grid aspect-[4/3] place-items-center rounded-xl bg-ink/[0.04] text-xs text-ink/50">Photo unavailable</div>
          )}
        </li>
      ))}
    </ul>
  )
}
