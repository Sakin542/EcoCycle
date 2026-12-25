import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { blockUser, deleteMarketplacePhoto, marketplaceListing, marketplaceListingAction } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import {
  ActionDialog, ListingBadge, ListingCard, Loading, ReportButton, SafetyNote, VerifiedBadge, bdt, firstError, kg, perKg, placeText, useBusy, useNotify, useVersion,
} from '../components/marketplace/mkKit'
import { useLiveVersion } from '../live'

/**
 * /dashboard/marketplace/listings/:id (STEP 20): photos, price with today's reference price (and
 * a warning when far away), kg, area (rounded, never the exact place), the other side with a
 * calculated badge, matching listings, report and block. Owners manage their listing here.
 * Part B adds offers and chat.
 */
export default function MarketplaceListingDetail() {
  const { id } = useParams()
  const nav = useNavigate()
  const [live, changed] = useVersion(useLiveVersion(['marketplace'], { staff: true, id }))
  const toast = useNotify(changed)
  const [l, setL] = useState(null)
  const [error, setError] = useState('')
  const [photo, setPhoto] = useState(0)
  const [act, setAct] = useState(null)
  const [busy, run] = useBusy()

  useEffect(() => {
    let on = true
    marketplaceListing(id).then((r) => on && (setL(r), setError(''))).catch((e) => on && setError(e.status === 404 ? 'This listing is not available.' : firstError(e)))
    return () => {
      on = false
    }
  }, [id, live])

  const doAction = (action, msg) => run(() => marketplaceListingAction(id, action).then(() => (toast(msg), setAct(null))).catch((e) => toast(firstError(e), 'error')))

  return (
    <DashboardShell active="Marketplace">
      <Link to="/dashboard/marketplace" className="text-sm text-forest underline">← Marketplace</Link>
      {error ? <div className="mt-4"><FormError message={error} /></div> : !l ? <div className="mt-4"><Loading h="h-96" /></div> : (
        <div className="mt-3 grid grid-cols-1 gap-5 lg:grid-cols-5">
          <section className="lg:col-span-3" aria-label="Photos">
            <div className={`${panel} overflow-hidden p-0`}>
              {l.photos.length ? <img src={l.photos[photo]?.url} alt={`Photo ${photo + 1} of ${l.title}`} className="aspect-[4/3] w-full object-cover" /> : (
                <div className="grid aspect-[4/3] place-items-center text-6xl text-forest/30" aria-hidden="true">{l.kind === 'buy' ? '⇄' : '♻'}</div>
              )}
            </div>
            {l.photos.length > 1 && (
              <div className="mt-2 flex gap-2 overflow-x-auto pb-1" role="list" aria-label="All photos">
                {l.photos.map((p, i) => (
                  <div key={p.id} role="listitem" className="relative shrink-0">
                    <button type="button" onClick={() => setPhoto(i)} aria-label={`Show photo ${i + 1}`} aria-current={i === photo}
                      className={`h-16 w-20 overflow-hidden rounded-lg ring-2 ${i === photo ? 'ring-forest' : 'ring-transparent'}`}><img src={p.url} alt="" className="h-full w-full object-cover" /></button>
                    {l.is_own && l.photos.length > 1 && <button type="button" onClick={() => run(() => deleteMarketplacePhoto(id, p.id).then(() => (setPhoto(0), toast('Photo removed.'))).catch((e) => toast(firstError(e), 'error')))}
                      className="absolute -right-1 -top-1 grid h-5 w-5 place-items-center rounded-full bg-white text-xs shadow ring-1 ring-ink/10" aria-label={`Remove photo ${i + 1}`}>×</button>}
                  </div>
                ))}
              </div>
            )}
            {l.description && <section className={`${panel} mt-4 p-5`}><h2 className="font-serif text-xl text-forest">Details</h2><p className="mt-2 whitespace-pre-line text-sm text-ink/80">{l.description}</p></section>}
          </section>

          <aside className="space-y-4 lg:col-span-2">
            <section className={`${panel} p-5`}>
              <div className="flex flex-wrap items-center gap-2"><span className="rounded-full bg-sage-50 px-2.5 py-0.5 text-[11px] font-semibold text-forest">{l.kind_label}</span><ListingBadge status={l.status} />{l.hidden && <span className="text-xs text-[#8A2414]">Hidden for a check</span>}</div>
              <h1 className="mt-2 font-serif text-3xl text-forest">{l.title}</h1>
              <p className="text-xs text-ink/55"><span className="font-mono">{l.code}</span> · until {l.available_until}</p>
              <p className="mt-3 font-serif text-3xl">{perKg(l.price_per_kg)}</p>
              <p className="text-sm text-ink/70">{l.negotiable ? 'Price can be discussed' : 'Fixed price'} · {kg(l.remaining_kg)} available{l.minimum_kg ? ` · at least ${kg(l.minimum_kg)}` : ''}</p>
              {l.reference_price && <p className="mt-2 text-xs text-ink/60">Today&apos;s EcoCycle center price: {bdt(l.reference_price.price_per_kg)}/kg for grade {l.reference_price.grade}{l.reference_price.is_sample ? ' (example price)' : ''}. A reference only.</p>}
              {l.price_warning && <p className="mt-2 rounded-lg bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]"><span aria-hidden="true">⚠ </span>{l.price_warning.message}</p>}
              <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                <div><dt className="text-xs text-ink/55">Material</dt><dd>{l.category?.name}{l.item ? ` · ${l.item.name}` : ''}</dd></div>
                <div><dt className="text-xs text-ink/55">Grade</dt><dd>{l.expected_grade ? `${l.expected_grade} (${l.grade_note.toLowerCase()})` : '–'}</dd></div>
                <div className="col-span-2"><dt className="text-xs text-ink/55">Area</dt><dd>{placeText(l.location)}, {l.location.division}{l.location.approx ? <span className="block text-xs text-ink/55">Shown about 1 km from the real place. The exact place is shared only after an order.</span> : null}</dd></div>
              </dl>
            </section>

            <section className={`${panel} p-5`} aria-label={l.kind === 'sell' ? 'Seller' : 'Buyer'}>
              <p className="text-xs text-ink/55">{l.kind === 'sell' ? 'Seller' : 'Buyer'}</p>
              <p className="font-semibold">{l.party.organization ? <Link className="text-forest underline" to={`/dashboard/marketplace/organizations/${l.party.organization.id}`}>{l.party.organization.name}</Link> : l.party.center?.name ?? l.party.first_name}</p>
              <div className="mt-1"><VerifiedBadge party={l.party} /></div>
              {!l.is_own && (
                <div className="mt-3 flex flex-wrap gap-3">
                  <ReportButton type="listing" id={l.id} />
                  <button type="button" onClick={() => setAct('block')} className="text-xs text-ink/60 underline">Block this person</button>
                </div>
              )}
              <SafetyNote className="mt-3" />
            </section>

            {l.is_own && (
              <section className={`${panel} p-5`} aria-label="Manage your listing">
                <h2 className="font-serif text-xl text-forest">Your listing</h2>
                {l.status === 'in_review' && <p className="mt-1 text-sm text-[#7A4A05]">We are checking your post. It becomes visible once it is checked.</p>}
                <div className="mt-3 flex flex-wrap gap-2">
                  {['draft', 'in_review', 'active', 'paused'].includes(l.status) && <Link to={`/dashboard/marketplace/listings/${l.id}/edit`} className="btn-outline px-3 py-1.5 text-xs">Edit</Link>}
                  {['draft', 'paused'].includes(l.status) && <button disabled={busy} onClick={() => doAction('publish', 'Published.')} className="btn-primary px-3 py-1.5 text-xs">Publish</button>}
                  {l.status === 'active' && <button disabled={busy} onClick={() => doAction('pause', 'Paused.')} className="btn-outline px-3 py-1.5 text-xs">Pause</button>}
                  {['active', 'expired', 'paused'].includes(l.status) && <button disabled={busy} onClick={() => doAction('renew', 'Renewed for 30 days.')} className="btn-outline px-3 py-1.5 text-xs">Renew 30 days</button>}
                  {l.status !== 'removed' && <button onClick={() => setAct('remove')} className="px-3 py-1.5 text-xs text-[#8A2414] underline">Remove</button>}
                </div>
              </section>
            )}
          </aside>

          {l.matches?.length > 0 && (
            <section className="lg:col-span-5" aria-label="Matching listings">
              <h2 className="mb-3 font-serif text-2xl text-forest">{l.kind === 'sell' ? 'Buyers looking for this' : 'Matching materials for sale'}</h2>
              <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">{l.matches.map((m) => <li key={m.id} className="min-w-0"><ListingCard l={m} /></li>)}</ul>
            </section>
          )}
        </div>
      )}
      <ActionDialog open={act === 'remove'} title="Remove this listing?" confirmLabel="Remove" danger busy={busy} onCancel={() => setAct(null)} onConfirm={() => doAction('remove', 'Listing removed.')}>
        <p>It will no longer be shown. This cannot be undone here.</p>
      </ActionDialog>
      <ActionDialog open={act === 'block'} title="Block this person?" confirmLabel="Block" danger busy={busy} onCancel={() => setAct(null)}
        onConfirm={() => run(() => blockUser(l.party.user_id).then(() => (toast('Blocked.'), nav('/dashboard/marketplace'))).catch((e) => toast(firstError(e), 'error')))}>
        <p>You will not see each other&apos;s listings, offers or messages.</p>
      </ActionDialog>
    </DashboardShell>
  )
}
