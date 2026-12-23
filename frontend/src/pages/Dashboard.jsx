import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { SplitWords } from '../components/AnimatedText'
import Sidebar from '../components/dashboard/Sidebar'
import Topbar from '../components/dashboard/Topbar'
import WasteChart from '../components/dashboard/WasteChart'
import RecyclingMap from '../components/dashboard/RecyclingMap'
import DIcon from '../components/dashboard/DashIcons'
import { GiftBox, VolunteerArt, WateringArt } from '../components/dashboard/DashArt'
import { activity, fmtWhen, pickups, rewards, stats, tips } from '../data/dashboard'
import WasteReportsPanel from '../components/reports/WasteReportsPanel'
import { hasPermission } from '../components/waste/catalogue'

const card = 'rounded-2xl bg-[#FBFAF5] p-5 shadow-card ring-1 ring-ink/[0.06]'
const rise = (i) => ({ animationDelay: `${0.08 * i}s` })

const statIcon = {
  bin: { name: 'bin', tint: 'bg-sage-100 text-forest' },
  recycle: { name: 'recycle', tint: 'bg-sage-100 text-forest' },
  leaf: { name: 'leaf', tint: 'bg-sage-100 text-forest' },
  star: { name: 'star', tint: 'bg-amber-100 text-amber-600' },
}

const statusStyle = {
  Scheduled: { dot: 'bg-[#2F8A45]', pill: 'bg-sage-100 text-forest' },
  Pending: { dot: 'bg-[#E9A23B]', pill: 'bg-amber-100 text-amber-800' },
  Upcoming: { dot: 'bg-ink/30', pill: 'bg-ink/[0.07] text-ink/70' },
}

const tagStyle = {
  Completed: 'bg-sage-100 text-forest',
  Earned: 'bg-sage-100 text-forest',
  Scheduled: 'bg-ink/[0.07] text-ink/70',
  Info: 'bg-sky-100 text-sky-800',
}

function PanelTitle({ icon, children, action, onAction }) {
  return (
    <div className="flex items-center justify-between gap-2">
      <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
        <DIcon name={icon} className="h-6 w-6" />
        {children}
      </h2>
      {action && (
        <button onClick={onAction} className="text-xs font-medium text-forest hover:underline">
          {action}
        </button>
      )}
    </div>
  )
}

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

  const progress = Math.min(100, (rewards.points / rewards.nextAt) * 100)

  return (
    <div className="min-h-screen lg:pl-[255px]">
      <Sidebar open={menuOpen} onClose={() => setMenuOpen(false)} active={active} onNavigate={goTo} />

      <div className="min-w-0">
        <Topbar user={user} onMenu={() => setMenuOpen(true)} onSignOut={onSignOut} />

        <main className="grid gap-5 p-4 sm:p-6 xl:grid-cols-[minmax(0,1fr)_350px]">
          {/* ---------- main column ---------- */}
          <div className="min-w-0 space-y-5">
            {/* greeting */}
            <section className="dash-rise relative grid items-center gap-2 md:grid-cols-[1fr_auto]">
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
                    <p className="mt-1 font-serif text-[28px] leading-tight text-ink">
                      {s.value}
                      <span className="ml-1 text-xl">{s.unit}</span>
                    </p>
                    <p className="mt-2 flex items-center gap-1 text-xs font-semibold text-[#2F8A45]">
                      <DIcon name="arrowUp" className="h-3.5 w-3.5" />
                      {s.change}%
                    </p>
                    <p className="text-[11px] text-ink/55">vs. last month</p>
                  </div>
                </article>
              ))}
            </section>

            {hasPermission(user, 'waste-reports.create') && <WasteReportsPanel className="dash-rise" />}

            <div className="grid gap-5 md:grid-cols-2">
              <section id="waste" className={`${card} dash-rise scroll-mt-24`} style={rise(5)}>
                <WasteChart />
              </section>
              <section id="map" className={`${card} dash-rise scroll-mt-24`} style={rise(6)}>
                <RecyclingMap />
              </section>

              {/* recent activity */}
              <section id="history" className={`${card} dash-rise scroll-mt-24`} style={rise(7)}>
                <PanelTitle icon="clock" action="View All">
                  Recent Activity
                </PanelTitle>
                <ul className="mt-3 divide-y divide-ink/[0.07]">
                  {activity.map((a) => (
                    <li key={a.id} className="group flex items-center gap-3 py-2.5">
                      <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-sage-100 text-forest transition-transform group-hover:scale-110">
                        <DIcon name={a.icon} className="h-5 w-5" />
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium text-ink">{a.title}</p>
                        <p className="truncate text-xs text-ink/60">{a.detail}</p>
                      </div>
                      <span className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-medium ${tagStyle[a.tag]}`}>{a.tag}</span>
                    </li>
                  ))}
                </ul>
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
          <aside className="grid content-start gap-5 md:grid-cols-2 xl:grid-cols-1">
            <section id="pickups" className={`${card} dash-rise scroll-mt-24`} style={rise(2)}>
              <PanelTitle icon="calendar" action="View All">
                Upcoming Pickups
              </PanelTitle>
              <ol className="relative mt-4 space-y-1 before:absolute before:bottom-6 before:left-[7px] before:top-3 before:w-px before:bg-ink/10">
                {pickups.map((p) => (
                  <li key={p.id} className="relative flex gap-4 rounded-lg py-3 pr-1 transition hover:bg-sage-50">
                    <span className={`relative z-10 mt-1.5 h-[15px] w-[15px] shrink-0 rounded-full ring-4 ring-[#FBFAF5] ${statusStyle[p.status].dot}`} />
                    <div className="min-w-0 flex-1">
                      <p className="text-sm font-semibold text-ink">{fmtWhen(p.when)}</p>
                      <p className="mt-0.5 text-sm text-ink/80">{p.materials}</p>
                      <p className="mt-0.5 text-xs text-ink/55">
                        {p.kg.toFixed(1)} kg • {p.place}
                      </p>
                    </div>
                    <span className={`h-fit shrink-0 rounded-full px-2.5 py-1 text-xs font-medium ${statusStyle[p.status].pill}`}>{p.status}</span>
                  </li>
                ))}
              </ol>
            </section>

            <section id="rewards" className="dash-rise relative scroll-mt-24 overflow-hidden rounded-2xl bg-[#FBF3D9] p-5 shadow-card ring-1 ring-amber-900/10" style={rise(3)}>
              <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
                <DIcon name="trophy" className="h-6 w-6 text-amber-500" />
                Your Rewards
              </h2>
              <p className="mt-4 font-serif text-[40px] leading-none text-forest">
                {rewards.points} <span className="text-3xl">pts</span>
              </p>
              <p className="mt-3 text-xs text-[#6B5A1E]">Next reward at {rewards.nextAt} pts</p>
              <div
                className="mt-3 h-2.5 max-w-[200px] overflow-hidden rounded-full bg-white/70"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={rewards.nextAt}
                aria-valuenow={rewards.points}
                aria-label="Progress to next reward"
              >
                <div className="dash-fill h-full rounded-full bg-[#2F8A45]" style={{ width: `${progress}%` }} />
              </div>
              <button className="btn-primary mt-5 px-7 py-2.5 text-sm">View Rewards</button>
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
              Showing sample data · <Link to="/" className="hover:text-forest hover:underline">Back to website</Link>
            </p>
          </aside>
        </main>
      </div>
    </div>
  )
}
