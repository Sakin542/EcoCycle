import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { marketplaceOrganization } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Empty, ListingCard, Loading, VerificationBadge, firstError } from '../components/marketplace/mkKit'
import { useLiveVersion } from '../live'

/**
 * /dashboard/marketplace/organizations/:id (STEP 20): a recycler's or NGO's public profile. The
 * badge is calculated by the server from a valid, approved check, never typed. Shows materials,
 * service area, ratings ("No ratings yet" until there are some) and open buyer requests. No phone
 * or email is shown here.
 */
export default function OrganizationProfile() {
  const { id } = useParams()
  const live = useLiveVersion(['marketplace'], { staff: true, id })
  const [o, setO] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    let on = true
    marketplaceOrganization(id).then((r) => on && (setO(r), setError(''))).catch((e) => on && setError(e.status === 404 ? 'This organization is not available.' : firstError(e)))
    return () => {
      on = false
    }
  }, [id, live])

  return (
    <DashboardShell active="Marketplace">
      <Link to="/dashboard/marketplace" className="text-sm text-forest underline">← Marketplace</Link>
      {error ? <div className="mt-4"><FormError message={error} /></div> : !o ? <div className="mt-4"><Loading h="h-64" /></div> : (
        <div className="mt-3 space-y-5">
          <section className={`${panel} p-5 sm:p-6`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="text-xs uppercase tracking-wide text-ink/55">{o.type === 'ngo' ? 'NGO' : 'Recycler'}</p>
                <h1 className="font-serif text-4xl text-forest">{o.name}</h1>
                <div className="mt-2 flex flex-wrap items-center gap-2">
                  {o.verified ? (
                    <span className="inline-flex items-center gap-1 rounded-full bg-[#1F5C2E] px-3 py-1 text-xs font-semibold text-white"><span aria-hidden="true">✔</span>{o.badge}</span>
                  ) : <span className="rounded-full bg-ink/5 px-3 py-1 text-xs font-semibold text-ink/70 ring-1 ring-ink/15">Not verified</span>}
                  {o.verified_until && <span className="text-xs text-ink/55">Checked by EcoCycle · valid until {o.verified_until}</span>}
                </div>
              </div>
              <div className="flex flex-wrap items-center gap-3">
                {o.can_manage && <Link to="/dashboard/marketplace/organization" className="btn-outline px-4 py-2 text-sm">Manage</Link>}
              </div>
            </div>
            {o.description && <p className="mt-4 max-w-3xl whitespace-pre-line text-sm text-ink/80">{o.description}</p>}
            <dl className="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div>
                <dt className="text-xs text-ink/55">Materials</dt>
                <dd className="mt-1 flex flex-wrap gap-1">{o.materials?.length ? o.materials.map((m) => <span key={m.id ?? m.name ?? m} className="rounded-full bg-sage-50 px-2.5 py-0.5 text-xs text-forest">{m.name ?? m}</span>) : <span className="text-sm text-ink/60">–</span>}</dd>
              </div>
              <div><dt className="text-xs text-ink/55">Service area</dt><dd className="mt-1 text-sm">{o.service_area || '–'}</dd></div>
              <div>
                <dt className="text-xs text-ink/55">Ratings</dt>
                <dd className="mt-1 text-sm">{o.rating?.count ? <><span className="font-semibold">{o.rating.average}</span> / 5 <span className="text-ink/55">({o.rating.count})</span></> : (o.rating?.label ?? 'No ratings yet')}</dd>
              </div>
            </dl>
          </section>

          <section aria-label="Buyer requests">
            <h2 className="mb-3 font-serif text-2xl text-forest">Open buyer requests</h2>
            {o.buyer_requests?.length ? (
              <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">{o.buyer_requests.map((l) => <li key={l.id} className="min-w-0"><ListingCard l={l} /></li>)}</ul>
            ) : <Empty title="No open requests">This organization is not asking for materials right now.</Empty>}
          </section>

          {o.can_manage && o.verifications?.length > 0 && (
            <section className={`${panel} p-5`} aria-label="Checks">
              <h2 className="font-serif text-xl text-forest">Checks (only you see this)</h2>
              <ul className="mt-2 divide-y divide-ink/[0.06]">
                {o.verifications.map((v) => (
                  <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                    <span>Licence <span className="font-mono">{v.license_number}</span>{v.expires_on ? ` · until ${v.expires_on}` : ''}{v.reason ? ` · ${v.reason}` : ''}</span>
                    <VerificationBadge status={v.status} />
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
