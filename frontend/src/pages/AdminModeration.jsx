import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import {
  adminAddModerationWord, adminAppeals, adminDecideAppeal, adminModerationDecide, adminModerationItem, adminModerationQueue, adminModerationWords, adminReviewFlag,
  adminRuleResults, adminTestText, adminUpdateModerationWord,
} from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import {
  ActionDialog, Chip, Empty, FlagBadge, ListingBadge, Loading, SOURCE_LABEL, Stat, Tabs, firstError, fmtDateTime, inputCls, kg, labelCls, perKg, placeText, reasonLabel, useBusy,
  useNotify, useVersion,
} from '../components/marketplace/mkKit'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

const TYPE_LABEL = { listing: 'Listing', user: 'Person', reuse_post: 'Reuse post', offer: 'Offer', message: 'Message', review: 'Rating' }
const ACTIONS = [
  ['keep', 'Keep (no problem)'],
  ['hide', 'Hide'],
  ['remove', 'Remove'],
  ['warn', 'Warn the owner'],
  ['suspend', 'Suspend from the marketplace'],
]
const CATEGORIES = [['payment', 'Payment requests'], ['code', 'Codes and passwords'], ['contact', 'Contact details'], ['price', 'Prices (free posts)'], ['forbidden', 'Forbidden items'], ['offensive', 'Offensive words']]
const LANGS = { en: 'English', bn: 'Bangla', banglish: 'Banglish' }
const RULE_LABEL = {
  script: 'Script or code', contact: 'Contact details', link: 'Link', asks_payment: 'Asks for payment', asks_code: 'Asks for a code', price_in_free_post: 'Price in a free post',
  forbidden_item: 'Forbidden item', offensive: 'Offensive words', duplicate: 'Same text again', burst: 'Many posts quickly', shouting: 'All capitals', check_failed: 'Check did not run',
}
const DECISION = {
  allow: { label: 'Allowed', icon: '✓', tone: 'bg-[#E6F2E3] text-[#1F5C2E] ring-[#1F5C2E]/20' },
  review: { label: 'Sent to review', icon: '⏳', tone: 'bg-[#FDF3E1] text-[#7A4A05] ring-[#7A4A05]/20' },
  block: { label: 'Blocked', icon: '✕', tone: 'bg-[#FDE8E4] text-[#8A2414] ring-[#8A2414]/20' },
}
const Decision = ({ d }) => <Chip meta={DECISION[d] ?? { label: d, icon: '•', tone: 'bg-ink/5 text-ink/70 ring-ink/15' }} />

/**
 * /admin/moderation (STEP 20), marketplace.moderate: reported and automatically flagged things,
 * one item with every flag (staff see who reported), the owner's history and decisions; appeals
 * (decided by another staff member when there is one); the word lists of the "Automatic text
 * check" with a test box; and how each rule did. These are rules and word lists, not AI.
 */
export default function AdminModeration() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'marketplace.moderate')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') || 'queue'
  const [live, changed] = useVersion(useLiveVersion(['moderation'], { staff: true }))

  if (!allowed) return <DashboardShell active="Moderation"><p className={`${panel} p-6 text-sm`}>You do not have access to moderation.</p></DashboardShell>
  return (
    <DashboardShell active="Moderation">
      <h1 className="font-serif text-4xl text-forest">Moderation</h1>
      <p className="mb-4 mt-1 max-w-2xl text-sm text-ink/70">Reports from people and the automatic text check land here. Owners are told the reason, never who reported. Suspension only affects the marketplace and reuse board.</p>
      <Tabs value={tab} onChange={(t) => setParams(t === 'queue' ? {} : { tab: t })} tabs={[['queue', 'Queue'], ['appeals', 'Appeals'], ['words', 'Automatic text check'], ['rules', 'Rule results']]} />
      {tab === 'queue' && <Queue live={live} onChanged={changed} />}
      {tab === 'appeals' && <Appeals live={live} onChanged={changed} />}
      {tab === 'words' && <Words />}
      {tab === 'rules' && <Rules live={live} />}
    </DashboardShell>
  )
}

function Queue({ live, onChanged }) {
  const [source, setSource] = useState('')
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [open, setOpen] = useState(null)
  // Below the two-column layout the detail sits under the list: bring it into view.
  const detailRef = useRef(null)
  useEffect(() => {
    if (open && window.matchMedia('(max-width: 1279px)').matches) detailRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }, [open])
  useEffect(() => {
    let on = true
    adminModerationQueue({ source: source || undefined }).then((r) => on && (setRows(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [source, live])
  return (
    <div className="grid grid-cols-1 gap-5 xl:grid-cols-5">
      <section className="xl:col-span-2" aria-label="Queue" aria-live="polite">
        <label className="mb-3 block text-xs font-semibold sm:w-60">From
          <select value={source} onChange={(e) => setSource(e.target.value)} className={inputCls}><option value="">All sources</option><option value="user">Reports by people</option><option value="text_rules">Automatic text check</option><option value="photo_check">Automatic photo check</option></select>
        </label>
        {error ? <FormError message={error} /> : !rows ? <Loading h="h-64" /> : rows.length === 0 ? <Empty title="The queue is empty">Nothing waits for a decision.</Empty> : (
          <ul className={`${panel} divide-y divide-ink/[0.06] p-2`}>
            {rows.map((r) => {
              const key = `${r.type}:${r.id}`
              return (
                <li key={key}>
                  <button onClick={() => setOpen(r)} aria-current={open && `${open.type}:${open.id}` === key} className={`w-full rounded-xl px-3 py-3 text-left hover:bg-sage-50 ${open && `${open.type}:${open.id}` === key ? 'bg-sage-50' : ''}`}>
                    <span className="flex items-center justify-between gap-2">
                      <span className="min-w-0 truncate font-semibold text-forest">{r.title}</span>
                      <span className="shrink-0 rounded-full bg-[#FDF3E1] px-2 py-0.5 text-[11px] font-semibold text-[#7A4A05]">{r.flags} flag{r.flags === 1 ? '' : 's'}</span>
                    </span>
                    <span className="mt-0.5 block text-xs text-ink/60">{TYPE_LABEL[r.type] ?? r.type} · {r.reporters} reporter{r.reporters === 1 ? '' : 's'} · {r.reasons.map(reasonLabel).join(', ')}</span>
                    <span className="block text-xs text-ink/50">{r.sources.map((s) => SOURCE_LABEL[s] ?? s).join(' · ')}{r.hidden ? ' · hidden' : ''}</span>
                  </button>
                </li>
              )
            })}
          </ul>
        )}
      </section>
      <section ref={detailRef} className="xl:col-span-3" aria-label="Item">
        {open ? <Item type={open.type} id={open.id} live={live} onChanged={onChanged} /> : <p className={`${panel} p-6 text-sm text-ink/60`}>Choose something from the queue.</p>}
      </section>
    </div>
  )
}

function Content({ type, c }) {
  if (type === 'listing' && c?.title) {
    return (
      <div className="rounded-xl bg-sage-50/60 p-3 text-sm">
        <div className="flex flex-wrap items-center gap-2"><span className="font-semibold">{c.kind_label}</span><ListingBadge status={c.status} /><Link to={`/dashboard/marketplace/listings/${c.id}`} className="text-xs text-forest underline">Open</Link></div>
        <p className="mt-1 font-semibold">{c.title}</p>
        {c.description && <p className="mt-1 whitespace-pre-line text-ink/75">{c.description}</p>}
        <p className="mt-1 text-xs text-ink/60">{c.category?.name} · {perKg(c.price_per_kg)} · {kg(c.remaining_kg)} · {placeText(c.location)}</p>
        {c.photos?.length > 0 && <div className="mt-2 flex gap-2 overflow-x-auto">{c.photos.map((p) => <a key={p.id} href={p.url} target="_blank" rel="noopener noreferrer"><img src={p.url} alt="" className="h-20 w-24 shrink-0 rounded-lg object-cover" /></a>)}</div>}
      </div>
    )
  }
  return <pre className="overflow-x-auto whitespace-pre-wrap rounded-xl bg-sage-50/60 p-3 text-xs">{Object.entries(c ?? {}).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join('\n')}</pre>
}

function RuleList({ rules }) {
  if (!rules?.length) return <span className="text-ink/50">no rule matched</span>
  return rules.map((r) => <span key={r.rule} className="mr-1 inline-block rounded bg-ink/5 px-1.5 py-0.5 text-[11px]">{RULE_LABEL[r.rule] ?? r.rule}{r.block ? ' (block)' : r.points ? ` +${r.points}` : ''}</span>)
}

function Item({ type, id, live, onChanged }) {
  const toast = useNotify(onChanged)
  const [d, setD] = useState(null)
  const [error, setError] = useState('')
  const [busy, run] = useBusy()
  const [action, setAction] = useState('')
  const [days, setDays] = useState('14')

  useEffect(() => {
    let on = true
    setD(null)
    adminModerationItem(type, id).then((r) => on && (setD(r), setError(''))).catch((e) => on && setError(e.status === 404 ? 'This item no longer exists.' : firstError(e)))
    return () => {
      on = false
    }
  }, [type, id, live])

  if (error) return <FormError message={error} />
  if (!d) return <Loading h="h-64" />
  const review = (f, confirm) => run(() => adminReviewFlag(f.id, confirm).then(() => toast(confirm ? 'Flag confirmed.' : 'Flag dismissed.')).catch((e) => toast(firstError(e), 'error')))

  return (
    <div className={`${panel} space-y-5 p-5`}>
      <div>
        <p className="text-xs uppercase tracking-wide text-ink/55">{TYPE_LABEL[d.type] ?? d.type}{d.hidden ? ' · hidden' : ''}</p>
        <h2 className="font-serif text-2xl text-forest">{d.title}</h2>
      </div>
      <Content type={d.type} c={d.content} />

      {d.owner && (
        <div className="rounded-xl p-3 text-sm ring-1 ring-ink/[0.08]">
          <p><span className="font-semibold">Owner:</span> {d.owner.name} · joined {d.owner.joined}{d.owner.suspended_until ? <span className="text-[#8A2414]"> · suspended until {fmtDateTime(d.owner.suspended_until)}</span> : ''}</p>
          {d.owner_history && <p className="text-xs text-ink/60">Earlier flags: {d.owner_history.flags_confirmed} confirmed, {d.owner_history.flags_dismissed} dismissed · {d.owner_history.actions.length} decision{d.owner_history.actions.length === 1 ? '' : 's'}</p>}
        </div>
      )}

      <div>
        <h3 className="font-semibold">Flags</h3>
        <ul className="mt-2 space-y-2">
          {d.flags.map((f) => (
            <li key={f.id} className="rounded-xl p-3 text-sm ring-1 ring-ink/[0.08]">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span><span className="font-semibold">{SOURCE_LABEL[f.source] ?? f.source}</span> · {reasonLabel(f.reason)}{f.rule ? ` · ${RULE_LABEL[f.rule] ?? f.rule}` : ''}</span>
                <FlagBadge status={f.status} />
              </div>
              {f.reporter && <p className="text-xs text-ink/60">Reported by {f.reporter.name}{f.reporter.new_account ? ' (new account, does not count towards auto-hide)' : ''} · {fmtDateTime(f.created_at)}</p>}
              {!f.reporter && <p className="text-xs text-ink/60">{fmtDateTime(f.created_at)}</p>}
              {f.detail && <p className="mt-1 whitespace-pre-line text-ink/75">{f.detail}</p>}
              {f.reviewer && <p className="mt-1 text-xs text-ink/55">Checked by {f.reviewer}{f.note ? `: ${f.note}` : ''}</p>}
              {f.status === 'open' && (
                <div className="mt-2 flex gap-2">
                  <button disabled={busy} onClick={() => review(f, true)} className="btn-outline px-3 py-1 text-xs">Confirm</button>
                  <button disabled={busy} onClick={() => review(f, false)} className="px-3 py-1 text-xs text-ink/70 underline">Dismiss</button>
                </div>
              )}
            </li>
          ))}
        </ul>
      </div>

      {d.text_checks?.length > 0 && (
        <div>
          <h3 className="font-semibold">Automatic text check</h3>
          <ul className="mt-2 space-y-1 text-sm">
            {d.text_checks.map((t, i) => <li key={i} className="flex flex-wrap items-center gap-2"><Decision d={t.decision} /><span className="text-xs text-ink/60">{t.points} points · {fmtDateTime(t.at)}</span><span><RuleList rules={t.rules} /></span>{t.error && <span className="text-xs text-[#8A2414]">The check did not run, so it went to review.</span>}</li>)}
          </ul>
        </div>
      )}

      {d.actions?.length > 0 && (
        <div>
          <h3 className="font-semibold">Decisions</h3>
          <ul className="mt-2 space-y-1 text-sm">{d.actions.map((a) => <li key={a.id}>{a.action_label} · {a.reason} <span className="text-xs text-ink/55">({a.by}, {fmtDateTime(a.at)}{a.appeal ? `, appeal ${a.appeal.result ?? 'waiting'}` : ''})</span></li>)}</ul>
        </div>
      )}

      <div className="border-t border-ink/[0.06] pt-4">
        <h3 className="font-semibold">Decide</h3>
        <div className="mt-2 flex flex-wrap gap-2">
          {ACTIONS.filter(([k]) => d.type !== 'user' || ['keep', 'warn', 'suspend'].includes(k)).map(([k, l]) => (
            <button key={k} onClick={() => setAction(k)} className={k === 'keep' ? 'btn-outline px-3 py-1.5 text-xs' : k === 'suspend' || k === 'remove' ? 'rounded-full px-3 py-1.5 text-xs font-semibold text-[#8A2414] ring-1 ring-[#8A2414]/30 hover:bg-[#FDE8E4]' : 'btn-outline px-3 py-1.5 text-xs'}>{l}</button>
          ))}
        </div>
      </div>
      <ActionDialog open={!!action} title={ACTIONS.find(([k]) => k === action)?.[1] ?? ''} confirmLabel="Save decision" danger={['remove', 'suspend'].includes(action)} reason reasonLabel="Reason (the owner sees it, never who reported)" busy={busy}
        onCancel={() => setAction('')}
        onConfirm={(reason, reset) => run(() => adminModerationDecide(d.type, d.id, { action, reason, suspend_days: action === 'suspend' ? Number(days) : undefined })
          .then(() => (reset(), setAction(''), toast('Decision saved. The owner was told.'))).catch((e) => toast(firstError(e), 'error')))}
        extra={action === 'suspend' && <label className="mt-3 block text-sm font-semibold">Days<input type="number" min={1} max={365} value={days} onChange={(e) => setDays(e.target.value)} className={inputCls} /></label>}>
        <p>{action === 'keep' ? 'Open flags are dismissed and a hidden item is shown again.' : 'The owner can appeal once.'}</p>
      </ActionDialog>
    </div>
  )
}

function Appeals({ live, onChanged }) {
  const toast = useNotify(onChanged)
  const [openOnly, setOpenOnly] = useState(true)
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const [deciding, setDeciding] = useState(null)
  const [busy, run] = useBusy()
  useEffect(() => {
    let on = true
    adminAppeals({ open: openOnly ? 1 : 0 }).then((r) => on && (setRows(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [openOnly, live])
  return (
    <section aria-label="Appeals">
      <label className="mb-3 flex items-center gap-2 text-sm"><input type="checkbox" checked={openOnly} onChange={(e) => setOpenOnly(e.target.checked)} />Only waiting appeals</label>
      {error ? <FormError message={error} /> : !rows ? <Loading /> : rows.length === 0 ? <Empty title="No appeals">Nothing waits.</Empty> : (
        <ul className="grid grid-cols-1 gap-3 lg:grid-cols-2">
          {rows.map((ap) => (
            <li key={ap.id} className={`${panel} p-4 text-sm`}>
              <p className="font-semibold">{ap.user?.name} appealed: {ap.action?.action_label}</p>
              <p className="text-xs text-ink/60">Decision by {ap.action?.by} · {ap.action?.reason} · {fmtDateTime(ap.created_at)}</p>
              <p className="mt-2 whitespace-pre-line rounded-lg bg-sage-50/60 p-2">{ap.text}</p>
              {ap.result ? <p className="mt-2 text-xs">{ap.result === 'overturned' ? '✓ Overturned' : '✕ Upheld'}{ap.note ? ` · ${ap.note}` : ''}{ap.same_staff ? ' · decided by the same staff member (only one moderator)' : ''}</p> : (
                <>
                  {ap.decided_by_you_before && <p className="mt-2 text-xs text-[#7A4A05]">You made the first decision. Another moderator should decide; if you are the only one, it is recorded.</p>}
                  <div className="mt-2 flex gap-2">
                    <button disabled={busy} onClick={() => setDeciding({ ap, overturn: true })} className="btn-primary px-3 py-1 text-xs">Overturn</button>
                    <button disabled={busy} onClick={() => setDeciding({ ap, overturn: false })} className="btn-outline px-3 py-1 text-xs">Uphold</button>
                  </div>
                </>
              )}
            </li>
          ))}
        </ul>
      )}
      <ActionDialog open={!!deciding} title={deciding?.overturn ? 'Overturn the decision?' : 'Uphold the decision?'} confirmLabel="Save" reason reasonLabel="Note (the person sees it)" busy={busy}
        onCancel={() => setDeciding(null)}
        onConfirm={(note, reset) => run(() => adminDecideAppeal(deciding.ap.id, deciding.overturn, note).then(() => (reset(), setDeciding(null), toast('Appeal decided.'))).catch((e) => (setDeciding(null), toast(firstError(e), 'error'))))}>
        <p>{deciding?.overturn ? 'The item is shown again or the suspension ends.' : 'The decision stays.'}</p>
      </ActionDialog>
    </section>
  )
}

function Words() {
  const toast = useToast()
  const [category, setCategory] = useState('')
  const [words, setWords] = useState(null)
  const [error, setError] = useState('')
  const [tick, setTick] = useState(0)
  const [busy, run] = useBusy()
  const [nw, setNw] = useState({ term: '', language: 'en', category: 'payment', points: '2' })
  const [test, setTest] = useState({ text: '', kind: 'listing', free: false })
  const [result, setResult] = useState(null)

  useEffect(() => {
    let on = true
    adminModerationWords({ category: category || undefined }).then((r) => on && (setWords(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [category, tick])
  const refresh = () => setTick((x) => x + 1)
  const add = (e) => {
    e.preventDefault()
    if (nw.term.trim().length < 2) return toast('Write a word or phrase.', 'error')
    run(() => adminAddModerationWord({ ...nw, term: nw.term.trim(), points: Number(nw.points) }).then(() => (toast('Word saved.'), setNw({ ...nw, term: '' }), refresh())).catch((x) => toast(firstError(x), 'error')))
  }
  const update = (w, fields, msg) => run(() => adminUpdateModerationWord(w.id, fields).then(() => (toast(msg), refresh())).catch((x) => toast(firstError(x), 'error')))
  const runTest = (e) => {
    e.preventDefault()
    if (!test.text.trim()) return
    run(() => adminTestText(test).then(setResult).catch((x) => toast(firstError(x), 'error')))
  }
  const review = words?.filter((w) => w.needs_review).length ?? 0

  return (
    <div className="grid grid-cols-1 gap-5 xl:grid-cols-3">
      <section className={`${panel} p-5 xl:col-span-2`} aria-label="Word lists">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="font-serif text-2xl text-forest">Word lists</h2>
            <p className="text-xs text-ink/60">English, Bangla and Banglish. Whole words only; “without battery” does not match “battery”.{review > 0 && <span className="text-[#7A4A05]"> {review} starter word{review === 1 ? '' : 's'} to check.</span>}</p>
          </div>
          <label className="text-xs font-semibold">List
            <select value={category} onChange={(e) => setCategory(e.target.value)} className={inputCls}><option value="">All</option>{CATEGORIES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
          </label>
        </div>
        <form onSubmit={add} className="mt-4 grid grid-cols-2 gap-2 rounded-xl bg-sage-50/60 p-3 sm:grid-cols-5">
          <label className="col-span-2 text-xs font-semibold">Word or phrase<input value={nw.term} onChange={(e) => setNw({ ...nw, term: e.target.value })} maxLength={80} className={inputCls} /></label>
          <label className="text-xs font-semibold">Language<select value={nw.language} onChange={(e) => setNw({ ...nw, language: e.target.value })} className={inputCls}>{Object.entries(LANGS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
          <label className="text-xs font-semibold">List<select value={nw.category} onChange={(e) => setNw({ ...nw, category: e.target.value })} className={inputCls}>{CATEGORIES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
          <div className="flex items-end gap-2">
            <label className="flex-1 text-xs font-semibold">Points<select value={nw.points} onChange={(e) => setNw({ ...nw, points: e.target.value })} className={inputCls}>{[1, 2, 3, 4, 5].map((n) => <option key={n}>{n}</option>)}</select></label>
            <button disabled={busy} className="btn-primary px-3 py-2 text-xs">Add</button>
          </div>
        </form>
        {error ? <div className="mt-4"><FormError message={error} /></div> : !words ? <div className="mt-4"><Loading /></div> : words.length === 0 ? <p className="mt-4 text-sm text-ink/60">No words in this list.</p> : (
          <div className="mt-4 overflow-x-auto">
            <table className="w-full min-w-[560px] text-left text-sm">
              <thead className="text-xs text-ink/55"><tr><th className="py-2 pr-3 font-semibold">Word</th><th className="pr-3 font-semibold">Language</th><th className="pr-3 font-semibold">List</th><th className="pr-3 font-semibold">Points</th><th className="font-semibold">State</th><th /></tr></thead>
              <tbody className="divide-y divide-ink/[0.06]">
                {words.map((w) => (
                  <tr key={w.id} className={w.active ? '' : 'text-ink/45'}>
                    <td className="py-2 pr-3 font-medium" lang={w.language === 'bn' ? 'bn' : undefined}>{w.term}</td>
                    <td className="pr-3">{LANGS[w.language] ?? w.language}</td>
                    <td className="pr-3">{CATEGORIES.find(([k]) => k === w.category)?.[1] ?? w.category}</td>
                    <td className="pr-3">
                      <select aria-label={`Points for ${w.term}`} value={w.points} disabled={busy} onChange={(e) => update(w, { points: Number(e.target.value) }, 'Points saved.')} className="rounded-lg border border-ink/15 bg-white px-1.5 py-1 text-xs">{[1, 2, 3, 4, 5].map((n) => <option key={n}>{n}</option>)}</select>
                    </td>
                    <td className="text-xs">{w.active ? 'On' : 'Off'}{w.needs_review && <span className="ml-1 rounded bg-[#FDF3E1] px-1.5 py-0.5 text-[#7A4A05]">starter, check it</span>}</td>
                    <td className="whitespace-nowrap py-2 text-right text-xs">
                      {w.needs_review && <button disabled={busy} onClick={() => update(w, { checked: true }, 'Marked as checked.')} className="mr-2 text-forest underline">Checked</button>}
                      <button disabled={busy} onClick={() => update(w, { active: !w.active }, w.active ? 'Switched off.' : 'Switched on.')} className="text-ink/70 underline">{w.active ? 'Switch off' : 'Switch on'}</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <section className={`${panel} h-fit p-5`} aria-label="Try a text">
        <h2 className="font-serif text-2xl text-forest">Try a text</h2>
        <p className="text-xs text-ink/60">Nothing is saved. Shows what the automatic text check would do.</p>
        <form onSubmit={runTest} className="mt-3 space-y-3">
          <label className={labelCls}>Text<textarea value={test.text} onChange={(e) => setTest({ ...test, text: e.target.value })} rows={5} maxLength={2000} className={inputCls} placeholder="Call 01712345678 for bkash payment" /></label>
          <div className="grid grid-cols-2 gap-2">
            <label className="text-xs font-semibold">Where<select value={test.kind} onChange={(e) => setTest({ ...test, kind: e.target.value })} className={inputCls}><option value="listing">Listing</option><option value="reuse">Reuse post</option><option value="offer">Offer</option><option value="message">Chat message</option><option value="review">Rating</option></select></label>
            <label className="mt-5 flex items-center gap-2 text-sm"><input type="checkbox" checked={test.free} onChange={(e) => setTest({ ...test, free: e.target.checked })} />Free post</label>
          </div>
          <button disabled={busy || !test.text.trim()} className="btn-primary px-4 py-2 text-sm">Check</button>
        </form>
        {result && (
          <div className="mt-4 space-y-2 rounded-xl bg-sage-50/60 p-3 text-sm" aria-live="polite">
            <div className="flex items-center gap-2"><Decision d={result.decision} /><span className="text-xs text-ink/60">{result.points} points</span></div>
            <div><RuleList rules={result.rules} /></div>
            {result.rules?.length > 0 && <ul className="space-y-0.5 text-xs text-ink/65">{result.rules.map((r) => <li key={r.rule}>{RULE_LABEL[r.rule] ?? r.rule}{r.sample ? `: “${r.sample}”` : ''}</li>)}</ul>}
            {result.decision !== 'allow' && <p className="text-xs text-ink/60">The person would see: “{result.user_message}”</p>}
          </div>
        )}
      </section>
    </div>
  )
}

function Rules({ live }) {
  const [r, setR] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    let on = true
    adminRuleResults().then((x) => on && (setR(x), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [live])
  if (error) return <FormError message={error} />
  if (!r) return <Loading />
  const c = r.checks ?? {}
  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <Stat label="Allowed" value={c.allow ?? 0} />
        <Stat label="Sent to review" value={c.review ?? 0} />
        <Stat label="Blocked" value={c.block ?? 0} />
        <Stat label="Check did not run" value={r.failures ?? 0} hint="These went to review." />
      </div>
      <section className={`${panel} p-5`} aria-label="Rules">
        <h2 className="font-serif text-2xl text-forest">{r.checker}</h2>
        <p className="text-xs text-ink/60">Flags each rule made and what staff decided. A low confirmed share means the rule flags too much; lower its words&apos; points or switch words off.</p>
        {r.rules.length === 0 ? <p className="mt-3 text-sm text-ink/60">No results yet.</p> : (
          <div className="mt-3 overflow-x-auto">
            <table className="w-full min-w-[560px] text-left text-sm">
              <thead className="text-xs text-ink/55"><tr><th className="py-2 pr-3 font-semibold">Rule</th><th className="pr-3 text-right font-semibold">Flags</th><th className="pr-3 text-right font-semibold">Open</th><th className="pr-3 text-right font-semibold">Confirmed</th><th className="pr-3 text-right font-semibold">Dismissed</th><th className="pr-3 text-right font-semibold">Confirmed share</th><th className="text-right font-semibold">Blocked (90 days)</th></tr></thead>
              <tbody className="divide-y divide-ink/[0.06] tabular-nums">
                {r.rules.map((x) => (
                  <tr key={x.rule}>
                    <td className="py-2 pr-3">{RULE_LABEL[x.rule] ?? x.rule}</td>
                    <td className="pr-3 text-right">{x.flags}</td><td className="pr-3 text-right">{x.open}</td><td className="pr-3 text-right">{x.confirmed}</td><td className="pr-3 text-right">{x.dismissed}</td>
                    <td className="pr-3 text-right">{x.confirmed_percent == null ? '–' : `${x.confirmed_percent}%`}</td>
                    <td className="text-right">{x.blocked}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}
