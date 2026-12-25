import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { isDemoMode, myDeposit } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { CorrectionBadge, DepositBadge, Loading, bdt, firstError, fmtDate, fmtDateTime } from '../components/wastebank/bankKit'
import { GradeBadge } from '../components/recycling/recyclingKit'
import { useLiveVersion } from '../live'

/** /dashboard/waste-bank/deposits/:id (STEP 19): how a deposit was calculated, line by line. */
export default function WasteBankDeposit() {
  const { id } = useParams()
  const live = useLiveVersion(['waste-bank'])
  const [d, setD] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode) return undefined
    let on = true
    myDeposit(id)
      .then((r) => on && (setD(r), setError('')))
      .catch((e) => on && setError(e.status === 404 ? 'This deposit was not found.' : firstError(e)))
    return () => {
      on = false
    }
  }, [id, live])

  return (
    <DashboardShell active="Waste Bank">
      <Link to="/dashboard/waste-bank" className="text-sm text-forest underline">← Waste Bank</Link>
      {error ? <div className="mt-4"><FormError message={error} /></div> : !d ? <div className="mt-4"><Loading /></div> : (
        <div className="mt-3 space-y-5">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h1 className="font-serif text-4xl text-forest">Deposit {d.deposit_code}</h1>
              <p className="mt-1 text-sm text-ink/70">
                {d.center?.name} · received {fmtDate(d.received_on)} · recycling <Link className="underline" to={`/dashboard/recycling/${d.submission.id}`}>{d.submission.code}</Link>
              </p>
            </div>
            <DepositBadge status={d.status} size="lg" />
          </div>

          {d.status === 'pending_price' && <p className="rounded-xl bg-[#FDF3E1] px-4 py-3 text-sm text-[#7A4A05] ring-1 ring-[#7A4A05]/20"><span aria-hidden="true">⏳ </span>A price for one of the materials is not set yet. The money is added as soon as it is.</p>}
          {d.status === 'pending_review' && <p className="rounded-xl bg-[#FDF3E1] px-4 py-3 text-sm text-[#7A4A05] ring-1 ring-[#7A4A05]/20"><span aria-hidden="true">⏳ </span>Large deposits are checked by an admin before the money is added.</p>}
          {['rejected', 'reversed'].includes(d.status) && d.reason && <p className="rounded-xl bg-[#FDE8E4] px-4 py-3 text-sm text-[#8A2414] ring-1 ring-[#8A2414]/20">{d.reason}</p>}

          <section className={`${panel} p-5`} aria-label="How it was calculated">
            <h2 className="mb-3 font-serif text-2xl text-forest">How it was calculated</h2>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[600px] text-left text-sm">
                <thead className="text-xs text-ink/60"><tr><th className="py-2">Material</th><th>Grade</th><th className="text-right">Accepted</th><th className="text-right">Price / kg</th><th className="text-right">Value</th><th className="pl-4">Rejected</th></tr></thead>
                <tbody className="divide-y divide-ink/[0.06]">
                  {d.lines.map((l) => (
                    <tr key={l.id} className="align-top">
                      <td className="py-2.5">{l.material}</td>
                      <td><GradeBadge grade={l.grade} /></td>
                      <td className="text-right">{l.accepted_weight_kg} kg</td>
                      <td className="text-right">{l.price_per_kg ? bdt(l.price_per_kg) : <span className="text-xs text-ink/55">{l.grade === 'rejected' ? 'no value' : 'not set yet'}</span>}</td>
                      <td className="text-right font-semibold">{l.value != null ? bdt(l.value) : '–'}{l.formula && <span className="block text-xs font-normal text-ink/55">{l.formula.replace(/BDT/g, '৳')}</span>}</td>
                      <td className="pl-4 text-ink/70">{l.rejected_weight_kg !== '0.00' ? `${l.rejected_weight_kg} kg${l.rejected_reason ? ` (${l.rejected_reason})` : ''}` : '–'}</td>
                    </tr>
                  ))}
                </tbody>
                <tfoot><tr className="font-semibold"><td className="pt-3" colSpan={2}>Total</td><td className="pt-3 text-right">{d.total_weight_kg} kg</td><td /><td className="pt-3 text-right">{bdt(d.total_value)}</td><td className="pl-4 pt-3 text-ink/70">{d.rejected_weight_kg} kg</td></tr></tfoot>
              </table>
            </div>
            <p className="mt-3 text-xs text-ink/60">Each line is accepted kg × the price on the day the center received it, rounded to the nearest paisa (half up). The total is the sum of the lines. Rejected weight has no value.</p>
          </section>

          <section className={`${panel} p-5`} aria-label="Points">
            <h2 className="font-serif text-2xl text-forest">Points: {d.points_now}</h2>
            <p className="mt-1 text-sm text-ink/70">{d.points_rule.text} Points are not money.</p>
          </section>

          {d.corrections.length > 0 && (
            <section className={`${panel} p-5`} aria-label="Corrections">
              <h2 className="mb-3 font-serif text-2xl text-forest">Corrections</h2>
              <ul className="space-y-3">
                {d.corrections.map((c) => (
                  <li key={c.id} className="rounded-xl p-3 ring-1 ring-ink/[0.08]">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <b>{c.value_change.startsWith('-') ? `− ${bdt(c.value_change.slice(1))}` : bdt(c.value_change, { sign: true })} · {c.points_change > 0 ? '+' : ''}{c.points_change} pts</b>
                      <CorrectionBadge status={c.status} />
                    </div>
                    <p className="mt-1 text-sm text-ink/70">
                      {c.before?.accepted_weight_kg} kg {c.before?.grade ? `grade ${c.before.grade}` : ''} → {c.after?.accepted_weight_kg} kg {c.after?.grade ? `grade ${c.after.grade}` : ''}. Reason: {c.reason}
                    </p>
                    <p className="text-xs text-ink/55">{fmtDateTime(c.created_at)}{c.decision_note ? ` · ${c.decision_note}` : ''}</p>
                  </li>
                ))}
              </ul>
              <p className="mt-3 text-xs text-ink/60">A correction uses the original day&apos;s price and adds one new entry; the first entry never changes.</p>
            </section>
          )}
          <p className="text-sm">Current value after corrections: <b>{bdt(d.value_now)}</b>{d.credited_at && <> · credited {fmtDateTime(d.credited_at)}</>}</p>
        </div>
      )}
    </DashboardShell>
  )
}
