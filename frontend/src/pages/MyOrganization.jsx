import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { applyVerification, marketplaceMaterials, myOrganizations, updateOrganization } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { ActionDialog, Loading, VerificationBadge, firstError, fmtDateTime, inputCls, labelCls, useBusy, useNotify, useVersion } from '../components/marketplace/mkKit'
import { useLiveVersion } from '../live'

const MAX_DOCS = 4
const DOC_TYPES = 'application/pdf,image/jpeg,image/png'

/**
 * /dashboard/marketplace/organization (STEP 20): apply to become a verified recycler or NGO (you
 * become the owner of a new organization), follow the check, apply again after a rejection or
 * expiry, and change the details. A new name, registration number or document needs a new check;
 * the badge comes back only after an admin approves it. A verified, active EcoCycle center can
 * already buy without applying.
 */
export default function MyOrganization() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'marketplace.use')
  const [live, changed] = useVersion(useLiveVersion(['marketplace'], { staff: true }))
  const [orgs, setOrgs] = useState(null)
  const [materials, setMaterials] = useState([])
  const [error, setError] = useState('')
  const [applying, setApplying] = useState(null) // null | 'new' | org

  useEffect(() => {
    if (!allowed) return
    marketplaceMaterials().then(setMaterials).catch(() => {})
  }, [allowed])
  useEffect(() => {
    if (!allowed) return
    let on = true
    myOrganizations().then((r) => on && (setOrgs(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [allowed, live])

  if (!allowed) return <DashboardShell active="Marketplace"><p className={`${panel} p-6 text-sm`}>The marketplace is not available for your account.</p></DashboardShell>

  return (
    <DashboardShell active="Marketplace">
      <Link to="/dashboard/marketplace" className="text-sm text-forest underline">← Marketplace</Link>
      <div className="mt-2 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">My organization</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Verified recyclers can post buyer requests and buy materials. Verified NGOs can accept donations from the reuse board. An EcoCycle admin checks your licence and documents.</p>
        </div>
        {orgs && applying !== 'new' && <button onClick={() => setApplying('new')} className="btn-primary px-4 py-2 text-sm">Apply with a new organization</button>}
      </div>

      {error ? <div className="mt-4"><FormError message={error} /></div> : !orgs ? <div className="mt-4"><Loading h="h-48" /></div> : (
        <div className="mt-5 space-y-5">
          {applying && <ApplyForm org={applying === 'new' ? null : applying} materials={materials} onDone={() => (setApplying(null), changed())} onCancel={() => setApplying(null)} />}
          {orgs.length === 0 && !applying && (
            <section className={`${panel} p-6 text-sm`}>
              <p className="font-semibold">You do not manage an organization yet.</p>
              <p className="mt-1 text-ink/70">Apply as a recycler or NGO. You become its owner. If you run an EcoCycle recycling center that is verified and active, you can already post buyer requests without applying.</p>
              <button onClick={() => setApplying('new')} className="btn-primary mt-3 px-4 py-2 text-sm">Apply now</button>
            </section>
          )}
          {orgs.map((o) => <OrgCard key={o.id} o={o} materials={materials} onApply={() => setApplying(o)} onChanged={changed} />)}
        </div>
      )}
    </DashboardShell>
  )
}

function OrgCard({ o, onApply, onChanged }) {
  const [editing, setEditing] = useState(false)
  const latest = o.verifications?.[0]
  const canApplyAgain = !latest || ['rejected', 'expired', 'revoked'].includes(latest.status)
  const warnSoon = o.verified_until && (new Date(o.verified_until) - new Date()) / 86400000 <= 30
  return (
    <section className={`${panel} p-5`} aria-label={o.name}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-xs uppercase tracking-wide text-ink/55">{o.type === 'ngo' ? 'NGO' : o.type === 'recycler' ? 'Recycler' : o.type}</p>
          <h2 className="font-serif text-2xl text-forest"><Link to={`/dashboard/marketplace/organizations/${o.id}`} className="underline-offset-2 hover:underline">{o.name}</Link></h2>
          <div className="mt-1 flex flex-wrap items-center gap-2">
            {o.verified ? <span className="inline-flex items-center gap-1 rounded-full bg-[#1F5C2E] px-2.5 py-0.5 text-[11px] font-semibold text-white"><span aria-hidden="true">✔</span>{o.badge}</span> : latest && <VerificationBadge status={latest.status} />}
            {o.verified_until && <span className="text-xs text-ink/60">valid until {o.verified_until}</span>}
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          <button onClick={() => setEditing((x) => !x)} className="btn-outline px-3 py-1.5 text-xs">{editing ? 'Close' : 'Change details'}</button>
          {canApplyAgain && ['recycler', 'ngo'].includes(o.type) && <button onClick={onApply} className="btn-primary px-3 py-1.5 text-xs">{latest ? 'Apply again' : 'Apply for a check'}</button>}
        </div>
      </div>
      {warnSoon && <p className="mt-3 rounded-lg bg-[#FDF3E1] px-3 py-2 text-xs text-[#7A4A05]"><span aria-hidden="true">⚠ </span>Your verification ends on {o.verified_until}. Apply again with a current licence to keep buying.</p>}
      {latest?.status === 'expired' && <p className="mt-3 rounded-lg bg-[#FDE8E4] px-3 py-2 text-xs text-[#8A2414]">Your verification expired. You can finish open orders, but cannot buy or accept donations until it is checked again.</p>}
      {latest?.status === 'rejected' && latest.reason && <p className="mt-3 text-sm text-[#8A2414]">Not approved: {latest.reason}</p>}
      {latest?.status === 'revoked' && latest.reason && <p className="mt-3 text-sm text-ink/70">{latest.reason}</p>}
      {latest?.status === 'pending' && <p className="mt-3 text-sm text-[#7A4A05]">An admin is checking your application. We will tell you when it is decided.</p>}

      {editing && <EditForm o={o} onDone={() => (setEditing(false), onChanged())} />}

      {o.verifications?.length > 0 && (
        <details className="mt-4">
          <summary className="cursor-pointer text-sm font-semibold text-forest">All checks ({o.verifications.length})</summary>
          <ul className="mt-2 divide-y divide-ink/[0.06] text-sm">
            {o.verifications.map((v) => (
              <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span className="min-w-0">Licence <span className="font-mono">{v.license_number}</span> · {v.documents} document{v.documents === 1 ? '' : 's'} · applied {fmtDateTime(v.applied_at)}{v.expires_on ? ` · until ${v.expires_on}` : ''}</span>
                <VerificationBadge status={v.status} />
              </li>
            ))}
          </ul>
        </details>
      )}
    </section>
  )
}

function DocsPicker({ docs, setDocs, error }) {
  return (
    <div>
      <p className={labelCls}>Licence or registration documents (PDF, JPG or PNG, up to {MAX_DOCS})</p>
      <ul className="mt-2 space-y-1 text-sm">
        {docs.map((d, i) => (
          <li key={`${d.name}-${i}`} className="flex items-center justify-between gap-2 rounded-lg bg-sage-50 px-3 py-1.5">
            <span className="truncate">{d.name}</span>
            <button type="button" onClick={() => setDocs(docs.filter((_, j) => j !== i))} className="text-xs text-[#8A2414] underline" aria-label={`Remove ${d.name}`}>Remove</button>
          </li>
        ))}
      </ul>
      {docs.length < MAX_DOCS && (
        <label className="btn-outline mt-2 inline-flex cursor-pointer px-3 py-1.5 text-xs focus-within:ring-2 focus-within:ring-forest">
          Add document
          <input type="file" accept={DOC_TYPES} multiple className="sr-only" onChange={(e) => (setDocs([...docs, ...e.target.files].slice(0, MAX_DOCS)), (e.target.value = ''))} />
        </label>
      )}
      <p className="mt-1 text-xs text-ink/55">Only EcoCycle admins can open these files.</p>
      {error && <p className="mt-1 text-xs text-[#8A2414]">{error}</p>}
    </div>
  )
}

function ApplyForm({ org, materials, onDone, onCancel }) {
  const toast = useNotify(onDone)
  const [busy, run] = useBusy()
  const [docs, setDocs] = useState([])
  const [errors, setErrors] = useState({})
  const [f, setF] = useState({ name: '', type: org?.type === 'ngo' ? 'ngo' : 'recycler', registration_number: '', email: '', phone: '', description: '', license_number: '', materials: [], service_area: '' })
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value })
  const toggle = (id) => setF({ ...f, materials: f.materials.includes(id) ? f.materials.filter((x) => x !== id) : [...f.materials, id] })

  const submit = (e) => {
    e.preventDefault()
    const errs = {}
    if (!org && f.name.trim().length < 3) errs.name = 'Write the organization name.'
    if (f.license_number.trim().length < 3) errs.license_number = 'Write the licence or registration number.'
    if (f.type === 'recycler' && f.materials.length === 0) errs.materials = 'Choose the materials you buy.'
    if (docs.length === 0) errs.documents = 'Add your licence or registration document.'
    setErrors(errs)
    if (Object.keys(errs).length) return
    const body = { type: f.type, license_number: f.license_number.trim(), service_area: f.service_area.trim() || undefined, materials: f.type === 'recycler' ? f.materials : undefined }
    if (org) body.organization_id = org.id
    else Object.assign(body, { name: f.name.trim(), registration_number: f.registration_number.trim() || undefined, email: f.email.trim() || undefined, phone: f.phone.trim() || undefined, description: f.description.trim() || undefined })
    run(() => applyVerification(body, docs).then(() => toast('Application sent. An admin will check it.')).catch((x) => (setErrors(x.fields ?? {}), toast(firstError(x), 'error'))))
  }
  const fe = (k) => errors[k] && <span className="mt-1 block text-xs font-normal text-[#8A2414]">{errors[k]}</span>

  return (
    <form onSubmit={submit} noValidate className={`${panel} space-y-4 p-5`} aria-label="Apply for verification">
      <h2 className="font-serif text-2xl text-forest">{org ? `Apply for a check: ${org.name}` : 'Apply with a new organization'}</h2>
      {!org && (
        <fieldset>
          <legend className={labelCls}>Type</legend>
          <div className="mt-2 flex flex-wrap gap-4 text-sm">
            <label className="flex items-center gap-2"><input type="radio" name="org-type" value="recycler" checked={f.type === 'recycler'} onChange={set('type')} />Recycler (buys materials)</label>
            <label className="flex items-center gap-2"><input type="radio" name="org-type" value="ngo" checked={f.type === 'ngo'} onChange={set('type')} />NGO (accepts donations)</label>
          </div>
        </fieldset>
      )}
      {!org && (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <label className={labelCls}>Organization name<input value={f.name} onChange={set('name')} maxLength={150} className={inputCls} />{fe('name')}</label>
          <label className={labelCls}>Registration number (optional)<input value={f.registration_number} onChange={set('registration_number')} maxLength={60} className={inputCls} /></label>
          <label className={labelCls}>Email (optional, not shown publicly)<input type="email" value={f.email} onChange={set('email')} className={inputCls} />{fe('email')}</label>
          <label className={labelCls}>Phone (optional, not shown publicly)<input type="tel" value={f.phone} onChange={set('phone')} maxLength={30} className={inputCls} /></label>
          <label className={`${labelCls} sm:col-span-2`}>About (optional)<textarea value={f.description} onChange={set('description')} maxLength={1000} rows={3} className={inputCls} /></label>
        </div>
      )}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <label className={labelCls}>Licence or registration number<input value={f.license_number} onChange={set('license_number')} maxLength={80} className={inputCls} />{fe('license_number')}</label>
        <label className={labelCls}>Service area (optional)<input value={f.service_area} onChange={set('service_area')} maxLength={255} placeholder="Dhaka and Gazipur" className={inputCls} /></label>
      </div>
      {f.type === 'recycler' && (
        <fieldset>
          <legend className={labelCls}>Materials you buy</legend>
          <div className="mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-3">
            {materials.map((m) => <label key={m.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.materials.includes(m.id)} onChange={() => toggle(m.id)} />{m.name}</label>)}
          </div>
          {fe('materials')}
        </fieldset>
      )}
      <DocsPicker docs={docs} setDocs={setDocs} error={errors.documents} />
      <div className="flex flex-wrap gap-2">
        <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-sm">{busy ? 'Sending…' : 'Send application'}</button>
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-sm">Cancel</button>
      </div>
    </form>
  )
}

function EditForm({ o, onDone }) {
  const toast = useNotify(onDone)
  const [busy, run] = useBusy()
  const [docs, setDocs] = useState([])
  const [confirm, setConfirm] = useState(false)
  const d = o.details ?? {}
  const [f, setF] = useState({ name: o.name, registration_number: d.registration_number ?? '', contact_person: d.contact_person ?? '', email: d.email ?? '', phone: d.phone ?? '', description: o.description ?? '' })
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value })
  const identity = f.name.trim() !== o.name || (f.registration_number || '') !== (d.registration_number || '') || docs.length > 0
  const save = () => {
    const body = { name: f.name.trim(), registration_number: f.registration_number.trim() || null, contact_person: f.contact_person.trim() || null, email: f.email.trim() || null, phone: f.phone.trim() || null, description: f.description.trim() || null }
    run(() => updateOrganization(o.id, body, docs).then(() => (setConfirm(false), toast(identity && o.verified ? 'Saved. A new check is needed before the badge comes back.' : 'Saved.'))).catch((x) => (setConfirm(false), toast(firstError(x), 'error'))))
  }
  return (
    <form onSubmit={(e) => (e.preventDefault(), identity && (o.verified || o.verifications?.some((v) => v.status === 'pending')) ? setConfirm(true) : save())} noValidate className="mt-4 space-y-3 rounded-xl bg-sage-50/60 p-4">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <label className={labelCls}>Name<input value={f.name} onChange={set('name')} maxLength={150} className={inputCls} /></label>
        <label className={labelCls}>Registration number<input value={f.registration_number} onChange={set('registration_number')} maxLength={60} className={inputCls} /></label>
        <label className={labelCls}>Contact person<input value={f.contact_person} onChange={set('contact_person')} maxLength={120} className={inputCls} /></label>
        <label className={labelCls}>Email<input type="email" value={f.email} onChange={set('email')} className={inputCls} /></label>
        <label className={labelCls}>Phone<input type="tel" value={f.phone} onChange={set('phone')} maxLength={30} className={inputCls} /></label>
        <label className={`${labelCls} sm:col-span-2`}>About<textarea value={f.description} onChange={set('description')} maxLength={1000} rows={3} className={inputCls} /></label>
      </div>
      <DocsPicker docs={docs} setDocs={setDocs} />
      {identity && <p className="text-xs text-[#7A4A05]"><span aria-hidden="true">⚠ </span>A new name, registration number or document needs a new check by an admin.</p>}
      <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-sm">{busy ? 'Saving…' : 'Save'}</button>
      <ActionDialog open={confirm} title="Save and ask for a new check?" confirmLabel="Save" busy={busy} onCancel={() => setConfirm(false)} onConfirm={save}>
        <p>The verified badge is removed until an admin checks the new details. You can finish open orders meanwhile.</p>
      </ActionDialog>
    </form>
  )
}
