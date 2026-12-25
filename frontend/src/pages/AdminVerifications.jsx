import { useEffect, useRef, useState } from 'react'
import { adminApproveVerification, adminRejectVerification, adminRevokeVerification, adminVerification, adminVerifications } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { ActionDialog, Empty, Loading, VerificationBadge, firstError, fmtDateTime, inputCls, useBusy, useNotify, useVersion } from '../components/marketplace/mkKit'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

const nextYear = () => {
  const d = new Date()
  d.setFullYear(d.getFullYear() + 1)
  return d.toLocaleDateString('en-CA', { timeZone: 'Asia/Dhaka' })
}

/**
 * /admin/marketplace (STEP 20), organizations.verify: check recycler and NGO applications. Open
 * the documents (private links that last 10 minutes), approve with an end date, or reject or
 * withdraw with a reason the organization sees. Admins who are members of an organization cannot
 * check it (the server refuses).
 */
export default function AdminVerifications() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'organizations.verify')
  const [live, changed] = useVersion(useLiveVersion(['moderation'], { staff: true }))
  const [status, setStatus] = useState('pending')
  const [type, setType] = useState('')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [open, setOpen] = useState(null)
  // Below the two-column layout the detail sits under the list: bring it into view.
  const detailRef = useRef(null)
  useEffect(() => {
    if (open && window.matchMedia('(max-width: 1279px)').matches) detailRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }, [open])

  useEffect(() => setPage(1), [status, type])
  useEffect(() => {
    if (!allowed) return
    let on = true
    adminVerifications({ status: status || undefined, type: type || undefined, page }).then((r) => on && (setRes(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [allowed, status, type, page, live])

  if (!allowed) return <DashboardShell active="Verifications"><p className={`${panel} p-6 text-sm`}>You do not have access to organization checks.</p></DashboardShell>

  return (
    <DashboardShell active="Verifications">
      <h1 className="font-serif text-4xl text-forest">Organization checks</h1>
      <p className="mt-1 max-w-2xl text-sm text-ink/70">Recyclers and NGOs apply with a licence and documents. Approve only what you can check. The badge is calculated from your decision.</p>
      <div className="mt-4 flex flex-wrap gap-3">
        <label className="text-xs font-semibold">Status
          <select value={status} onChange={(e) => setStatus(e.target.value)} className={inputCls}>
            <option value="">All</option><option value="pending">Waiting</option><option value="approved">Verified</option><option value="rejected">Not approved</option><option value="expired">Expired</option><option value="revoked">Withdrawn</option>
          </select>
        </label>
        <label className="text-xs font-semibold">Type
          <select value={type} onChange={(e) => setType(e.target.value)} className={inputCls}><option value="">All</option><option value="recycler">Recycler</option><option value="ngo">NGO</option></select>
        </label>
      </div>
      <div className="mt-5 grid grid-cols-1 gap-5 xl:grid-cols-5">
        <section className="xl:col-span-2" aria-label="Applications" aria-live="polite">
          {error ? <FormError message={error} /> : !res ? <Loading h="h-64" /> : res.data.length === 0 ? <Empty title="Nothing here">No applications with this filter.</Empty> : (
            <div className={`${panel} p-2`}>
              <ul className="divide-y divide-ink/[0.06]">
                {res.data.map((v) => (
                  <li key={v.id}>
                    <button onClick={() => setOpen(v.id)} aria-current={open === v.id} className={`flex w-full flex-wrap items-center justify-between gap-2 rounded-xl px-3 py-3 text-left hover:bg-sage-50 ${open === v.id ? 'bg-sage-50' : ''}`}>
                      <span className="min-w-0">
                        <span className="block truncate font-semibold text-forest">{v.organization?.name ?? '–'}</span>
                        <span className="text-xs text-ink/60">{v.type === 'ngo' ? 'NGO' : 'Recycler'} · {v.applicant?.name} · {fmtDateTime(v.applied_at)}</span>
                      </span>
                      <VerificationBadge status={v.status} />
                    </button>
                  </li>
                ))}
              </ul>
              {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
            </div>
          )}
        </section>
        <section ref={detailRef} className="xl:col-span-3" aria-label="Application">
          {open ? <Detail id={open} live={live} onChanged={changed} /> : <p className={`${panel} p-6 text-sm text-ink/60`}>Choose an application to check it.</p>}
        </section>
      </div>
    </DashboardShell>
  )
}

function Detail({ id, live, onChanged }) {
  const toast = useNotify(onChanged)
  const [v, setV] = useState(null)
  const [error, setError] = useState('')
  const [act, setAct] = useState(null)
  const [until, setUntil] = useState(nextYear())
  const [busy, run] = useBusy()

  useEffect(() => {
    let on = true
    setV(null)
    adminVerification(id).then((r) => on && (setV(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [id, live])

  if (error) return <FormError message={error} />
  if (!v) return <Loading h="h-64" />
  const d = v.organization_detail ?? {}
  const done = (msg) => () => (toast(msg), setAct(null))
  const fail = (e) => (toast(firstError(e), 'error'), setAct(null))

  return (
    <div className={`${panel} space-y-4 p-5`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="text-xs uppercase tracking-wide text-ink/55">{v.type === 'ngo' ? 'NGO' : 'Recycler'}</p>
          <h2 className="font-serif text-2xl text-forest">{v.organization?.name}</h2>
          <p className="text-xs text-ink/60">Applied by {v.applicant?.name} · {fmtDateTime(v.applied_at)}{v.reviewed_at ? ` · decided ${fmtDateTime(v.reviewed_at)}` : ''}</p>
        </div>
        <VerificationBadge status={v.status} size="lg" />
      </div>
      <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
        <div><dt className="text-xs text-ink/55">Licence or registration number</dt><dd className="font-mono">{v.license_number}</dd></div>
        <div><dt className="text-xs text-ink/55">Organization registration number</dt><dd>{d.registration_number || '–'}</dd></div>
        <div><dt className="text-xs text-ink/55">Contact person</dt><dd>{d.contact_person || '–'}</dd></div>
        <div><dt className="text-xs text-ink/55">Email · phone</dt><dd className="break-all">{d.email || '–'} · {d.phone || '–'}</dd></div>
        <div><dt className="text-xs text-ink/55">Service area</dt><dd>{v.service_area || '–'}</dd></div>
        <div><dt className="text-xs text-ink/55">Materials</dt><dd>{v.materials_names?.length ? v.materials_names.join(', ') : '–'}</dd></div>
        {d.description && <div className="sm:col-span-2"><dt className="text-xs text-ink/55">About</dt><dd className="whitespace-pre-line">{d.description}</dd></div>}
        {v.expires_on && <div><dt className="text-xs text-ink/55">Valid until</dt><dd>{v.expires_on}</dd></div>}
        {v.reason && <div className="sm:col-span-2"><dt className="text-xs text-ink/55">Reason given</dt><dd>{v.reason}</dd></div>}
      </dl>
      <div>
        <p className="text-xs text-ink/55">Documents (links last 10 minutes)</p>
        {v.document_links?.length ? (
          <ul className="mt-1 space-y-1 text-sm">{v.document_links.map((doc) => <li key={doc.url}><a href={doc.url} target="_blank" rel="noopener noreferrer" className="text-forest underline">{doc.name}</a></li>)}</ul>
        ) : <p className="mt-1 text-sm text-[#8A2414]">No documents found.</p>}
      </div>
      <div className="flex flex-wrap gap-2 border-t border-ink/[0.06] pt-4">
        {v.status === 'pending' && <>
          <button onClick={() => setAct('approve')} disabled={busy} className="btn-primary px-4 py-2 text-sm">Approve</button>
          <button onClick={() => setAct('reject')} disabled={busy} className="btn-outline px-4 py-2 text-sm">Reject</button>
        </>}
        {v.status === 'approved' && <button onClick={() => setAct('revoke')} disabled={busy} className="btn-outline px-4 py-2 text-sm text-[#8A2414]">Withdraw verification</button>}
      </div>

      <ActionDialog open={act === 'approve'} title={`Approve ${v.organization?.name}?`} confirmLabel="Approve" busy={busy} onCancel={() => setAct(null)}
        onConfirm={() => run(() => adminApproveVerification(v.id, until).then(done('Verified.')).catch(fail))}
        extra={<label className="mt-3 block text-sm font-semibold">Valid until<input type="date" value={until} onChange={(e) => setUntil(e.target.value)} className={inputCls} /></label>}>
        <p>Only approve when the licence and documents match this organization. The owners are warned 30 days before it ends.</p>
      </ActionDialog>
      <ActionDialog open={act === 'reject'} title="Reject this application?" confirmLabel="Reject" danger reason reasonLabel="Reason (the organization sees it)" busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRejectVerification(v.id, reason).then(() => (reset(), done('Rejected.')())).catch(fail))}>
        <p>The organization can apply again with better documents.</p>
      </ActionDialog>
      <ActionDialog open={act === 'revoke'} title="Withdraw this verification?" confirmLabel="Withdraw" danger reason reasonLabel="Reason (the organization sees it)" busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRevokeVerification(v.id, reason).then(() => (reset(), done('Withdrawn.')())).catch(fail))}>
        <p>The badge is removed at once. They can finish open orders, but cannot buy until checked again.</p>
      </ActionDialog>
    </div>
  )
}
