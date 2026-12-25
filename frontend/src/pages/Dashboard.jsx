import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { SplitWords } from '../components/AnimatedText'
import Sidebar, { DashboardMotto } from '../components/dashboard/Sidebar'
import Topbar from '../components/dashboard/Topbar'
import WasteChart from '../components/dashboard/WasteChart'
import RecyclingMap from '../components/dashboard/RecyclingMap'
import DIcon from '../components/dashboard/DashIcons'
import { GiftBox, VolunteerArt, WateringArt } from '../components/dashboard/DashArt'
import { dashboardSummary, isDemoMode, myActivity, myWasteBank } from '../api'
import { tips } from '../data/dashboard'
import { ActivityIcon, activityTag } from './History'
import WasteReportsPanel from '../components/reports/WasteReportsPanel'
import { hasPermission } from '../components/waste/catalogue'
import { bdt } from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'

const card = 'rounded-2xl bg-[#FBFAF5] p-5 shadow-card ring-1 ring-ink/[0.06]'
const rise = (i) => ({ animationDelay: `${0.08 * i}s` })

const statIcon = {
  bin: { name: 'bin', tint: 'bg-sage-100 text-forest' },
  recycle: { name: 'recycle', tint: 'bg-sage-100 text-forest' },
  leaf: { name: 'leaf', tint: 'bg-sage-100 text-forest' },
  star: { name: 'star', tint: 'bg-amber-100 text-amber-600' },
}

// Upcoming pickup status -> timeline dot and pill.
const statusStyle = {
  pending: { dot: 'bg-[#E9A23B]', pill: 'bg-amber-100 text-amber-800' },
  approved: { dot: 'bg-ink/30', pill: 'bg-ink/[0.07] text-ink/70' },
  scheduled: { dot: 'bg-[#2F8A45]', pill: 'bg-sage-100 text-forest' },
  assigned: { dot: 'bg-[#2F8A45]', pill: 'bg-sage-100 text-forest' },
  in_progress: { dot: 'bg-[#2E7BD6]', pill: 'bg-sky-100 text-sky-800' },
}

const fmtPickupDay = (iso) => {
  const d = new Date(`${iso}T00:00:00`)
  const today = new Date()
  const tomorrow = new Date()
  tomorrow.setDate(today.getDate() + 1)
  if (d.toDateString() === today.toDateString()) return 'Today'
  if (d.toDateString() === tomorrow.toDateString()) return 'Tomorrow'
  return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })
}

function PanelTitle({ icon, children, action, to }) {
  return (
    <div className="flex items-center justify-between gap-2">
      <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
        <DIcon name={icon} className="h-6 w-6" />
        {children}
      </h2>
      {action && (
        <Link to={to} className="shrink-0 text-xs font-medium text-forest hover:underline">
          {action}
        </Link>
      )}
    </div>
  )
}

const Skeleton = ({ h = 'h-16' }) => <div className={`${h} animate-pulse rounded-xl bg-ink/[0.04]`} />

export default function Dashboard() {
  const { user, signOut } = useAuth()
  const navigate = useNavigate()
  const [menuOpen, setMenuOpen] = useState(false)
  const [active, setActive] = useState('Dashboard')
  const firstName = (user.name || 'there').split(' ')[0]

  useEffect(() => {
    window.scrollTo(0, 0)
  }, [])

  const goTo = (label, target) => {
    setActive(label)
    setMenuOpen(false)
    if (target === 'top') window.scrollTo({ top: 0, behavior: 'smooth' })
    else document.getElementById(target)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }

  const onSignOut = () => {
    signOut()
    navigate('/')
  }

  // Live figures: this month's impact, points, next pickups, and the latest activity.
  const [summary, setSummary] = useState(null)
  const [recent, setRecent] = useState(null)
  useEffect(() => {
    if (isDemoMode) return
    dashboardSummary().then(setSummary).catch(() => setSummary({}))
    myActivity({ per_page: 4 }).then(({ data }) => setRecent(data ?? [])).catch(() => setRecent([]))
  }, [])

  const impact = summary?.impact
  const stats = [
    { key: 'collected_kg', label: 'Waste Collected', unit: 'kg', icon: 'bin' },
    { key: 'recycled_kg', label: 'Recycled', unit: 'kg', icon: 'recycle' },
    { key: 'co2_saved_kg', label: 'CO₂ Saved (est.)', unit: 'kg', icon: 'leaf' },
    { key: 'points_earned', label: 'Points Earned', unit: 'pts', icon: 'star' },
  ].map((s) => ({ ...s, value: impact?.current?.[s.key] ?? 0, change: impact?.change_percent?.[s.key] ?? null }))
  const reward = summary?.rewards
  const progress = reward?.level?.progress_percent ?? 0

  return (
    <div className="min-h-screen lg:pl-[255px]">
      <Sidebar open={menuOpen} onClose={() => setMenuOpen(false)} active={active} onNavigate={goTo} />
      <DashboardMotto />

      <div className="min-w-0">
        <Topbar user={user} onMenu={() => setMenuOpen(true)} onSignOut={onSignOut} />

        <main className="grid grid-cols-1 gap-5 p-4 sm:p-6 xl:grid-cols-[minmax(0,1fr)_350px]">
          {/* ---------- main column ---------- */}
          {/* Fills the row on wide screens, so its last box ends level with the right column. */}
          <div className="min-w-0 space-y-5 xl:flex xl:flex-col [&>*:last-child]:grow">
            {/* greeting */}
            <section className="dash-rise relative grid grid-cols-1 items-center gap-2 md:grid-cols-[1fr_auto]">
              <div>
                <h1 className="font-serif text-4xl capitalize text-forest sm:text-[44px]">
                  <SplitWords text={`Hello, ${firstName}!`} stagger={0.12} />
                </h1>
                <p className="mt-1 text-lg text-ink">Together we can make a cleaner, greener tomorrow.</p>
                <p className="mt-4 max-w-md text-sm leading-relaxed text-ink/70">
                  Your small actions make a big difference. Keep recycling and help build a sustainable future.
                </p>
              </div>
              <div className="relative hidden md:block">
                <VolunteerArt className="h-[200px] w-[340px]" />
                <p className="pointer-events-none absolute -right-2 top-0 rotate-[-12deg] font-hand text-[26px] leading-[1.05] text-forest">
                  Reduce
                  <br />
                  <span className="ml-2">Reuse</span>
                  <br />
                  <span className="ml-4">Recycle</span>
                </p>
              </div>
            </section>

            {/* stat cards */}
            <section id="impact" className="grid scroll-mt-24 grid-cols-2 gap-4 lg:grid-cols-4" aria-label="Your impact this month">
              {stats.map((s, i) => (
                <article key={s.key} className={`${card} dash-rise group flex gap-3 transition hover:-translate-y-1 hover:shadow-lg`} style={rise(i + 1)}>
                  <span className={`grid h-12 w-12 shrink-0 place-items-center rounded-full transition-transform group-hover:rotate-[-8deg] ${statIcon[s.icon].tint}`}>
                    <DIcon name={statIcon[s.icon].name} className="h-6 w-6" />
                  </span>
                  <div className="min-w-0">
                    <p className="text-xs font-medium text-ink/80">{s.label}</p>
                    <p className="mt-1 font-serif text-[24px] leading-tight text-ink sm:text-[28px]">
                      {summary ? s.value : '…'}
                      <span className="ml-1 text-base sm:text-xl">{s.unit}</span>
                    </p>
                    {s.change === null ? (
                      <p className="mt-2 text-[11px] text-ink/55">This month</p>
                    ) : (
                      <>
                        <p className={`mt-2 flex items-center gap-1 text-xs font-semibold ${s.change >= 0 ? 'text-[#2F8A45]' : 'text-[#B4442F]'}`}>
                          <DIcon name="arrowUp" className={`h-3.5 w-3.5 ${s.change < 0 ? 'rotate-180' : ''}`} />
                          {Math.abs(s.change)}%
                        </p>
                        <p className="text-[11px] text-ink/55">vs. last month</p>
                      </>
                    )}
                  </div>
                </article>
              ))}
            </section>

            {hasPermission(user, 'waste-reports.create') && <WasteReportsPanel className="dash-rise" />}

            <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
              <section id="waste" className={`${card} dash-rise scroll-mt-24`} style={rise(5)}>
                <WasteChart />
              </section>
              <section id="map" className={`${card} dash-rise scroll-mt-24`} style={rise(6)}>
                <RecyclingMap />
              </section>

              {/* recent activity */}
              <section id="history" className={`${card} dash-rise scroll-mt-24`} style={rise(7)}>
                <PanelTitle icon="clock" action="View All" to="/dashboard/history">
                  Recent Activity
                </PanelTitle>
                {recent === null ? (
                  <div className="mt-3 space-y-2">
                    <Skeleton h="h-12" />
                    <Skeleton h="h-12" />
                  </div>
                ) : recent.length === 0 ? (
                  <p className="mt-4 text-sm text-ink/60">Nothing yet. Your pickups, reports and points will show up here.</p>
                ) : (
                  <ul className="mt-3 divide-y divide-ink/[0.07]">
                    {recent.map((a) => {
                      const tag = activityTag(a)
                      return (
                        <li key={a.id}>
                          <Link to={a.path} className="group flex items-center gap-3 py-2.5">
                            <ActivityIcon type={a.type} />
                            <div className="min-w-0 flex-1">
                              <p className="truncate text-sm font-medium text-ink">{a.title}</p>
                              <p className="truncate text-xs text-ink/60">{a.detail}</p>
                            </div>
                            <span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-medium ${tag.style}`}>{tag.label}</span>
                          </Link>
                        </li>
                      )
                    })}
                  </ul>
                )}
              </section>

              {/* tips */}
              <section className={`${card} dash-rise`} style={rise(8)}>
                <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
                  <DIcon name="bulb" className="dash-glow h-6 w-6 text-amber-500" />
                  Sustainable Living Tips
                </h2>
                <ul className="mt-3 space-y-2.5">
                  {tips.map((t) => (
                    <li key={t.title}>
                      <button className="group flex w-full items-center gap-3 rounded-xl bg-white/70 p-3 text-left ring-1 ring-ink/[0.06] transition hover:bg-white hover:shadow-card">
                        <span className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-sage-100 text-forest">
                          <DIcon name={t.icon} className="h-5 w-5" />
                        </span>
                        <span className="min-w-0 flex-1">
                          <span className="block text-sm font-medium text-forest">{t.title}</span>
                          <span className="block text-xs text-ink/60">{t.body}</span>
                        </span>
                        <DIcon name="arrowRight" className="h-4 w-4 shrink-0 text-ink/50 transition-transform group-hover:translate-x-1 group-hover:text-forest" />
                      </button>
                    </li>
                  ))}
                </ul>
              </section>
            </div>
          </div>

          {/* ---------- right column ---------- */}
          <aside className="grid grid-cols-1 content-start gap-5 md:grid-cols-2 xl:grid-cols-1">
            <section id="pickups" className={`${card} dash-rise scroll-mt-24`} style={rise(2)}>
              <PanelTitle icon="calendar" action="View All" to="/dashboard/collection-history">
                Upcoming Pickups
              </PanelTitle>
              {!summary ? (
                <div className="mt-4 space-y-2">
                  <Skeleton />
                  <Skeleton />
                </div>
              ) : !summary.upcoming_pickups?.length ? (
                <div className="mt-4 rounded-xl bg-sage-50 p-4 text-sm text-ink/70">
                  No pickups booked.{' '}
                  <Link to="/dashboard/request-collection" className="font-semibold text-forest hover:underline">
                    Schedule one
                  </Link>
                </div>
              ) : (
                <ol className="relative mt-4 space-y-1 before:absolute before:bottom-6 before:left-[7px] before:top-3 before:w-px before:bg-ink/10">
                  {summary.upcoming_pickups.map((p) => {
                    const st = statusStyle[p.status] ?? statusStyle.approved
                    return (
                      <li key={p.id}>
                        <Link to={`/dashboard/collections/${p.id}`} className="relative flex gap-4 rounded-lg py-3 pr-1 transition hover:bg-sage-50">
                          <span className={`relative z-10 mt-1.5 h-[15px] w-[15px] shrink-0 rounded-full ring-4 ring-[#FBFAF5] ${st.dot}`} />
                          <div className="min-w-0 flex-1">
                            <p className="text-sm font-semibold text-ink">
                              {fmtPickupDay(p.date)}
                              {p.window ? `, ${p.window}` : ''}
                            </p>
                            <p className="mt-0.5 truncate text-sm text-ink/80">{p.category ?? 'Waste pickup'}</p>
                            <p className="mt-0.5 truncate text-xs text-ink/55">
                              {[p.estimated_quantity != null && `${p.estimated_quantity} ${p.quantity_unit}`, p.place].filter(Boolean).join(' • ')}
                            </p>
                          </div>
                          <span className={`h-fit shrink-0 rounded-full px-2.5 py-1 text-xs font-medium ${st.pill}`}>{p.status_label}</span>
                        </Link>
                      </li>
                    )
                  })}
                </ol>
              )}
            </section>

            {hasPermission(user, 'waste-bank.view-own') && <BankCard style={rise(3)} />}

            <section id="rewards" className="dash-rise relative scroll-mt-24 overflow-hidden rounded-2xl bg-[#FBF3D9] p-5 shadow-card ring-1 ring-amber-900/10" style={rise(3)}>
              <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
                <DIcon name="trophy" className="h-6 w-6 text-amber-500" />
                Your Rewards
              </h2>
              <p className="mt-4 font-serif text-[40px] leading-none text-forest">
                {reward ? reward.balance : '…'} <span className="text-3xl">pts</span>
              </p>
              <p className="mt-3 max-w-[60%] text-xs text-[#6B5A1E]">
                {reward?.level ? (reward.level.next_at ? `${reward.level.name} · next level, ${reward.level.next_name}, at ${reward.level.next_at} pts` : `${reward.level.name} · top level`) : 'Your level'}
              </p>
              <div
                className="mt-3 h-2.5 max-w-[200px] overflow-hidden rounded-full bg-white/70"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={progress}
                aria-label="Progress to the next level"
              >
                <div className="dash-fill h-full rounded-full bg-[#2F8A45]" style={{ width: `${progress}%` }} />
              </div>
              <Link to="/dashboard/rewards" className="btn-primary relative z-10 mt-5 inline-flex px-7 py-2.5 text-sm">
                View Rewards
              </Link>
              <p className="pointer-events-none absolute right-4 top-4 rotate-[-14deg] text-right font-hand text-xl leading-[1.05] text-forest">
                Recycle
                <br />
                Earn
                <br />
                Grow
              </p>
              <GiftBox className="absolute -bottom-1 right-2 h-32 w-28" />
            </section>

            <section className="dash-rise relative overflow-hidden rounded-2xl px-6 py-6" style={rise(4)} aria-label="Motivation">
              <svg viewBox="0 0 340 110" preserveAspectRatio="none" className="absolute inset-0 h-full w-full" aria-hidden="true">
                <path d="M8 18C60 4 160 10 250 6s86 8 84 30c-2 26 6 46-4 60-14 14-110 6-180 8S6 110 4 82 -4 30 8 18z" fill="#DCE5CC" />
              </svg>
              <div className="relative flex items-center gap-3">
                <DIcon name="leaf" className="dash-sway-x h-9 w-9 shrink-0 text-[#4E9A5B]" />
                <p className="flex-1 font-serif text-2xl leading-tight text-forest">
                  A cleaner planet
                  <br />
                  is in your hands.
                </p>
                <DIcon name="leaf" className="dash-sway-x h-9 w-9 shrink-0 -scale-x-100 text-[#4E9A5B]" />
              </div>
            </section>

            <section className="dash-rise relative h-[210px] overflow-hidden rounded-2xl bg-forest-800 p-6 text-white shadow-card" style={rise(5)}>
              <h2 className="relative z-10 max-w-[170px] font-serif text-[28px] leading-[1.1]">Let's make everyday eco-friendly</h2>
              <button
                onClick={() => navigate('/dashboard/request-collection')}
                className="group relative z-10 mt-5 inline-flex items-center gap-2 rounded-full bg-white px-5 py-2.5 text-sm font-semibold text-forest transition hover:-translate-y-0.5 hover:shadow-lg"
              >
                Schedule a Pickup
                <DIcon name="arrowRight" className="h-4 w-4 transition-transform group-hover:translate-x-1" />
              </button>
              <WateringArt className="absolute -bottom-1 -right-1 h-[180px] w-[210px]" />
            </section>

            <p className="text-center text-xs text-ink/45 md:col-span-2 xl:col-span-1">
              <Link to="/" className="hover:text-forest hover:underline">Back to website</Link>
            </p>
          </aside>
        </main>
      </div>
    </div>
  )
}

/** STEP 19: the resident's waste bank in one card (available, on hold). Updates live. */
function BankCard({ style }) {
  const live = useLiveVersion(['waste-bank'])
  const [d, setD] = useState(null)
  useEffect(() => {
    if (isDemoMode) return undefined
    let on = true
    myWasteBank().then((r) => on && setD(r)).catch(() => on && setD(false))
    return () => {
      on = false
    }
  }, [live])
  if (d === false) return null
  return (
    <section className="dash-rise rounded-2xl bg-[#E6F2E3] p-5 shadow-card ring-1 ring-[#1F5C2E]/15" style={style} aria-label="Waste bank">
      <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest"><DIcon name="wallet" className="h-6 w-6" />Waste Bank</h2>
      <p className="mt-3 font-serif text-[34px] leading-none text-forest">{d ? bdt(d.account.available_balance) : '…'}</p>
      <p className="mt-1 text-xs text-ink/65">Available{d && d.account.held_balance !== '0.00' ? ` · ${bdt(d.account.held_balance)} on hold` : ''}{d?.waiting_deposits ? ` · ${d.waiting_deposits} being checked` : ''}</p>
      <Link to="/dashboard/waste-bank" className="btn-primary mt-4 inline-flex px-6 py-2 text-sm">Open waste bank</Link>
    </section>
  )
}
