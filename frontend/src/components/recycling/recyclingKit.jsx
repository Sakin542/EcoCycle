// STEP 18: shared pieces for the recycling submission pages. Status and grade are always text
// with an icon (never colour alone). Residents never see AI grades; staff see the AI hint only
// as a hint, and always press the grade themselves.
import { fmtDateTime } from '../centers/centerKit'

export { fmtDate, fmtDateTime, fmtKg, firstError, selectClass, Loading, Empty } from '../centers/centerKit'

export const SUBMISSION_STATUS = {
  draft: { label: 'Draft', icon: '✎', tone: 'bg-ink/5 text-ink/75 ring-ink/15' },
  submitted: { label: 'Submitted', icon: '↗', tone: 'bg-sage-50 text-forest ring-forest/15' },
  accepted: { label: 'Accepted by the center', icon: '✓', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  received: { label: 'Received at the center', icon: '↓', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  completed: { label: 'Completed', icon: '★', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  rejected: { label: 'Rejected', icon: '✕', tone: 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20' },
  cancelled: { label: 'Cancelled', icon: '⊘', tone: 'bg-ink/5 text-ink/70 ring-ink/15' },
  expired: { label: 'Expired', icon: '⌛', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20' },
}

export const GRADES = [
  { value: 'A', label: 'Grade A', icon: '★', hint: 'Clean, dry and sorted', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/25' },
  { value: 'B', label: 'Grade B', icon: '◆', hint: 'A little dirt or mixing', tone: 'bg-sage-50 text-forest ring-forest/20' },
  { value: 'C', label: 'Grade C', icon: '▲', hint: 'Needs cleaning or sorting', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/25' },
  { value: 'rejected', label: 'Rejected', icon: '✕', hint: 'Cannot be recycled', tone: 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/25' },
]
export const gradeMeta = (g) => GRADES.find((x) => x.value === g)

export const GRADE_REASONS = [
  { value: 'dirty', label: 'Dirty' },
  { value: 'wet', label: 'Wet' },
  { value: 'mixed', label: 'Mixed materials' },
  { value: 'damaged', label: 'Damaged' },
  { value: 'wrong_material', label: 'Wrong material' },
  { value: 'other', label: 'Other' },
]

export const UNITS = [
  { value: 'kg', label: 'kg' },
  { value: 'item', label: 'items' },
  { value: 'liter', label: 'litres' },
]

function Chip({ meta, size = 'sm' }) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full font-semibold ring-1 ${meta.tone} ${size === 'lg' ? 'px-3 py-1.5 text-sm' : 'px-2.5 py-1 text-[11px]'}`}>
      <span aria-hidden="true">{meta.icon}</span>
      {meta.label}
    </span>
  )
}

export const SubmissionBadge = ({ status, size }) => <Chip meta={SUBMISSION_STATUS[status] ?? { label: status, icon: '•', tone: 'bg-ink/5 text-ink/70 ring-ink/15' }} size={size} />
export const GradeBadge = ({ grade }) => (grade ? <Chip meta={gradeMeta(grade) ?? { label: grade, icon: '•', tone: 'bg-ink/5 ring-ink/15' }} /> : null)

const STAGES = [
  ['submitted', 'Submitted'],
  ['accepted', 'Accepted'],
  ['received', 'Received'],
  ['being_processed', 'Being processed'],
  ['recycled', 'Recycled'],
]

/** Resident view: submitted → accepted → received → being processed → recycled. */
export function StageSteps({ stage }) {
  const ended = ['rejected', 'cancelled', 'expired'].includes(stage)
  if (ended) return <SubmissionBadge status={stage} size="lg" />
  const at = stage === 'draft' ? -1 : STAGES.findIndex(([k]) => k === stage)
  return (
    <ol className="flex flex-wrap items-center gap-x-1 gap-y-2 text-xs" aria-label="Progress">
      {STAGES.map(([k, label], i) => {
        const done = i <= at
        return (
          <li key={k} className={`flex items-center gap-1 ${done ? 'font-semibold text-forest' : 'text-ink/40'}`} aria-current={i === at ? 'step' : undefined}>
            {i > 0 && <span aria-hidden="true" className="px-1">›</span>}
            <span aria-hidden="true" className={`grid h-5 w-5 place-items-center rounded-full text-[10px] ${done ? 'bg-forest text-white' : 'bg-ink/10'}`}>
              {done ? '✓' : i + 1}
            </span>
            {label}
            <span className="sr-only">{done ? ' (done)' : ' (not yet)'}</span>
          </li>
        )
      })}
    </ol>
  )
}

export function Timeline({ history }) {
  if (!history?.length) return null
  return (
    <ol className="space-y-2 border-l-2 border-forest/20 pl-4">
      {history.map((h, i) => (
        <li key={i} className="relative text-sm">
          <span aria-hidden="true" className="absolute -left-[23px] top-1 grid h-3.5 w-3.5 place-items-center rounded-full bg-forest text-[8px] text-white">
            {SUBMISSION_STATUS[h.new_status]?.icon ?? '•'}
          </span>
          <p className="font-semibold text-forest">{h.old_status === h.new_status ? 'Update' : SUBMISSION_STATUS[h.new_status]?.label ?? h.label}</p>
          {h.note && <p className="text-ink/70">{h.note}</p>}
          <p className="text-xs text-ink/50">
            {fmtDateTime(h.at)}
            {h.by ? ` · ${h.by}` : ''}
          </p>
        </li>
      ))}
    </ol>
  )
}

/** What A, B, C and rejected mean for these materials. */
export function GuideList({ guides, categoryId, compact = false }) {
  const rows = (guides || []).filter((g) => !categoryId || g.waste_category_id === categoryId)
  if (!rows.length) return compact ? null : <p className="text-xs text-ink/55">No grading guide for this material yet.</p>
  return (
    <ul className={`grid gap-2 ${compact ? '' : 'sm:grid-cols-2'}`}>
      {rows.map((g) => (
        <li key={g.id} className="flex gap-2 rounded-xl bg-white/70 p-2 text-xs ring-1 ring-ink/10">
          {g.example_photo_url && <img src={g.example_photo_url} alt="" className="h-12 w-12 shrink-0 rounded-lg object-cover" />}
          <span>
            <span className="font-semibold text-forest">
              <span aria-hidden="true">{gradeMeta(g.grade)?.icon} </span>
              {g.grade_label}
              {!categoryId && ` · ${g.material}`}
            </span>
            <span className="block text-ink/70">{g.description}</span>
          </span>
        </li>
      ))}
    </ul>
  )
}

export const materialName = (i) => (i.item ? `${i.category?.name} · ${i.item.name}` : i.category?.name ?? 'Material')
export const estimateText = (i) => (i.estimated_quantity ? `${i.estimated_quantity} ${UNITS.find((u) => u.value === i.estimated_unit)?.label ?? i.estimated_unit}` : '–')
