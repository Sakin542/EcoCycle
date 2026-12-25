import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import {
  cancelRedemption, createRedemption, downloadMyBankTransactions, downloadStatement, isDemoMode, myBankTransactions, myRedemptions,
  myStatements, myWasteBank, newCashCode, publicCenters, requestStatement,
} from '../api'
import { useAuth } from '../auth'
import { FormError, PasswordInput } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { useToast } from '../components/ui/Toast'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import {
  ActionDialog, DepositBadge, Empty, Loading, METHODS, MONEY_RE, RedemptionBadge, Stat, Tabs, bdt, clientKey, cmpMoney, firstError, fmtDate,
  fmtDateTime, inputCls, labelCls, methodLabel, useBusy, useVersion,
} from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

/**
 * /dashboard/waste-bank (STEP 19): available balance, amount on hold, totals, latest entries,
 * deposits, payouts (request, cancel, cash code) and monthly statements. Updates live.
 */
export default function WasteBank() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'waste-bank.view-own')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') || 'overview'
  const [live, changed] = useVersion(useLiveVersion(['waste-bank']))
  const [data, setData] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode || !allowed) return undefined
    let on = true
    myWasteBank()
      .then((d) => on && (setData(d), setError('')))
      .catch((e) => on && setError(e.message))
    return () => {
      on = false
    }
  }, [allowed, live])

  if (!allowed) {
    return (
      <DashboardShell active="Waste Bank">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>The waste bank is for residents who recycle with EcoCycle.</p>
      </DashboardShell>
    )
  }
  const a = data?.account

  return (
    <DashboardShell active="Waste Bank">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Waste Bank</h1>
          <p className="mt-1 text-sm text-ink/70">Money for the recyclables you hand in, in Bangladeshi taka (৳ = BDT). {a && <span>Account {a.account_code}.</span>}</p>
        </div>
        <Link to="/dashboard/material-prices" className="btn-outline px-4 py-2 text-sm">Today&apos;s prices</Link>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>The waste bank needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !data ? (
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">{[0, 1, 2, 3].map((i) => <Loading key={i} h="h-24" />)}</div>
      ) : (
        <>
          {a.frozen && (
            <p className="mb-4 rounded-xl bg-[#FDE8E4] px-4 py-3 text-sm text-[#8A2414] ring-1 ring-[#8A2414]/20">
              <span aria-hidden="true">⚠ </span>Your account is frozen, so payouts are paused. Deposits still arrive. {a.frozen_reason && `Reason: ${a.frozen_reason}`}
            </p>
          )}
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat strong label="Available to pay out" value={bdt(a.available_balance)} hint="Balance minus the amount on hold" />
            <Stat label="On hold" value={bdt(a.held_balance)} hint="Open payout requests" />
            <Stat label="Earned from recycling" value={bdt(a.total_deposited)} hint={`${data.waiting_deposits} deposit(s) being checked`} />
            <Stat label="Total paid out" value={bdt(a.total_redeemed)} hint={`${data.points_balance} reward points (not money)`} />
          </div>

          <div className="mt-6">
            <Tabs tabs={[['overview', 'Overview'], ['history', 'History'], ['payouts', 'Payouts'], ['statements', 'Statements']]} value={tab}
              onChange={(t) => setParams(t === 'overview' ? {} : { tab: t })} />
          </div>
          {tab === 'overview' && <Overview data={data} onPayouts={() => setParams({ tab: 'payouts' })} />}
          {tab === 'history' && <History live={live} />}
          {tab === 'payouts' && <Payouts data={data} live={live} user={user} highlight={params.get('redemption')} onChanged={changed} />}
          {tab === 'statements' && <Statements live={live} onChanged={changed} />}
        </>
      )}
    </DashboardShell>
  )
}

function EntriesTable({ rows }) {
  if (!rows.length) return <Empty title="No entries yet">Hand in recyclables at a center: the money arrives here once they are weighed and graded.</Empty>
  return (
    <>
      {/* phones: one card per entry */}
      <ul className="space-y-2 sm:hidden">
        {rows.map((r) => (
          <li key={r.id} className="rounded-xl p-3 ring-1 ring-ink/[0.08]">
            <div className="flex items-start justify-between gap-2">
              <span className="text-sm font-semibold">{r.type_label}{r.status === 'reversed' && <span className="ml-1 text-xs font-normal text-ink/55">(reversed)</span>}</span>
              <span className={`whitespace-nowrap text-sm font-semibold ${r.amount_in ? 'text-[#1F5C2E]' : 'text-[#8A2414]'}`}>{r.amount_in ? bdt(r.amount_in, { sign: true }) : `− ${bdt(r.amount_out)}`}</span>
            </div>
            <p className="mt-0.5 text-xs text-ink/60">{fmtDateTime(r.date)} · {r.path ? <Link className="font-mono text-forest underline" to={r.path}>{r.code}</Link> : <span className="font-mono">{r.code}</span>}</p>
            {(r.materials || r.center) && <p className="mt-0.5 text-xs text-ink/70">{[r.materials, r.center].filter(Boolean).join(' · ')}</p>}
            <p className="mt-0.5 text-xs text-ink/55">Balance after: {bdt(r.balance_after)}</p>
          </li>
        ))}
      </ul>
    <div className="hidden overflow-x-auto sm:block">
      <table className="w-full min-w-[640px] text-left text-sm">
        <thead className="text-xs text-ink/60">
          <tr><th className="py-2 pr-3">Date</th><th className="pr-3">Type</th><th className="pr-3">Code</th><th className="pr-3">Materials · center</th><th className="pr-3 text-right">In</th><th className="pr-3 text-right">Out</th><th className="text-right">Balance</th></tr>
        </thead>
        <tbody className="divide-y divide-ink/[0.06]">
          {rows.map((r) => (
            <tr key={r.id} className="align-top">
              <td className="py-2.5 pr-3 whitespace-nowrap">{fmtDateTime(r.date)}</td>
              <td className="pr-3">{r.type_label}{r.status === 'reversed' && <span className="ml-1 text-xs text-ink/55">(reversed)</span>}</td>
              <td className="pr-3 font-mono text-xs">{r.path ? <Link className="text-forest underline" to={r.path}>{r.code}</Link> : r.code}</td>
              <td className="pr-3 text-ink/75">{r.materials || '–'}{r.center && <span className="block text-xs text-ink/55">{r.center}</span>}</td>
              <td className="pr-3 text-right font-semibold text-[#1F5C2E] whitespace-nowrap">{r.amount_in ? bdt(r.amount_in, { sign: true }) : ''}</td>
              <td className="pr-3 text-right font-semibold text-[#8A2414] whitespace-nowrap">{r.amount_out ? `− ${bdt(r.amount_out)}` : ''}</td>
              <td className="text-right whitespace-nowrap">{bdt(r.balance_after)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
    </>
  )
}

function Overview({ data, onPayouts }) {
  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <section className={`${panel} p-5 lg:col-span-2`} aria-label="Latest entries">
        <h2 className="mb-3 font-serif text-2xl text-forest">Latest entries</h2>
        <EntriesTable rows={data.latest} />
      </section>
      <div className="space-y-5">
        <section className={`${panel} p-5`}>
          <h2 className="font-serif text-2xl text-forest">Get paid</h2>
          <p className="mt-1 text-sm text-ink/70">Cash at a recycling center, or a mobile wallet / bank transfer that staff send by hand. From {bdt(data.redemption_rules.min)}, up to {bdt(data.redemption_rules.max_per_day)} a day.</p>
          <button onClick={onPayouts} disabled={!data.can_redeem} className="btn-primary mt-4 w-full py-2.5 text-sm disabled:opacity-50">Ask for a payout</button>
          {!data.can_redeem && <p className="mt-2 text-xs text-ink/60">Payouts are not available for this account right now.</p>}
        </section>
        <section className={`${panel} p-5`} aria-label="Deposits">
          <h2 className="mb-3 font-serif text-2xl text-forest">Deposits</h2>
          {data.deposits.length === 0 ? (
            <p className="text-sm text-ink/65">No deposits yet.</p>
          ) : (
            <ul className="space-y-3">
              {data.deposits.map((d) => (
                <li key={d.id}>
                  <Link to={`/dashboard/waste-bank/deposits/${d.id}`} className="block rounded-xl p-3 ring-1 ring-ink/[0.06] hover:bg-sage-50">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-mono text-xs">{d.deposit_code}</span>
                      <DepositBadge status={d.status} />
                    </div>
                    <p className="mt-1 text-sm"><b>{bdt(d.value_now)}</b> · {d.total_weight_kg} kg · {d.points_now} pts</p>
                    <p className="text-xs text-ink/55">{d.center?.name} · {fmtDate(d.received_on)}</p>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </div>
  )
}

function History({ live }) {
  const toast = useToast()
  const [f, setF] = useState({ from: '', to: '', type: '', search: '' })
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [busy, run] = useBusy()
  const params = useMemo(() => Object.fromEntries(Object.entries(f).filter(([, v]) => v)), [f])

  useEffect(() => setPage(1), [params])
  useEffect(() => {
    let on = true
    myBankTransactions({ ...params, page, per_page: 20 })
      .then((r) => on && (setRes(r), setError('')))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [params, page, live])

  return (
    <section className={`${panel} p-5`} aria-label="Transaction history">
      <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-5">
        <label className="text-xs">From<input type="date" value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} className={inputCls} /></label>
        <label className="text-xs">To<input type="date" value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} className={inputCls} /></label>
        <label className="text-xs">Type
          <select value={f.type} onChange={(e) => setF({ ...f, type: e.target.value })} className={inputCls}>
            <option value="">All</option><option value="deposit">Deposits</option><option value="withdrawal">Payouts</option><option value="adjustment">Corrections and adjustments</option><option value="reversal">Reversals</option>
          </select>
        </label>
        <label className="text-xs">Code<input value={f.search} onChange={(e) => setF({ ...f, search: e.target.value })} placeholder="WBD-… or RD-…" className={inputCls} /></label>
        <div className="flex items-end">
          <button disabled={busy} onClick={() => run(() => downloadMyBankTransactions(params).catch((e) => toast(e.message, 'error')))} className="btn-outline w-full py-2 text-sm disabled:opacity-50">
            {busy ? 'Preparing…' : 'Download CSV'}
          </button>
        </div>
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : (
        <>
          <EntriesTable rows={res.data} />
          {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
        </>
      )}
    </section>
  )
}

function Payouts({ data, live, user, highlight, onChanged }) {
  const toast = useToast()
  const [list, setList] = useState(null)
  const [error, setError] = useState('')
  const [form, setForm] = useState(false)
  const [code, setCode] = useState(null)
  const [cancelling, setCancelling] = useState(null)
  const [busy, run] = useBusy()

  useEffect(() => {
    let on = true
    myRedemptions()
      .then((r) => on && (setList(r.data), setError('')))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [live])

  const open = list?.some((r) => ['pending', 'approved'].includes(r.status))

  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-5">
      <section className={`${panel} p-5 lg:col-span-2`}>
        <h2 className="font-serif text-2xl text-forest">Ask for a payout</h2>
        {!data.can_redeem ? (
          <p className="mt-2 text-sm text-ink/70">Payouts are not available for this account right now.</p>
        ) : open ? (
          <p className="mt-2 text-sm text-ink/70">You have an open payout request. Wait until it is paid, or cancel it, before asking again.</p>
        ) : form ? (
          <RedeemForm data={data} user={user} onDone={() => setForm(false)} onSaved={() => (setForm(false), onChanged())} />
        ) : (
          <>
            <p className="mt-2 text-sm text-ink/70">Available: <b>{bdt(data.account.available_balance)}</b>. The amount is held until it is paid.</p>
            <button onClick={() => setForm(true)} className="btn-primary mt-4 w-full py-2.5 text-sm">Start a payout request</button>
          </>
        )}
      </section>
      <section className={`${panel} p-5 lg:col-span-3`} aria-label="Your payout requests">
        <h2 className="mb-3 font-serif text-2xl text-forest">Your payout requests</h2>
        {error ? <FormError message={error} /> : !list ? <Loading /> : list.length === 0 ? (
          <p className="text-sm text-ink/65">No payout requests yet.</p>
        ) : (
          <ul className="space-y-3">
            {list.map((r) => (
              <li key={r.id} className={`rounded-xl p-4 ring-1 ${String(r.id) === highlight ? 'ring-forest' : 'ring-ink/[0.08]'}`}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="font-semibold">{bdt(r.amount)} <span className="font-mono text-xs font-normal text-ink/55">{r.redemption_code}</span></p>
                  <RedemptionBadge status={r.status} />
                </div>
                <p className="mt-1 text-sm text-ink/70">{methodLabel(r.method)}{r.center ? ` · ${r.center.name}` : ''}{r.receiver_masked ? ` · ${r.receiver_masked}` : ''}</p>
                <p className="text-xs text-ink/55">Asked {fmtDateTime(r.requested_at)}{r.paid_at ? ` · paid ${fmtDateTime(r.paid_at)}` : ''}{r.expires_at ? ` · expires ${fmtDate(r.expires_at)}` : ''}</p>
                {r.reason && ['rejected', 'cancelled', 'expired'].includes(r.status) && <p className="mt-1 text-xs text-ink/65">Reason: {r.reason}</p>}
                <div className="mt-3 flex flex-wrap gap-2">
                  {r.can_cancel && <button onClick={() => setCancelling(r)} className="btn-outline px-3 py-1.5 text-xs">Cancel request</button>}
                  {r.method === 'cash_at_center' && r.status === 'approved' && (
                    <button disabled={busy} onClick={() => run(() => newCashCode(r.id).then((c) => (setCode({ ...c, r }), onChanged())).catch((e) => toast(firstError(e), 'error')))}
                      className="btn-primary px-3 py-1.5 text-xs disabled:opacity-50">
                      {r.has_cash_code ? 'Make a new cash code' : 'Show my cash code'}
                    </button>
                  )}
                  {r.cash_code_locked && <span className="text-xs text-[#8A2414]"><span aria-hidden="true">⚠ </span>Code locked after wrong tries: make a new one.</span>}
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>

      <ActionDialog open={!!cancelling} title="Cancel this payout?" confirmLabel="Cancel payout" busy={busy} danger
        onCancel={() => setCancelling(null)}
        onConfirm={() => run(() => cancelRedemption(cancelling.id).then(() => (toast('Payout cancelled. The amount is available again.'), setCancelling(null), onChanged())).catch((e) => toast(firstError(e), 'error')))}>
        {cancelling && <p>{bdt(cancelling.amount)} ({cancelling.redemption_code}) goes back to your available balance.</p>}
      </ActionDialog>
      <ConfirmDialog open={!!code} title="Your cash code" confirmLabel="I wrote it down" cancelLabel="Close" onCancel={() => setCode(null)} onConfirm={() => setCode(null)}>
        {code && (
          <>
            <p>Show this code at {code.r.center?.name ?? 'the center'} to collect {bdt(code.r.amount)}. It is shown only now and works until {fmtDateTime(code.expires_at)}.</p>
            <p className="mt-4 text-center font-mono text-4xl font-bold tracking-[0.3em] text-forest" aria-label={`Code ${code.code.split('').join(' ')}`}>{code.code}</p>
            <p className="mt-3 text-xs text-ink/60">Never share it by phone or message. Staff only need it at the counter.</p>
          </>
        )}
      </ConfirmDialog>
    </div>
  )
}

function RedeemForm({ data, user, onDone, onSaved }) {
  const toast = useToast()
  const [key] = useState(clientKey)
  const [f, setF] = useState({ amount: '', method: 'cash_at_center', recycling_center_id: '', provider: 'bkash', number: '', bank_name: '', account_name: user?.name ?? '', account_number: '', branch: '', password: '' })
  const [centers, setCenters] = useState([])
  const [errors, setErrors] = useState({})
  const [confirm, setConfirm] = useState(false)
  const [busy, run] = useBusy()
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value })

  useEffect(() => {
    if (f.method !== 'cash_at_center' || centers.length) return
    publicCenters({ per_page: 100 }).then((r) => setCenters(r.data ?? [])).catch(() => setCenters([]))
  }, [f.method, centers.length])

  const check = () => {
    const e = {}
    if (!MONEY_RE.test(f.amount)) e.amount = 'Enter the amount in BDT, for example 250 or 250.50.'
    else if (cmpMoney(f.amount, data.redemption_rules.min) < 0) e.amount = `The minimum is ${bdt(data.redemption_rules.min)}.`
    else if (cmpMoney(f.amount, data.account.available_balance) > 0) e.amount = `You have ${bdt(data.account.available_balance)} available.`
    if (f.method === 'cash_at_center' && !f.recycling_center_id) e.recycling_center_id = 'Choose a center.'
    if (f.method === 'mobile_wallet' && !/^01[3-9]\d{8}$/.test(f.number.replace(/\D/g, ''))) e['receiver.number'] = 'Enter an 11-digit mobile number, for example 01712345678.'
    if (f.method === 'bank_transfer') {
      if (!f.bank_name.trim()) e['receiver.bank_name'] = 'Enter the bank name.'
      if (!f.account_name.trim()) e['receiver.account_name'] = "Enter the account holder's name."
      if (!/^\d{6,20}$/.test(f.account_number.replace(/\s/g, ''))) e['receiver.account_number'] = 'Enter the account number (6 to 20 digits).'
    }
    if (!f.password) e.password = 'Type your password again.'
    setErrors(e)
    return Object.keys(e).length === 0
  }
  const receiver = f.method === 'mobile_wallet' ? { provider: f.provider, number: f.number.replace(/\D/g, '') }
    : f.method === 'bank_transfer' ? { bank_name: f.bank_name, account_name: f.account_name, account_number: f.account_number.replace(/\s/g, ''), branch: f.branch } : null
  const to = f.method === 'cash_at_center' ? centers.find((c) => String(c.id) === String(f.recycling_center_id))?.name
    : f.method === 'mobile_wallet' ? `${METHODS[1].label}, ending ${f.number.replace(/\D/g, '').slice(-4)}` : `${f.bank_name}, ${f.account_name}, ending ${f.account_number.replace(/\s/g, '').slice(-4)}`

  const submit = () =>
    run(async () => {
      try {
        await createRedemption({ amount: f.amount, method: f.method, recycling_center_id: f.method === 'cash_at_center' ? Number(f.recycling_center_id) : null, receiver, password: f.password, client_key: key })
        toast('Payout requested. The amount is on hold until it is paid.')
        setConfirm(false)
        onSaved()
      } catch (e) {
        setConfirm(false)
        setErrors(e.fields || {})
        toast(firstError(e), 'error')
      }
    })

  return (
    <form className="mt-3 space-y-4" onSubmit={(e) => (e.preventDefault(), check() && setConfirm(true))} noValidate>
      <label className={labelCls}>Amount (BDT)
        <input inputMode="decimal" value={f.amount} onChange={set('amount')} className={inputCls} placeholder={`At least ${data.redemption_rules.min}`} aria-invalid={!!errors.amount} />
        {errors.amount && <span className="text-xs text-red-700">{errors.amount}</span>}
      </label>
      <fieldset>
        <legend className={labelCls}>How do you want it?</legend>
        <div className="mt-2 space-y-2">
          {METHODS.map((m) => (
            <label key={m.value} className={`flex cursor-pointer gap-3 rounded-xl p-3 ring-1 ${f.method === m.value ? 'bg-sage-50 ring-forest' : 'ring-ink/10'}`}>
              <input type="radio" name="method" value={m.value} checked={f.method === m.value} onChange={set('method')} className="mt-1" />
              <span><span className="block text-sm font-semibold">{m.label}</span><span className="text-xs text-ink/60">{m.hint}</span></span>
            </label>
          ))}
        </div>
      </fieldset>
      {f.method === 'cash_at_center' && (
        <label className={labelCls}>Recycling center
          <select value={f.recycling_center_id} onChange={set('recycling_center_id')} className={inputCls}>
            <option value="">Choose…</option>
            {centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
          {errors.recycling_center_id && <span className="text-xs text-red-700">{errors.recycling_center_id}</span>}
        </label>
      )}
      {f.method === 'mobile_wallet' && (
        <div className="grid grid-cols-3 gap-3">
          <label className={labelCls}>Wallet
            <select value={f.provider} onChange={set('provider')} className={inputCls}><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option><option value="upay">Upay</option></select>
          </label>
          <label className={`${labelCls} col-span-2`}>Mobile number
            <input inputMode="tel" autoComplete="off" value={f.number} onChange={set('number')} className={inputCls} placeholder="01XXXXXXXXX" />
            {errors['receiver.number'] && <span className="text-xs text-red-700">{errors['receiver.number']}</span>}
          </label>
        </div>
      )}
      {f.method === 'bank_transfer' && (
        <div className="grid grid-cols-2 gap-3">
          {[['bank_name', 'Bank'], ['account_name', 'Account holder'], ['account_number', 'Account number'], ['branch', 'Branch (optional)']].map(([k, l]) => (
            <label key={k} className={labelCls}>{l}
              <input autoComplete="off" value={f[k]} onChange={set(k)} className={inputCls} />
              {errors[`receiver.${k}`] && <span className="text-xs text-red-700">{errors[`receiver.${k}`]}</span>}
            </label>
          ))}
        </div>
      )}
      <div>
        <span className={labelCls}>Your password (for safety)</span>
        <PasswordInput id="redeem-password" value={f.password} onChange={set('password')} error={errors.password} autoComplete="current-password" />
        {errors.password && <span className="text-xs text-red-700">{errors.password}</span>}
      </div>
      <div className="flex gap-2">
        <button type="button" onClick={onDone} className="btn-outline flex-1 py-2.5 text-sm">Back</button>
        <button type="submit" className="btn-primary flex-1 py-2.5 text-sm">Continue</button>
      </div>
      <ActionDialog open={confirm} title="Confirm your payout" confirmLabel={`Request ${bdt(f.amount)}`} busy={busy} onCancel={() => setConfirm(false)} onConfirm={submit}>
        <p>Pay <b>{bdt(f.amount)}</b> to <b>{user?.name}</b> by {methodLabel(f.method).toLowerCase()}{to ? <> ({to})</> : ''}?</p>
        <p className="mt-2 text-xs text-ink/60">The amount is held now and paid by EcoCycle staff after approval. EcoCycle never asks for your PIN or a one-time code.</p>
      </ActionDialog>
    </form>
  )
}

function Statements({ live, onChanged }) {
  const toast = useToast()
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [month, setMonth] = useState('')
  const [busy, run] = useBusy()

  useEffect(() => {
    let on = true
    myStatements()
      .then((r) => on && (setRes(r), setError(''), setMonth((m) => m || r.last_month)))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [live])

  return (
    <section className={`${panel} p-5`} aria-label="Monthly statements">
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div>
          <h2 className="font-serif text-2xl text-forest">Monthly statements</h2>
          <p className="text-sm text-ink/65">A PDF for each month with entries, made on the 1st. Ask for a past month if it is missing.</p>
        </div>
        <label className="ml-auto text-xs">Month
          <input type="month" value={month} max={res?.last_month} min={res?.opened} onChange={(e) => setMonth(e.target.value)} className={inputCls} />
        </label>
        <button disabled={busy || !month} onClick={() => run(() => requestStatement(month).then((r) => (toast(r?.status === 'queued' ? 'Your statement is being made. You get a message when it is ready.' : 'This statement is ready.'), onChanged())).catch((e) => toast(firstError(e), 'error')))}
          className="btn-outline px-4 py-2 text-sm disabled:opacity-50">Ask for this month</button>
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : res.statements.length === 0 ? (
        <p className="text-sm text-ink/65">No statements yet.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[560px] text-left text-sm">
            <thead className="text-xs text-ink/60"><tr><th className="py-2">Month</th><th className="text-right">Opening</th><th className="text-right">In</th><th className="text-right">Out</th><th className="text-right">Closing</th><th className="pl-3">File</th></tr></thead>
            <tbody className="divide-y divide-ink/[0.06]">
              {res.statements.map((s) => (
                <tr key={s.id}>
                  <td className="py-2.5">{s.month}</td>
                  <td className="text-right">{bdt(s.opening_balance)}</td>
                  <td className="text-right">{bdt(s.total_in)}</td>
                  <td className="text-right">{bdt(s.total_out)}</td>
                  <td className="text-right font-semibold">{bdt(s.closing_balance)}</td>
                  <td className="pl-3">
                    {s.status === 'ready' ? (
                      <button disabled={busy} onClick={() => run(() => downloadStatement(s.id, s.month).catch((e) => toast(e.message, 'error')))} className="text-forest underline disabled:opacity-50">Download PDF</button>
                    ) : <span className="text-xs text-[#7A4A05]"><span aria-hidden="true">⏳ </span>Being checked by EcoCycle</span>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}
