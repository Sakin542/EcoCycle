import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { createCenterReview, deleteCenterReview, publicCenter, publicCenterReviews, updateCenterReview } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import { CentersMap, Empty, Loading, MaterialsList, NextOpen, OpenBadge, OperatingBadge, RatingSummary, StarInput, Stars, WeekTable, firstError, fmtDate } from '../components/centers/centerKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

const MAX = 1000

/** The resident's own review: write, edit or delete (only after the center received their waste). */
function MyReview({ center, onChanged }) {
  const toast = useToast()
  const mine = center.my_review
  const [editing, setEditing] = useState(false)
  const [rating, setRating] = useState(mine?.rating ?? 0)
  const [comment, setComment] = useState(mine?.comment ?? '')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [confirm, setConfirm] = useState(false)
  useEffect(() => {
    setRating(mine?.rating ?? 0)
    setComment(mine?.comment ?? '')
  }, [mine?.id, mine?.rating, mine?.comment])

  const save = async (e) => {
    e.preventDefault()
    if (!rating) return setError('Choose 1 to 5 stars.')
    setBusy(true)
    setError('')
    try {
      const fields = { rating, comment: comment.trim() || null }
      if (mine) await updateCenterReview(center.id, mine.id, fields)
      else await createCenterReview(center.id, fields)
      toast(mine ? 'Review updated' : 'Thank you for your review')
      setEditing(false)
      onChanged()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  const remove = async () => {
    setBusy(true)
    try {
      await deleteCenterReview(center.id, mine.id)
      toast('Review deleted')
      setConfirm(false)
      onChanged()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  if (!mine && !center.can_review?.allowed) {
    return <p className="rounded-xl bg-ink/5 px-3 py-2 text-sm text-ink/65">{center.can_review?.reason ?? 'You can review a center after it has received your waste.'}</p>
  }
  if (mine && !editing) {
    return (
      <div className="rounded-xl bg-sage-50 p-3 ring-1 ring-forest/15">
        <p className="text-xs font-semibold uppercase tracking-wide text-ink/50">Your review</p>
        <div className="mt-1 flex items-center gap-2">
          <Stars value={mine.rating} />
          <span className="text-sm font-semibold">{mine.rating} of 5</span>
        </div>
        {mine.comment && <p className="mt-1 whitespace-pre-line text-sm text-ink/80">{mine.comment}</p>}
        <div className="mt-2 flex gap-3 text-xs font-semibold">
          <button type="button" onClick={() => setEditing(true)} className="text-forest underline">
            Edit
          </button>
          <button type="button" onClick={() => setConfirm(true)} className="text-red-700 underline">
            Delete
          </button>
        </div>
        <ConfirmDialog open={confirm} title="Delete your review?" confirmLabel="Delete" danger busy={busy} onConfirm={remove} onCancel={() => setConfirm(false)}>
          Your rating will leave this center’s average.
        </ConfirmDialog>
      </div>
    )
  }
  return (
    <form onSubmit={save} className="space-y-3 rounded-xl bg-white p-3 ring-1 ring-ink/10" aria-label="Write a review">
      <FormError message={error} />
      <StarInput value={rating} onChange={setRating} />
      <label className="block text-sm font-semibold text-ink">
        Comment (optional)
        <textarea value={comment} maxLength={MAX} rows={3} onChange={(e) => setComment(e.target.value)} className={`${inputClass()} mt-1`} placeholder="How was the drop-off or pickup?" aria-describedby="review-count" />
      </label>
      <p id="review-count" className="text-right text-xs text-ink/50">
        {comment.length} / {MAX}
      </p>
      <p className="text-xs text-ink/55">Only your first name is shown with your review.</p>
      <div className="flex gap-2">
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-sm">
          {busy ? 'Sending…' : mine ? 'Save review' : 'Post review'}
        </button>
        {mine && (
          <button type="button" onClick={() => setEditing(false)} className="btn-outline px-4 py-2 text-sm">
            Cancel
          </button>
        )}
      </div>
    </form>
  )
}

export function ReviewItem({ r, children }) {
  return (
    <li className="py-3">
      <div className="flex flex-wrap items-center gap-2">
        <Stars value={r.rating} size="text-sm" />
        <span className="text-sm font-semibold text-forest">{r.author}</span>
        <span className="text-xs text-ink/50">{fmtDate(r.created_at)}</span>
        {r.updated_at && r.created_at && r.updated_at.slice(0, 16) !== r.created_at.slice(0, 16) && <span className="text-xs text-ink/45">(edited)</span>}
      </div>
      {r.comment && <p className="mt-1 whitespace-pre-line text-sm text-ink/80">{r.comment}</p>}
      {r.reply && (
        <div className="mt-2 rounded-lg border-l-4 border-forest/40 bg-sage-50 px-3 py-2 text-sm">
          <p className="text-xs font-semibold text-forest">Reply from the center</p>
          <p className="whitespace-pre-line text-ink/80">{r.reply}</p>
        </div>
      )}
      {children}
    </li>
  )
}

/** STEP 17: one center for residents: map, week with today marked, special dates, materials, rating and reviews. */
export default function RecyclingCenterDetail() {
  const { id } = useParams()
  const live = useLiveVersion(['centers'], { staff: true, id })
  const [center, setCenter] = useState(null)
  const [reviews, setReviews] = useState(null)
  const [page, setPage] = useState(1)
  const [last, setLast] = useState(1)
  const [error, setError] = useState('')
  const [bump, setBump] = useState(0)
  const refresh = useCallback(() => setBump((b) => b + 1), [])

  useEffect(() => {
    publicCenter(id)
      .then((c) => (setCenter(c), setError('')))
      .catch((e) => setError(e.status === 404 ? 'This center is not available.' : e.message))
  }, [id, live, bump])
  useEffect(() => {
    publicCenterReviews(id, { page, per_page: 10 })
      .then(({ data, meta }) => (setReviews((prev) => (page === 1 ? data : [...(prev || []), ...data])), setLast(meta?.pagination?.last_page ?? 1)))
      .catch(() => setReviews([]))
  }, [id, page, live, bump])

  if (error)
    return (
      <DashboardShell active="Recycling Centers">
        <Empty title={error}>
          <Link to="/recycling-centers" className="font-semibold text-forest underline">
            Back to recycling centers
          </Link>
        </Empty>
      </DashboardShell>
    )

  return (
    <DashboardShell active="Recycling Centers">
      {!center ? (
        <div className="space-y-4">
          <Loading h="h-28" />
          <Loading h="h-72" />
        </div>
      ) : (
        <div className="space-y-4">
          <Link to="/recycling-centers" className="text-xs font-semibold text-forest underline">
            ← All centers
          </Link>
          <header className={`${panel} flex flex-col gap-4 p-5 sm:flex-row`}>
            {center.photo_url && <img src={center.photo_url} alt="" className="h-32 w-full rounded-xl object-cover sm:w-48" />}
            <div className="min-w-0 flex-1 space-y-2">
              <p className="text-xs font-semibold text-ink/50">{center.center_code}</p>
              <h1 className="font-serif text-3xl text-forest">{center.name}</h1>
              <p className="text-sm text-ink/70">{center.location_text}</p>
              <div className="flex flex-wrap items-center gap-2">
                <OperatingBadge status={center.operating_status} />
                {center.operating_status === 'open' && <OpenBadge open={center.open} />}
                <NextOpen open={center.open} />
              </div>
              {center.status_note && <p className="text-sm text-ink/70">{center.status_note}</p>}
              {center.reopens_on && <p className="text-sm text-ink/70">Reopens {fmtDate(center.reopens_on)}</p>}
              <RatingSummary rating={center.rating} />
              <div className="flex flex-wrap gap-3 pt-1 text-sm font-semibold">
                {center.phone && (
                  <a className="btn-outline px-4 py-2 text-xs" href={`tel:${center.phone.replace(/\s/g, '')}`}>
                    ☎ Call {center.phone}
                  </a>
                )}
                {center.navigate_url && (
                  <a className="btn-primary px-4 py-2 text-xs" href={center.navigate_url} target="_blank" rel="noopener noreferrer">
                    Directions ↗
                  </a>
                )}
                {center.website && (
                  <a className="px-1 py-2 text-xs text-forest underline" href={center.website} target="_blank" rel="noopener noreferrer">
                    Website ↗
                  </a>
                )}
              </div>
            </div>
          </header>

          <div className="grid gap-4 lg:grid-cols-2">
            <section className={`${panel} p-5`} aria-labelledby="hours-h">
              <h2 id="hours-h" className="mb-2 font-serif text-xl text-forest">
                Opening hours
              </h2>
              <WeekTable week={center.week} special={center.special_hours} />
            </section>
            <section className={`${panel} h-72 overflow-hidden lg:h-auto`} aria-label="Map">
              <CentersMap centers={[center]} selectedId={center.id} />
            </section>
          </div>

          {center.description && (
            <section className={`${panel} p-5`}>
              <h2 className="mb-1 font-serif text-xl text-forest">About</h2>
              <p className="whitespace-pre-line text-sm text-ink/80">{center.description}</p>
            </section>
          )}

          <section className={`${panel} p-5`} aria-labelledby="mat-h">
            <h2 id="mat-h" className="mb-2 font-serif text-xl text-forest">
              Accepted materials
            </h2>
            <MaterialsList materials={center.materials} />
          </section>

          <section className={`${panel} space-y-3 p-5`} aria-labelledby="rev-h">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <h2 id="rev-h" className="font-serif text-xl text-forest">
                Reviews
              </h2>
              <RatingSummary rating={center.rating} />
            </div>
            <MyReview center={center} onChanged={() => (setPage(1), refresh())} />
            {!reviews ? (
              <Loading h="h-24" />
            ) : reviews.length === 0 ? (
              <p className="text-sm text-ink/60">No reviews yet</p>
            ) : (
              <ul className="divide-y divide-ink/10">
                {reviews.map((r) => (
                  <ReviewItem key={r.id} r={r} />
                ))}
              </ul>
            )}
            {page < last && (
              <button type="button" onClick={() => setPage((p) => p + 1)} className="btn-outline px-4 py-2 text-xs">
                More reviews
              </button>
            )}
          </section>
        </div>
      )}
    </DashboardShell>
  )
}
