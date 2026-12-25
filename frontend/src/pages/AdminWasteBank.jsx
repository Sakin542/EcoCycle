import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import {
  adminAdjustments, adminApplyCorrection, adminApproveAdjustment, adminApproveDeposit, adminApproveRedemption, adminBankAccount, adminBankAccounts,
  adminBankDeposits, adminCorrections, adminCreateAdjustment, adminDismissCorrection, adminFreezeAccount, adminPayRedemption, adminRecalculateDeposit,
  adminRedemptionReceiver, adminRedemptions, adminRejectAdjustment, adminRejectDeposit, adminRejectRedemption, adminRunBankCheck, adminUnfreezeAccount,
  adminWasteBank,
} from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import {
  ActionDialog, AdjustmentBadge, CorrectionBadge, DepositBadge, Empty, Loading, MONEY_RE, RedemptionBadge, Stat, Tabs, bdt, firstError, fmtDate, fmtDateTime,
  inputCls, labelCls, methodLabel, useBusy, useNotify, useVersion,
} from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

/**
 * /admin/waste-bank (STEP 19), waste-bank.manage: totals and the daily check, deposits to review,
 * payouts, waiting corrections, adjustments that need a second admin, and accounts (ledger,
 * freeze, adjustments and reversals). Every money action is confirmed with the amount and name.
 */
export default function AdminWasteBank() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'waste-bank.manage')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') || 'overview'
  const [live, changed] = useVersion(useLiveVersion(['waste-bank'], { staff: true }))
  const [sum, setSum] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!allowed) return undefined
    let on = true
    adminWasteBank().then((r) => on && (setSum(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [allowed, live])

  if (!allowed) return <DashboardShell active="Waste Bank Admin"><p className={`${panel} p-6 text-sm`}>You do not have access to the waste bank administration.</p></DashboardShell>

  return (
    <DashboardShell active="Waste Bank Admin">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Waste bank</h1>
        <p className="mt-1 text-sm text-ink/70">Residents&apos; balances (৳), deposits, payouts and corrections. You never act on your own account.</p>
      </div>
      {error && <FormError message={error} />}
      <Tabs value={tab} onChange={(t) => setParams(t === 'overview' ? {} : { tab: t })} tabs={[
        ['overview', 'Overview'], ['review', 'Deposits to review', (sum?.deposits_pending_review ?? 0) + (sum?.deposits_pending_price ?? 0)],
        ['redemptions', 'Payouts', sum?.redemptions_open ?? 0], ['corrections', 'Corrections', sum?.corrections_waiting ?? 0],
        ['adjustments', 'Adjustments', sum?.adjustments_pending ?? 0], ['accounts', 'Accounts'],
      ]} />
      {tab === 'overview' && <Overview sum={sum} onChanged={changed} />}
      {tab === 'review' && <Review live={live} onChanged={changed} />}
      {tab === 'redemptions' && <Redemptions live={live} me={user} onChanged={changed} />}
      {tab === 'corrections' && <Corrections live={live} onChanged={changed} />}
      {tab === 'adjustments' && <Adjustments live={live} onChanged={changed} />}
      {tab === 'accounts' && <Accounts live={live} onChanged={changed} />}
    </DashboardShell>
  )
}

function Overview({ sum, onChanged }) {
  const toast = useNotify(onChanged)
  const [busy, run] = useBusy()
  const [check, setCheck] = useState(null)
  const report = check ?? sum?.check
  if (!sum) return <Loading />
  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat strong label="All balances" value={bdt(sum.total_balance)} hint={`${sum.accounts} accounts, ${sum.frozen_accounts} frozen`} />
        <Stat label="On hold" value={bdt(sum.total_held)} hint="Open payout requests" />
        <Stat label="Deposited" value={bdt(sum.total_deposited)} />
        <Stat label="Paid out" value={bdt(sum.total_redeemed)} />
      </div>
      <section className={`${panel} p-5`}>
        <h2 className="font-serif text-2xl text-forest">Rules</h2>
        <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-ink/75">
          <li>Automatic deposits: {sum.deposits_from ? <>for submissions received from <b>{fmtDate(sum.deposits_from)}</b></> : <b>off (WASTE_BANK_DEPOSITS_FROM is empty)</b>}.</li>
          <li>Deposits above {bdt(sum.review_above)} wait for review.</li>
          <li>Adjustments above {bdt(sum.second_approval_above)} need a second admin.</li>
        </ul>
      </section>
      <section className={`${panel} p-5`} aria-label="Ledger check">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="font-serif text-2xl text-forest">Ledger check</h2>
            <p className="text-sm text-ink/65">Runs every night: balances, holds and points against the ledger. It only reports, never repairs.</p>
          </div>
          <button disabled={busy} onClick={() => run(() => adminRunBankCheck().then(setCheck).catch((e) => toast(firstError(e), 'error')))} className="btn-outline px-4 py-2 text-sm disabled:opacity-50">{busy ? 'Checking…' : 'Run the check now'}</button>
        </div>
        {!report ? <p className="mt-3 text-sm text-ink/60">Not run yet.</p> : report.problems.length === 0 ? (
          <p className="mt-3 text-sm text-[#1F5C2E]"><span aria-hidden="true">✓ </span>Everything matches ({report.accounts} accounts, {report.deposits} deposits) · {fmtDateTime(report.checked_at)}</p>
        ) : (
          <div className="mt-3 rounded-xl bg-[#FDE8E4] p-4 text-sm text-[#8A2414] ring-1 ring-[#8A2414]/20">
            <p className="font-semibold"><span aria-hidden="true">✕ </span>{report.problems.length} difference(s) · {fmtDateTime(report.checked_at)}</p>
            <ul className="mt-2 list-disc space-y-1 pl-5">{report.problems.map((p) => <li key={p}>{p}</li>)}</ul>
          </div>
        )}
      </section>
    </div>
  )
}

function useList(fetcher, deps) {
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    let on = true
    fetcher().then((r) => on && (setRes(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps)
  return [res, error]
}

function Review({ live, onChanged }) {
  const toast = useNotify(onChanged)
  const [status, setStatus] = useState('pending_review')
  const [page, setPage] = useState(1)
  const [res, error] = useList(() => adminBankDeposits({ status, page }), [status, page, live])
  const [act, setAct] = useState(null)
  const [busy, run] = useBusy()
  const done = (msg) => (toast(msg), setAct(null))

  return (
    <section className={`${panel} p-5`}>
      <div className="mb-4 flex gap-2">
        {[['pending_review', 'Waiting for review'], ['pending_price', 'Waiting for a price'], ['', 'All']].map(([v, l]) => (
          <button key={v} onClick={() => (setStatus(v), setPage(1))} className={`rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ${status === v ? 'bg-forest text-white ring-forest' : 'ring-ink/15'}`}>{l}</button>
        ))}
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : res.data.length === 0 ? <Empty title="Nothing waiting" /> : (
        <ul className="divide-y divide-ink/[0.06]">
          {res.data.map((d) => (
            <li key={d.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
              <div>
                <p className="font-semibold">{bdt(d.total_value)} · {d.resident?.name} <span className="font-mono text-xs font-normal text-ink/55">{d.deposit_code}</span></p>
                <p className="text-xs text-ink/60">{d.materials || `${d.total_weight_kg} kg`} · {d.center?.name} · received {fmtDate(d.received_on)}</p>
                {d.missing_prices && <p className="mt-1 text-xs text-[#7A4A05]"><span aria-hidden="true">⚠ </span>Missing price: {d.missing_prices.map((m) => `${m.material} grade ${m.grade}`).join(', ')}. <Link className="underline" to="/admin/material-prices?tab=add">Add the price</Link></p>}
              </div>
              <div className="flex items-center gap-2">
                <DepositBadge status={d.status} />
                {d.status === 'pending_review' && <button onClick={() => setAct({ d, kind: 'approve' })} className="btn-primary px-3 py-1.5 text-xs">Credit</button>}
                {d.status === 'pending_price' && <button disabled={busy} onClick={() => run(() => adminRecalculateDeposit(d.id).then(() => toast('Calculated again.')).catch((e) => toast(firstError(e), 'error')))} className="btn-outline px-3 py-1.5 text-xs">Calculate again</button>}
                {['pending_review', 'pending_price'].includes(d.status) && <button onClick={() => setAct({ d, kind: 'reject' })} className="btn-outline px-3 py-1.5 text-xs">Reject</button>}
              </div>
            </li>
          ))}
        </ul>
      )}
      {res?.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
      <ActionDialog open={act?.kind === 'approve'} title="Credit this deposit?" confirmLabel={act ? `Credit ${bdt(act.d.total_value)}` : 'Credit'} busy={busy} onCancel={() => setAct(null)}
        onConfirm={() => run(() => adminApproveDeposit(act.d.id).then(() => done('Deposit credited.')).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>Add <b>{bdt(act.d.total_value)}</b> to <b>{act.d.resident?.name}</b>&apos;s waste bank ({act.d.deposit_code}).</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'reject'} title="Do not credit this deposit?" confirmLabel="Reject" danger reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRejectDeposit(act.d.id, reason).then(() => (reset(), done('Deposit rejected.'))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{act.d.deposit_code}: {bdt(act.d.total_value)} for {act.d.resident?.name}. The resident sees your reason.</p>}
      </ActionDialog>
    </section>
  )
}

function Redemptions({ live, me, onChanged }) {
  const toast = useNotify(onChanged)
  const [status, setStatus] = useState('pending')
  const [page, setPage] = useState(1)
  const [res, error] = useList(() => adminRedemptions({ status: status || undefined, page }), [status, page, live])
  const [act, setAct] = useState(null)
  const [ref, setRef] = useState('')
  const [receiver, setReceiver] = useState({})
  const [busy, run] = useBusy()
  const done = (msg) => (toast(msg), setAct(null), setRef(''))

  return (
    <section className={`${panel} p-5`}>
      <div className="mb-4 flex flex-wrap gap-2">
        {[['pending', 'Waiting'], ['approved', 'Approved, not paid'], ['paid', 'Paid'], ['', 'All']].map(([v, l]) => (
          <button key={v} onClick={() => (setStatus(v), setPage(1))} className={`rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ${status === v ? 'bg-forest text-white ring-forest' : 'ring-ink/15'}`}>{l}</button>
        ))}
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : res.data.length === 0 ? <Empty title="No payouts here" /> : (
        <ul className="divide-y divide-ink/[0.06]">
          {res.data.map((r) => (
            <li key={r.id} className="py-3">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p className="font-semibold">{bdt(r.amount)} · {r.resident?.name} <span className="font-mono text-xs font-normal text-ink/55">{r.redemption_code}</span></p>
                  <p className="text-xs text-ink/60">{methodLabel(r.method)}{r.center ? ` · ${r.center.name}` : ''}{r.receiver_masked ? ` · ${r.receiver_masked}` : ''} · asked {fmtDateTime(r.requested_at)}</p>
                  {r.approved_by && <p className="text-xs text-ink/55">Approved by {r.approved_by.name}{r.paid_by ? ` · paid by ${r.paid_by.name}` : ''}{r.reference_number ? ` · ref ${r.reference_number}` : ''}</p>}
                  {r.needs_other_payer && r.status === 'approved' && <p className="text-xs text-[#7A4A05]">Above the limit: someone other than the approver must pay.</p>}
                  {receiver[r.id] && (
                    <p className="mt-1 rounded bg-sage-50 px-2 py-1 font-mono text-xs">{Object.entries(receiver[r.id]).map(([k, v]) => `${k.replace('_', ' ')}: ${v}`).join(' · ')} <span className="font-sans text-ink/50">(this view was recorded)</span></p>
                  )}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <RedemptionBadge status={r.status} />
                  {r.is_own ? <span className="text-xs text-ink/55">Your own request</span> : (
                    <>
                      {r.status === 'pending' && <button onClick={() => setAct({ r, kind: 'approve' })} className="btn-primary px-3 py-1.5 text-xs">Approve</button>}
                      {r.status === 'approved' && r.method !== 'cash_at_center' && <button onClick={() => setAct({ r, kind: 'pay' })} className="btn-primary px-3 py-1.5 text-xs">Record transfer</button>}
                      {r.status === 'approved' && r.method === 'cash_at_center' && <span className="text-xs text-ink/55">Paid at the center</span>}
                      {['pending', 'approved'].includes(r.status) && <button onClick={() => setAct({ r, kind: 'reject' })} className="btn-outline px-3 py-1.5 text-xs">Reject</button>}
                      {r.method !== 'cash_at_center' && !receiver[r.id] && ['pending', 'approved'].includes(r.status) && (
                        <button disabled={busy} onClick={() => run(() => adminRedemptionReceiver(r.id).then((x) => setReceiver((m) => ({ ...m, [r.id]: x.receiver }))).catch((e) => toast(firstError(e), 'error')))} className="text-xs text-forest underline">Show full details</button>
                      )}
                    </>
                  )}
                </div>
              </div>
            </li>
          ))}
        </ul>
      )}
      {res?.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
      <ActionDialog open={act?.kind === 'approve'} title="Approve this payout?" confirmLabel={act ? `Approve ${bdt(act.r.amount)}` : 'Approve'} busy={busy} onCancel={() => setAct(null)}
        onConfirm={() => run(() => adminApproveRedemption(act.r.id).then(() => done('Payout approved.')).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p><b>{bdt(act.r.amount)}</b> to <b>{act.r.resident?.name}</b> by {methodLabel(act.r.method).toLowerCase()}{act.r.receiver_masked ? ` (${act.r.receiver_masked})` : ''}.</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'pay'} title="Record the transfer" confirmLabel={act ? `Paid ${bdt(act.r.amount)}` : 'Paid'} busy={busy} onCancel={() => (setAct(null), setRef(''))}
        onConfirm={() => ref.trim() && run(() => adminPayRedemption(act.r.id, ref.trim()).then(() => done('Payout recorded as paid.')).catch((e) => toast(firstError(e), 'error')))}
        extra={<label className={`${labelCls} mt-3`}>Transfer reference number<input value={ref} onChange={(e) => setRef(e.target.value)} maxLength={100} className={inputCls} /></label>}>
        {act && <p>You sent <b>{bdt(act.r.amount)}</b> to <b>{act.r.resident?.name}</b> ({act.r.receiver_masked}) by hand, outside the app.{me && act.r.approved_by?.id === me.id && act.r.needs_other_payer && ' You approved it, so a colleague must record the payment.'}</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'reject'} title="Reject this payout?" confirmLabel="Reject" danger reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRejectRedemption(act.r.id, reason).then(() => (reset(), done('Payout rejected. The amount is available again.'))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{bdt(act.r.amount)} for {act.r.resident?.name}. The hold is returned.</p>}
      </ActionDialog>
    </section>
  )
}

function Corrections({ live, onChanged }) {
  const toast = useNotify(onChanged)
  const [res, error] = useList(() => adminCorrections({ status: 'waiting' }), [live])
  const [act, setAct] = useState(null)
  const [busy, run] = useBusy()
  return (
    <section className={`${panel} p-5`}>
      <p className="mb-3 text-sm text-ink/65">Corrections that would take back money or points the resident has already spent. Nothing goes below zero: decide here.</p>
      {error ? <FormError message={error} /> : !res ? <Loading /> : res.data.length === 0 ? <Empty title="Nothing waiting" /> : (
        <ul className="divide-y divide-ink/[0.06]">
          {res.data.map((c) => (
            <li key={c.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
              <div>
                <p className="font-semibold">{c.value_change.startsWith('-') ? `− ${bdt(c.value_change.slice(1))}` : bdt(c.value_change, { sign: true })} · {c.points_change} pts · {c.resident?.name}</p>
                <p className="text-xs text-ink/60">{c.deposit_code} · {c.reason} · available now {bdt(c.available_balance)}{c.decision_note ? ` · ${c.decision_note}` : ''}</p>
              </div>
              <div className="flex items-center gap-2">
                <CorrectionBadge status={c.status} />
                <button onClick={() => setAct({ c, kind: 'apply' })} className="btn-primary px-3 py-1.5 text-xs">Take it now</button>
                <button onClick={() => setAct({ c, kind: 'dismiss' })} className="btn-outline px-3 py-1.5 text-xs">Do not take back</button>
              </div>
            </li>
          ))}
        </ul>
      )}
      <ActionDialog open={!!act} title={act?.kind === 'apply' ? 'Take the correction now?' : 'Do not take it back?'} confirmLabel={act?.kind === 'apply' ? 'Apply' : 'Dismiss'} reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => (act.kind === 'apply' ? adminApplyCorrection : adminDismissCorrection)(act.c.id, reason).then(() => (toast('Done.'), reset(), setAct(null))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{act.c.deposit_code} for {act.c.resident?.name}: {act.c.value_change} BDT, {act.c.points_change} points.</p>}
      </ActionDialog>
    </section>
  )
}

function Adjustments({ live, onChanged }) {
  const toast = useNotify(onChanged)
  const [status, setStatus] = useState('pending')
  const [res, error] = useList(() => adminAdjustments({ status: status || undefined }), [status, live])
  const [act, setAct] = useState(null)
  const [busy, run] = useBusy()
  return (
    <section className={`${panel} p-5`}>
      <div className="mb-4 flex gap-2">
        {[['pending', 'Needs a second admin'], ['', 'All']].map(([v, l]) => (
          <button key={v} onClick={() => setStatus(v)} className={`rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ${status === v ? 'bg-forest text-white ring-forest' : 'ring-ink/15'}`}>{l}</button>
        ))}
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : res.data.length === 0 ? <Empty title="Nothing here" /> : (
        <ul className="divide-y divide-ink/[0.06]">
          {res.data.map((a) => (
            <li key={a.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
              <div>
                <p className="font-semibold">{a.kind === 'debit' ? '−' : a.kind === 'credit' ? '+' : '↺'} {bdt(a.amount)} · {a.account?.name} <span className="font-mono text-xs font-normal text-ink/55">{a.code}</span></p>
                <p className="text-xs text-ink/60">{a.kind} · {a.reason} · asked by {a.requested_by?.name}{a.decided_by ? ` · decided by ${a.decided_by.name}` : ''}</p>
              </div>
              <div className="flex items-center gap-2">
                <AdjustmentBadge status={a.status} />
                {a.can_decide && <button onClick={() => setAct({ a, kind: 'approve' })} className="btn-primary px-3 py-1.5 text-xs">Approve</button>}
                {a.can_decide && <button onClick={() => setAct({ a, kind: 'reject' })} className="btn-outline px-3 py-1.5 text-xs">Reject</button>}
                {a.status === 'pending' && !a.can_decide && <span className="text-xs text-ink/55">Your request: another admin decides</span>}
              </div>
            </li>
          ))}
        </ul>
      )}
      <ActionDialog open={act?.kind === 'approve'} title="Approve this adjustment?" confirmLabel={act ? `Approve ${bdt(act.a.amount)}` : 'Approve'} busy={busy} onCancel={() => setAct(null)}
        onConfirm={() => run(() => adminApproveAdjustment(act.a.id).then(() => (toast('Adjustment applied.'), setAct(null))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{act.a.kind} of <b>{bdt(act.a.amount)}</b> on <b>{act.a.account?.name}</b>&apos;s account. Reason: {act.a.reason}</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'reject'} title="Reject this adjustment?" confirmLabel="Reject" danger reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRejectAdjustment(act.a.id, reason).then(() => (toast('Adjustment rejected.'), reset(), setAct(null))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{act.a.kind} of {bdt(act.a.amount)} for {act.a.account?.name}.</p>}
      </ActionDialog>
    </section>
  )
}

function Accounts({ live, onChanged }) {
  const [search, setSearch] = useState('')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [res, error] = useList(() => adminBankAccounts({ search: q || undefined, page }), [q, page, live])
  const [open, setOpen] = useState(null)
  if (open) return <Account id={open} live={live} onBack={() => setOpen(null)} onChanged={onChanged} />
  return (
    <section className={`${panel} p-5`}>
      <form onSubmit={(e) => (e.preventDefault(), setQ(search), setPage(1))} className="mb-4 flex gap-2">
        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, email or WB-…" className={`${inputCls} max-w-sm`} />
        <button className="btn-outline px-4 py-2 text-sm">Search</button>
      </form>
      {error ? <FormError message={error} /> : !res ? <Loading /> : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-left text-sm">
            <thead className="text-xs text-ink/60"><tr><th className="py-2">Account</th><th>Resident</th><th className="text-right">Balance</th><th className="text-right">On hold</th><th className="text-right">Available</th><th className="pl-3">State</th></tr></thead>
            <tbody className="divide-y divide-ink/[0.06]">
              {res.data.map((b) => (
                <tr key={b.id} className="cursor-pointer hover:bg-sage-50" onClick={() => setOpen(b.id)}>
                  <td className="py-2.5 font-mono text-xs"><button className="text-forest underline">{b.account_code}</button></td>
                  <td>{b.user?.name}<span className="block text-xs text-ink/55">{b.user?.email}</span></td>
                  <td className="text-right">{bdt(b.current_balance)}</td>
                  <td className="text-right">{bdt(b.held_balance)}</td>
                  <td className="text-right font-semibold">{bdt(b.available_balance)}</td>
                  <td className="pl-3 text-xs">{b.frozen ? <span className="text-[#8A2414]">❄ Frozen</span> : <span className="text-[#1F5C2E]">✓ Active</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
        </div>
      )}
    </section>
  )
}

function Account({ id, live, onBack, onChanged }) {
  const toast = useNotify(onChanged)
  const [page, setPage] = useState(1)
  const [res, error] = useList(() => adminBankAccount(id, { page }), [id, page, live])
  const [act, setAct] = useState(null)
  const [adj, setAdj] = useState({ kind: 'credit', amount: '' })
  const [busy, run] = useBusy()
  const a = res?.data?.account

  const doAdjust = (reason, reset) => {
    const body = act.kind === 'reverse' ? { kind: 'reversal', transaction_id: act.row.id, reason } : { kind: adj.kind, amount: adj.amount, reason }
    run(() => adminCreateAdjustment(id, body).then((r) => (toast(r.status === 'pending' ? 'Saved. A second admin must approve it.' : 'Adjustment applied.'), reset(), setAct(null), setAdj({ kind: 'credit', amount: '' }))).catch((e) => toast(firstError(e), 'error')))
  }

  return (
    <section className={`${panel} p-5`}>
      <button onClick={onBack} className="text-sm text-forest underline">← All accounts</button>
      {error ? <FormError message={error} /> : !a ? <Loading /> : (
        <>
          <div className="mt-3 flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 className="font-serif text-3xl text-forest">{a.user?.name} <span className="font-mono text-sm text-ink/55">{a.account_code}</span></h2>
              <p className="text-sm text-ink/65">{a.user?.email}</p>
              {a.frozen && <p className="mt-1 text-sm text-[#8A2414]"><span aria-hidden="true">❄ </span>Frozen: {a.frozen_reason}</p>}
            </div>
            {!a.is_own && <button onClick={() => setAct({ kind: a.frozen ? 'unfreeze' : 'freeze' })} className="btn-outline px-4 py-2 text-sm">{a.frozen ? 'Unfreeze' : 'Freeze payouts'}</button>}
          </div>
          <div className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Stat strong label="Available" value={bdt(a.available_balance)} />
            <Stat label="Balance" value={bdt(a.current_balance)} />
            <Stat label="On hold" value={bdt(a.held_balance)} />
            <Stat label="Deposited / paid out" value={`${bdt(a.total_deposited)}`} hint={`Paid out ${bdt(a.total_redeemed)}`} />
          </div>
          {a.is_own ? <p className="mt-4 text-sm text-ink/60">This is your own account: you cannot change it.</p> : (
            <div className="mt-4 flex flex-wrap items-end gap-2 rounded-xl bg-sage-50 p-3">
              <label className="text-xs">Adjustment<select value={adj.kind} onChange={(e) => setAdj({ ...adj, kind: e.target.value })} className={inputCls}><option value="credit">Credit (add)</option><option value="debit">Debit (take)</option></select></label>
              <label className="text-xs">Amount (৳)<input inputMode="decimal" value={adj.amount} onChange={(e) => setAdj({ ...adj, amount: e.target.value })} className={inputCls} /></label>
              <button disabled={!MONEY_RE.test(adj.amount)} onClick={() => setAct({ kind: 'adjust' })} className="btn-primary px-4 py-2 text-sm disabled:opacity-50">Continue</button>
              <p className="w-full text-xs text-ink/55">Needs a reason. Above the limit a second admin approves.</p>
            </div>
          )}
          <h3 className="mt-6 mb-2 font-serif text-xl text-forest">Ledger</h3>
          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="text-xs text-ink/60"><tr><th className="py-2">Date</th><th>Type</th><th>Code</th><th className="text-right">In</th><th className="text-right">Out</th><th className="text-right">Balance</th><th /></tr></thead>
              <tbody className="divide-y divide-ink/[0.06]">
                {res.data.transactions.map((r) => (
                  <tr key={r.id}>
                    <td className="py-2 whitespace-nowrap">{fmtDateTime(r.date)}</td>
                    <td>{r.type_label}{r.status === 'reversed' && <span className="ml-1 text-xs text-ink/55">(reversed)</span>}</td>
                    <td className="font-mono text-xs">{r.code}</td>
                    <td className="text-right text-[#1F5C2E]">{r.amount_in ? bdt(r.amount_in) : ''}</td>
                    <td className="text-right text-[#8A2414]">{r.amount_out ? bdt(r.amount_out) : ''}</td>
                    <td className="text-right">{bdt(r.balance_after)}</td>
                    <td className="pl-2">{!a.is_own && r.status !== 'reversed' && ['Deposit', 'Adjustment'].includes(r.type_label) && <button onClick={() => setAct({ kind: 'reverse', row: r })} className="text-xs text-[#8A2414] underline">Reverse</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            {res.meta?.pagination?.last_page > 1 && <Pager pagination={{ ...res.meta.pagination, from: '', to: '', total: res.meta.pagination.total }} onPage={setPage} />}
          </div>
        </>
      )}
      <ActionDialog open={act?.kind === 'adjust' || act?.kind === 'reverse'} title={act?.kind === 'reverse' ? 'Reverse this entry?' : 'Confirm the adjustment'} reason busy={busy} danger={act?.kind !== 'adjust' || adj.kind === 'debit'}
        confirmLabel={act?.kind === 'reverse' ? `Reverse ${bdt(act?.row?.amount)}` : `${adj.kind === 'credit' ? 'Add' : 'Take'} ${bdt(adj.amount)}`} onCancel={() => setAct(null)} onConfirm={doAdjust}>
        {a && act?.kind === 'reverse' && <p>Reverse {act.row.type_label.toLowerCase()} {act.row.code} of <b>{bdt(act.row.amount)}</b> on <b>{a.user?.name}</b>&apos;s account. A reversed deposit also takes its points back.</p>}
        {a && act?.kind === 'adjust' && <p>{adj.kind === 'credit' ? 'Add' : 'Take'} <b>{bdt(adj.amount)}</b> {adj.kind === 'credit' ? 'to' : 'from'} <b>{a.user?.name}</b>&apos;s waste bank.</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'freeze' || act?.kind === 'unfreeze'} title={act?.kind === 'freeze' ? 'Freeze payouts?' : 'Unfreeze?'} confirmLabel={act?.kind === 'freeze' ? 'Freeze' : 'Unfreeze'} danger={act?.kind === 'freeze'} reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => (act.kind === 'freeze' ? adminFreezeAccount : adminUnfreezeAccount)(id, reason).then(() => (toast(act.kind === 'freeze' ? 'Account frozen.' : 'Account unfrozen.'), reset(), setAct(null))).catch((e) => toast(firstError(e), 'error')))}>
        {a && <p>{act?.kind === 'freeze' ? `${a.user?.name} keeps receiving deposits but cannot ask for payouts.` : `${a.user?.name} can ask for payouts again.`}</p>}
      </ActionDialog>
    </section>
  )
}
