import { useState } from 'react'
import CategoryIcon, { iconTone } from '../waste/CategoryIcon'

// Category slugs from the vision models -> display name and icon (STEP 07 icons).
const CATEGORY = {
  organic: ['Organic', 'leaf'],
  plastic: ['Plastic', 'bottle'],
  paper: ['Paper', 'newspaper'],
  glass: ['Glass', 'glass-water'],
  metal: ['Metal', 'can'],
  'e-waste': ['E-Waste', 'cpu'],
  hazardous: ['Hazardous', 'triangle-alert'],
  construction: ['Construction', 'brick'],
  'general-waste': ['General Waste', 'trash'],
}

export const categoryName = (slug) => CATEGORY[slug]?.[0] ?? slug
const itemName = (item) => item.replace(/_/g, ' ')
const pct = (n) => `${Math.round((n ?? 0) * 100)}%`

// Box colours by category so hazardous items stand out.
const boxColour = (category) => (category === 'hazardous' ? '#C2410C' : category === 'e-waste' ? '#5B4FB3' : '#1F4A2E')

/** The models' suggestion for the whole report. Staff decide; this only advises. */
export function AiSuggestion({ suggestion, reporterCategory }) {
  if (!suggestion) return <p className="text-sm text-ink/60">No photos to analyse.</p>
  if (suggestion.status === 'pending') {
    return (
      <p className="flex items-center gap-2 text-sm text-ink/70" role="status">
        <span className="h-3 w-3 animate-spin rounded-full border-2 border-forest/30 border-t-forest" aria-hidden="true" />
        Analysing photos…
      </p>
    )
  }
  if (suggestion.status === 'failed' || !suggestion.category) {
    return <p className="text-sm text-ink/60">AI analysis isn’t available for this report. Review the photos as usual.</p>
  }

  const [name, icon] = CATEGORY[suggestion.category] ?? [suggestion.category, 'recycle']
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <span className={`grid h-10 w-10 place-items-center rounded-xl ${iconTone(icon)}`}>
          <CategoryIcon name={icon} className="h-5 w-5" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-ink">
            Looks like {name} <span className="font-normal text-ink/60">({pct(suggestion.confidence)} confident)</span>
          </p>
          <div className="mt-1 h-1.5 w-40 overflow-hidden rounded-full bg-ink/10" aria-hidden="true">
            <div className="h-full rounded-full bg-forest" style={{ width: pct(suggestion.confidence) }} />
          </div>
        </div>
        {suggestion.matches_reporter === true && (
          <span className="rounded-full bg-sage-100 px-2.5 py-1 text-[11px] font-semibold text-forest">Matches the reporter</span>
        )}
        {suggestion.matches_reporter === false && reporterCategory && (
          <span className="rounded-full bg-[#F8E5CF] px-2.5 py-1 text-[11px] font-semibold text-[#8A4B0F]">Reporter chose {reporterCategory}</span>
        )}
      </div>

      {suggestion.possibly_hazardous && (
        <p className="rounded-lg bg-[#FCEFD9] px-3 py-2 text-sm font-medium text-[#6E3B08]" role="note">
          Possible hazardous items detected. Check the photos before assigning, and send trained staff if confirmed.
        </p>
      )}

      {suggestion.items?.length > 0 && (
        <ul className="flex flex-wrap gap-1.5" aria-label="Detected items">
          {suggestion.items.map((i) => (
            <li
              key={i.item}
              className={`rounded-full px-2.5 py-1 text-xs font-medium ${i.category === 'hazardous' ? 'bg-[#FCEFD9] text-[#8A4B0F]' : 'bg-white/80 text-ink/75 ring-1 ring-ink/10'}`}
            >
              {itemName(i.item)} × {i.count}
            </li>
          ))}
        </ul>
      )}
      <p className="text-xs text-ink/50">
        From {suggestion.analysed_photos} of {suggestion.total_photos} photo{suggestion.total_photos === 1 ? '' : 's'}. AI suggestions can be wrong; staff
        decide.
      </p>
    </div>
  )
}

/** Report photos with the detector's boxes drawn on top (toggle). */
export function AiPhotos({ images }) {
  const [showBoxes, setShowBoxes] = useState(true)
  if (!images?.length) return <p className="text-sm text-ink/60">No photos were added.</p>
  const anyBoxes = images.some((img) => img.analysis?.detections?.length)

  return (
    <div className="space-y-2">
      {anyBoxes && (
        <label className="flex items-center gap-2 text-xs text-ink/70">
          <input type="checkbox" checked={showBoxes} onChange={(e) => setShowBoxes(e.target.checked)} className="h-4 w-4 rounded accent-forest" />
          Show detected items
        </label>
      )}
      <ul className="grid gap-3 sm:grid-cols-2">
        {images.map((img, n) => (
          <li key={img.id}>
            <figure className="overflow-hidden rounded-xl ring-1 ring-ink/10">
              <div className="relative">
                {img.url ? (
                  <a href={img.url} target="_blank" rel="noreferrer" className="block">
                    <img src={img.url} alt={`Report photo ${n + 1}`} className="block w-full" loading="lazy" />
                  </a>
                ) : (
                  <div className="grid aspect-[4/3] place-items-center bg-ink/[0.04] text-xs text-ink/50">Photo unavailable</div>
                )}
                {showBoxes &&
                  img.analysis?.detections?.map((d, i) => {
                    const [x1, y1, x2, y2] = d.box
                    return (
                      <span
                        key={i}
                        className="pointer-events-none absolute rounded-sm border-2"
                        style={{
                          left: `${x1 * 100}%`,
                          top: `${y1 * 100}%`,
                          width: `${(x2 - x1) * 100}%`,
                          height: `${(y2 - y1) * 100}%`,
                          borderColor: boxColour(d.category),
                        }}
                      >
                        <span
                          className="absolute -top-5 left-0 whitespace-nowrap rounded px-1 text-[10px] font-semibold text-white"
                          style={{ background: boxColour(d.category) }}
                        >
                          {itemName(d.item)} {pct(d.confidence)}
                        </span>
                      </span>
                    )
                  })}
              </div>
              {img.analysis?.status === 'completed' && img.analysis.predicted_category && (
                <figcaption className="bg-white/80 px-3 py-1.5 text-xs text-ink/70">
                  {categoryName(img.analysis.predicted_category)} · {pct(img.analysis.confidence)}
                  {img.analysis.detections?.length ? ` · ${img.analysis.detections.length} item${img.analysis.detections.length === 1 ? '' : 's'} found` : ''}
                </figcaption>
              )}
              {img.analysis?.status === 'pending' && <figcaption className="bg-white/80 px-3 py-1.5 text-xs text-ink/55">Analysing…</figcaption>}
            </figure>
          </li>
        ))}
      </ul>
    </div>
  )
}
