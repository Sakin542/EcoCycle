import { useEffect, useState } from 'react'
import { centerCashPayouts, findCashPayout, payCashPayout } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { useToast } from '../components/ui/Toast'
import { ActionDialog, Loading, RedemptionBadge, bdt, firstError, fmtDateTime, inputCls, labelCls, useBusy, useVersion } from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'

/**
 * /manage/cash-payouts (STEP 19), waste-bank.pay-cash: approved cash payouts at your own centers.
 * Find the payout by its code, the resident shows their 6-digit code, confirm the amount and name.
 */
export default function CenterCashPayouts() {
  const { user } = useAuth()
  const toast = useToast()
  const [live, changed] = useVersion(useLiveVersion(['waste-bank']))
  const [list, setList] = useState(null)
  const [error, setError] = useState('')
  const [code, setCode] = useState('')
  const [found, setFound] = useState(null)
  const [cash, setCash] = useState('')
  const [confirm, setConfirm] = useState(false)
  const [busy, run] = useBusy()
  const allowed = hasPermission(user, 'waste-bank.pay-cash')

  useEffect(() => {
    if (!allowed) return undefined
    let on = true
    centerCashPayouts()
      .then((r) => on && (setList(r), setError('')))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [allowed, live])

  const find = (e) => {
    e.preventDefault()
    run(() => findCashPayout(code.trim()).then((r) => (setFound(r), setCash(''))).catch((err) => (setFound(null), toast(firstError(err), 'error'))))
  }
  const pay = () =>
    run(async () => {
      try {
        const r = await payCashPayout(found.id, cash)
        toast(`Paid ${bdt(r.amount)} to ${r.resident?.name}.`)
        setFound(null)
        setCode('')
        setCash('')
        changed()
      } catch (e) {
        toast(firstError(e), 'error')
      } finally {
        setConfirm(false)
      }
    })

  if (!allowed) return <DashboardShell active="Cash Payouts"><p className={`${panel} p-6 text-sm`}>Only recycling center managers pay cash payouts.</p></DashboardShell>

  return (
    <DashboardShell active="Cash Payouts">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Cash payouts</h1>
        <p className="mt-1 text-sm text-ink/70">Pay approved waste bank payouts in cash at your center. Always check the resident&apos;s 6-digit code.</p>
      </div>
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-5">
        <section className={`${panel} p-5 lg:col-span-2`} aria-label="Pay a payout">
          <form onSubmit={find} className="flex items-end gap-2">
            <label className={`${labelCls} flex-1`}>Payout code
              <input value={code} onChange={(e) => setCode(e.target.value.toUpperCase())} placeholder="RD-…" className={inputCls} />
            </label>
            <button disabled={busy || !code.trim()} className="btn-primary px-4 py-2 text-sm disabled:opacity-50">Find</button>
          </form>
          {found && (
            <div className="mt-5 rounded-xl p-4 ring-1 ring-forest/20">
              <div className="flex items-center justify-between gap-2"><p className="font-serif text-3xl text-forest">{bdt(found.amount)}</p><RedemptionBadge status={found.status} /></div>
              <p className="mt-1 text-sm">To <b>{found.resident?.name}</b> at {found.center?.name}</p>
              {found.status === 'approved' ? (
                <>
                  {found.cash_code_locked && <p className="mt-2 text-xs text-[#8A2414]"><span aria-hidden="true">⚠ </span>Code locked after 5 wrong tries. The resident must make a new code.</p>}
                  {!found.has_cash_code && !found.cash_code_locked && <p className="mt-2 text-xs text-[#7A4A05]">The resident has no valid code yet. Ask them to open the payout and make one.</p>}
                  <label className={`${labelCls} mt-3`}>Resident&apos;s 6-digit code
                    <input inputMode="numeric" autoComplete="off" maxLength={6} value={cash} onChange={(e) => setCash(e.target.value.replace(/\D/g, ''))} className={`${inputCls} font-mono text-lg tracking-[0.3em]`} />
                  </label>
                  <button disabled={busy || cash.length !== 6} onClick={() => setConfirm(true)} className="btn-primary mt-3 w-full py-2.5 text-sm disabled:opacity-50">Pay in cash</button>
                </>
              ) : <p className="mt-2 text-sm text-ink/65">Nothing to pay: this payout is {found.status_label?.toLowerCase()}.</p>}
            </div>
          )}
        </section>
        <section className={`${panel} p-5 lg:col-span-3`} aria-label="Cash payouts at your centers">
          <h2 className="mb-3 font-serif text-2xl text-forest">At your centers</h2>
          {error ? <FormError message={error} /> : !list ? <Loading /> : list.length === 0 ? <p className="text-sm text-ink/65">No approved cash payouts right now.</p> : (
            <ul className="divide-y divide-ink/[0.06]">
              {list.map((r) => (
                <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                  <div>
                    <p className="font-semibold">{bdt(r.amount)} · {r.resident?.name}</p>
                    <p className="text-xs text-ink/55"><span className="font-mono">{r.redemption_code}</span> · {r.center?.name} · {r.paid_at ? `paid ${fmtDateTime(r.paid_at)}` : `approved ${fmtDateTime(r.approved_at)}`}</p>
                  </div>
                  <div className="flex items-center gap-2">
                    <RedemptionBadge status={r.status} />
                    {r.status === 'approved' && <button onClick={() => (setCode(r.redemption_code), setFound(r), setCash(''))} className="btn-outline px-3 py-1 text-xs">Pay</button>}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
      <ActionDialog open={confirm} title="Confirm the cash payment" confirmLabel={found ? `Paid ${bdt(found.amount)}` : 'Paid'} busy={busy} onCancel={() => setConfirm(false)} onConfirm={pay}>
        {found && <p>Hand <b>{bdt(found.amount)}</b> in cash to <b>{found.resident?.name}</b> now. This records the payment and cannot be undone here.</p>}
      </ActionDialog>
    </DashboardShell>
  )
}
