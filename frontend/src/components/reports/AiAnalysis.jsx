import { useEffect, useState } from 'react'
import { adminCorrectReportAi, listWasteCategories } from '../../api'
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

const YES_NO = { yes: 'Yes', no: 'No', conditional: 'Depends on condition', specialized: 'Specialist recycler only', depends: 'Depends' }

function Bar({ value, tone = 'bg-forest' }) {
  return (
    <span className="block h-1.5 w-full overflow-hidden rounded-full bg-ink/10" aria-hidden="true">
      <span className={`block h-full rounded-full ${tone}`} style={{ width: pct(value) }} />
    </span>
  )
}

/** Staff fix the AI's category; the photo is then used to retrain the model. */
function CorrectionForm({ reportId, current, onSaved }) {
  const [open, setOpen] = useState(false)
  const [categories, setCategories] = useState([])
  const [category, setCategory] = useState(current ?? '')
  const [note, setNote] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (open && !categories.length) listWasteCategories({ per_page: 50 }).then(({ data }) => setCategories(data)).catch(() => {})
  }, [open, categories.length])

  const save = async (value) => {
    setBusy(true)
    setError('')
    try {
      await adminCorrectReportAi(reportId, value, note)
      setOpen(false)
      setNote('')
      onSaved?.()
    } catch (err) {
      setError(Object.values(err.fields || {})[0] || err.message)
    } finally {
      setBusy(false)
    }
  }

  if (!open) {
    return (
      <div className="flex flex-wrap gap-2">
        <button type="button" onClick={() => setOpen(true)} className="rounded-full px-3 py-1.5 text-xs font-semibold text-forest ring-1 ring-forest/40 hover:bg-sage-100">
          {current ? 'Change correction' : 'AI is wrong? Correct it'}
        </button>
        {current && (
          <button type="button" disabled={busy} onClick={() => save(null)} className="rounded-full px-3 py-1.5 text-xs font-semibold text-ink/60 hover:bg-ink/5">
            Remove correction
          </button>
        )}
      </div>
    )
  }
  return (
    <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
      <label className="block text-xs font-semibold text-ink/70">
        The waste in these photos is
        <select value={category} onChange={(e) => setCategory(e.target.value)} className="mt-1 w-full rounded-lg border border-ink/15 bg-white px-2 py-1.5 text-sm">
          <option value="">Choose the right category…</option>
          {categories.map((c) => (
            <option key={c.slug} value={c.slug}>
              {c.name}
            </option>
          ))}
        </select>
      </label>
      <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} placeholder="What did the AI miss? (optional)" aria-label="Correction note" className="w-full rounded-lg border border-ink/15 bg-white px-2 py-1.5 text-sm" />
      {error && <p className="text-xs text-red-700">{error}</p>}
      <div className="flex gap-2">
        <button type="button" onClick={() => setOpen(false)} className="rounded-full px-3 py-1.5 text-xs font-semibold text-ink/60 hover:bg-ink/5">
          Cancel
        </button>
        <button type="button" disabled={!category || busy} onClick={() => save(category)} className="rounded-full bg-forest px-4 py-1.5 text-xs font-semibold text-white disabled:opacity-50">
          {busy ? 'Saving…' : 'Save correction'}
        </button>
      </div>
      <p className="text-[11px] text-ink/50">The AI's own answer is kept; your correction is shown instead and used to retrain the model.</p>
    </div>
  )
}

/**
 * The models' detailed suggestion for the whole report. Below the confidence limit it
 * says "not sure" rather than naming a category. Staff decide; this only advises.
 * `reportId` + `onChanged` enable the correction form.
 */
export function AiSuggestion({ suggestion, reporterCategory, reportId, onChanged }) {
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

  const verdict = suggestion.verdict ?? (suggestion.confident === false ? 'uncertain' : 'confident')
  const shown = verdict === 'corrected' ? suggestion.correction.category : suggestion.category
  const [name, icon] = CATEGORY[shown] ?? [suggestion.correction?.name ?? suggestion.category_name ?? shown, 'recycle']
  const guide = suggestion.guidance
  const agree = suggestion.photo_agreement

  return (
    <div className="space-y-4">
      {/* Verdict */}
      <div className={`flex flex-wrap items-center gap-3 rounded-xl p-3 ring-1 ${verdict === 'uncertain' ? 'bg-[#FCEFD9] ring-[#E9A23B]/50' : 'bg-white/70 ring-ink/10'}`}>
        <span className={`grid h-11 w-11 place-items-center rounded-xl ${verdict === 'uncertain' ? 'bg-white/70 text-[#8A4B0F]' : iconTone(icon)}`}>
          {verdict === 'uncertain' ? <span className="text-lg font-bold">?</span> : <CategoryIcon name={icon} className="h-5 w-5" />}
        </span>
        <div className="min-w-0 flex-1">
          {verdict === 'confident' && (
            <p className="text-sm font-semibold text-ink">
              Looks like {name} <span className="font-normal text-ink/60">({pct(suggestion.confidence)} confident)</span>
            </p>
          )}
          {verdict === 'uncertain' && (
            <>
              <p className="text-sm font-semibold text-[#6E3B08]">Not sure: please check the photos</p>
              <p className="text-xs text-[#6E3B08]/80">
                Best guess {name} at {pct(suggestion.confidence)}, below the {pct(suggestion.threshold)} needed for a confident answer.
              </p>
            </>
          )}
          {verdict === 'corrected' && (
            <>
              <p className="text-sm font-semibold text-ink">
                {name} <span className="font-normal text-ink/60">(corrected by {suggestion.correction.by ?? 'staff'})</span>
              </p>
              <p className="text-xs text-ink/55">
                The AI said {suggestion.category_name} at {pct(suggestion.confidence)}.{suggestion.correction.note ? ` Note: ${suggestion.correction.note}` : ''}
              </p>
            </>
          )}
          {agree?.total > 1 && (
            <p className="mt-0.5 text-xs text-ink/55">
              {agree.agree} of {agree.total} photos agree
            </p>
          )}
        </div>
        {suggestion.matches_reporter === true && verdict !== 'corrected' && (
          <span className="rounded-full bg-sage-100 px-2.5 py-1 text-[11px] font-semibold text-forest">Matches the reporter</span>
        )}
        {suggestion.matches_reporter === false && reporterCategory && verdict !== 'corrected' && (
          <span className="rounded-full bg-[#F8E5CF] px-2.5 py-1 text-[11px] font-semibold text-[#8A4B0F]">Reporter chose {reporterCategory}</span>
        )}
      </div>

      {suggestion.possibly_hazardous && (
        <p className="rounded-lg bg-[#FCEFD9] px-3 py-2 text-sm font-medium text-[#6E3B08]" role="note">
          ⚠ Possible hazardous items{suggestion.hazard_items?.length ? `: ${suggestion.hazard_items.join(', ')}` : ''}. Check the photos before assigning, and send trained staff with gloves and
          containers if confirmed.
        </p>
      )}

      {/* Top guesses */}
      {suggestion.top_predictions?.length > 0 && (
        <section aria-label="Top guesses">
          <h4 className="mb-1.5 text-xs font-semibold text-ink/60">Top guesses</h4>
          <ul className="space-y-1.5">
            {suggestion.top_predictions.map((p) => (
              <li key={p.category} className="grid grid-cols-[110px_1fr_42px] items-center gap-2 text-xs">
                <span className="truncate text-ink/80">{p.name}</span>
                <Bar value={p.confidence} tone={p.category === suggestion.category ? 'bg-forest' : 'bg-ink/30'} />
                <span className="text-right tabular-nums text-ink/60">{pct(p.confidence)}</span>
              </li>
            ))}
          </ul>
        </section>
      )}

      {/* What was found, by material */}
      {suggestion.materials?.length > 0 ? (
        <section aria-label="Items found">
          <h4 className="mb-1.5 text-xs font-semibold text-ink/60">
            Items found ({suggestion.item_total}) by material
          </h4>
          <ul className="space-y-2">
            {suggestion.materials.map((m) => (
              <li key={m.category} className="rounded-lg bg-white/70 px-3 py-2 ring-1 ring-ink/[0.06]">
                <p className={`text-xs font-semibold ${m.category === 'hazardous' ? 'text-[#8A4B0F]' : 'text-ink'}`}>
                  {m.name} · {m.count}
                </p>
                <ul className="mt-1 flex flex-wrap gap-1.5">
                  {m.items.map((i) => {
                    const detail = suggestion.items?.find((x) => x.item === i.item)
                    return (
                      <li key={i.item} className="rounded-full bg-sage-100/60 px-2 py-0.5 text-[11px] text-ink/75">
                        {i.name} × {i.count}
                        {detail?.max_confidence != null && <span className="text-ink/45"> · up to {pct(detail.max_confidence)}</span>}
                      </li>
                    )
                  })}
                </ul>
              </li>
            ))}
          </ul>
        </section>
      ) : (
        <p className="text-xs text-ink/55">No individual items were boxed. The category is judged from the whole photo.</p>
      )}

      {/* Handling advice from the waste catalogue */}
      {guide ? (
        <section className="space-y-1.5 rounded-xl bg-sage-100/50 p-3 text-sm" aria-label="How to handle it">
          <h4 className="text-xs font-semibold text-forest">How to handle {guide.name}</h4>
          <p className="flex flex-wrap gap-2 text-[11px]">
            <span className="rounded-full bg-white px-2 py-0.5 ring-1 ring-ink/10">Recyclable: {YES_NO[guide.recyclable] ?? guide.recyclable ?? '—'}</span>
            <span className="rounded-full bg-white px-2 py-0.5 ring-1 ring-ink/10">Biodegradable: {YES_NO[guide.biodegradable] ?? guide.biodegradable ?? '—'}</span>
          </p>
          {guide.disposal_guidance && <p className="text-ink/80">{guide.disposal_guidance}</p>}
          {guide.recycling_info && <p className="text-ink/70">♻ {guide.recycling_info}</p>}
          {guide.safety_notice && <p className="font-medium text-[#8A4B0F]">⚠ {guide.safety_notice}</p>}
        </section>
      ) : (
        verdict === 'uncertain' && <p className="text-xs text-ink/55">Handling advice appears once the category is confident or corrected.</p>
      )}

      {reportId && <CorrectionForm reportId={reportId} current={suggestion.correction?.category} onSaved={onChanged} />}

      <p className="text-xs text-ink/50">
        From {suggestion.analysed_photos} of {suggestion.total_photos} photo{suggestion.total_photos === 1 ? '' : 's'}
        {suggestion.models?.classifier ? ` · ${suggestion.models.classifier}${suggestion.models.detector ? ` + ${suggestion.models.detector}` : ''}` : ''}. AI suggestions can be
        wrong; staff decide.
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
      <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2">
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
                  {img.analysis.top_predictions?.[1] && ` (next: ${categoryName(img.analysis.top_predictions[1].category)} ${pct(img.analysis.top_predictions[1].confidence)})`}
                  {img.analysis.corrected_category && ` · corrected to ${categoryName(img.analysis.corrected_category)}`}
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
