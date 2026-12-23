import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { ArrowRight, Logo, RecyclePaths } from './icons'

// Every link points at the home-page section (or card) that covers it.
const columns = [
  {
    title: 'Platform',
    items: [
      ['AI Classification', '/#feature-ai'],
      ['Smart Bins & IoT', '/#feature-iot'],
      ['Live Waste Maps', '/#feature-gis'],
      ['Impact Analytics', '/#feature-data'],
    ],
  },
  {
    title: 'Recycling',
    items: [
      ['What We Collect', '/#collect'],
      ['How It Works', '/#how-it-works'],
      ['Waste Bank', '/#feature-bank'],
      ['Marketplace', '/#feature-market'],
    ],
  },
  {
    title: 'Community',
    items: [
      ['About EcoCycle', '/#about'],
      ['Cleanup Events', '/#community'],
      ['Our Vision', '/#vision'],
      ['Sustainability Tips', '/#tips'],
    ],
  },
]

const NEWSLETTER_KEY = 'ecocycle-newsletter'
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

// [left %, size px, duration s, delay s, kind] — leaves and glowing specks rising through the footer
const floaters = [
  [6, 14, 14, 0, 'leaf'],
  [18, 6, 10, 3, 'spark'],
  [29, 12, 16, 6, 'leaf'],
  [41, 5, 9, 1, 'spark'],
  [53, 16, 18, 9, 'leaf'],
  [64, 6, 11, 4, 'spark'],
  [76, 12, 15, 2, 'leaf'],
  [87, 5, 12, 7, 'spark'],
  [95, 14, 17, 5, 'leaf'],
]

// Order in which footer blocks rise in once the footer scrolls into view.
const stagger = (i) => ({ animationDelay: `${0.1 + i * 0.12}s` })

export default function Footer() {
  const ref = useRef(null)
  const [inView, setInView] = useState(false)
  const { user, signOut } = useAuth()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [emailError, setEmailError] = useState('')
  const [subscribed, setSubscribed] = useState(() => {
    try {
      return !!localStorage.getItem(NEWSLETTER_KEY)
    } catch {
      return false
    }
  })

  useEffect(() => {
    const el = ref.current
    if (!el || !('IntersectionObserver' in window)) {
      setInView(true)
      return
    }
    const io = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setInView(true)
          io.disconnect()
        }
      },
      { threshold: 0.15 },
    )
    io.observe(el)
    return () => io.disconnect()
  }, [])

  // No newsletter endpoint exists in the API yet, so the sign-up is remembered in this browser only.
  const onSubscribe = (e) => {
    e.preventDefault()
    const value = email.trim()
    if (!EMAIL_RE.test(value)) {
      setEmailError('Please enter a valid email address.')
      return
    }
    try {
      localStorage.setItem(NEWSLETTER_KEY, value)
    } catch {
      /* storage blocked: still show the confirmation */
    }
    setSubscribed(true)
    setEmail('')
  }

  const accountLinks = user
    ? [
        ['Dashboard', '/dashboard'],
        ['Schedule a Pickup', '/dashboard'],
      ]
    : [
        ['Log in', '/login'],
        ['Create an account', '/register'],
        ['Forgot password', '/forgot-password'],
      ]

  const onSignOut = () => {
    signOut()
    navigate('/')
  }

  return (
    <footer ref={ref} className={`relative bg-forest-900 text-white/80 ${inView ? 'footer-in' : ''}`}>
      {/* moving waves rising out of the footer, so it blends with whatever section sits above */}
      <div className="pointer-events-none absolute bottom-full left-0 h-10 w-full overflow-hidden sm:h-12" aria-hidden="true">
        <svg viewBox="0 0 2880 80" preserveAspectRatio="none" className="wave wave-slow absolute inset-0 h-full w-[200%]">
          <path d="M0 30C240 0 480 60 720 30S1200 0 1440 30 1920 60 2160 30 2640 0 2880 30V80H0z" fill="#2E6B3E" opacity=".6" />
        </svg>
        <svg viewBox="0 0 2880 80" preserveAspectRatio="none" className="wave absolute inset-0 h-full w-[200%]">
          <path d="M0 50C240 80 480 20 720 50S1200 80 1440 50 1920 20 2160 50 2640 80 2880 50V80H0z" fill="#0F2618" />
        </svg>
      </div>

      {/* background motion */}
      <div className="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
      <svg viewBox="0 0 24 24" className="absolute -right-24 top-10 h-96 w-96 animate-spin-slow opacity-[0.04]">
        <RecyclePaths color="#FFFFFF" />
      </svg>
        {floaters.map(([left, size, dur, delay, kind], i) =>
          kind === 'leaf' ? (
            <svg
              key={i}
              viewBox="0 0 24 24"
              className="float-up absolute bottom-0"
              style={{ left: `${left}%`, width: size, height: size, animationDuration: `${dur}s`, animationDelay: `${delay}s` }}
            >
              <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18z" fill={i % 3 ? '#5C8A4E' : '#8FB07A'} />
            </svg>
          ) : (
            <span
              key={i}
              className="float-up absolute bottom-0 rounded-full bg-sage-400 shadow-[0_0_10px_3px_rgba(143,176,122,0.6)]"
              style={{ left: `${left}%`, width: size, height: size, animationDuration: `${dur}s`, animationDelay: `${delay}s` }}
            />
          ),
        )}
      </div>

      <div className="container-x relative grid grid-cols-2 gap-x-6 gap-y-7 pb-8 pt-8 sm:gap-10 sm:pb-14 sm:pt-12 lg:grid-cols-3 xl:grid-cols-[1.3fr_1fr_1fr_1fr_1fr_1.4fr]">
        <div className="f-item col-span-2 sm:col-span-1" style={stagger(0)}>
          <Link to="/" className="logo-link inline-flex" aria-label="EcoCycle home">
            <Logo light size="text-xl sm:text-2xl" />
          </Link>
          <p className="mt-2 max-w-xs text-xs leading-relaxed text-white/60 sm:mt-4 sm:text-sm">
            Smart AI-powered waste management and recycling. Report waste, optimize collection, recover resources.
          </p>
        </div>

        {columns.map(({ title, items }, c) => (
          <div key={title} className="f-item" style={stagger(c + 1)}>
            <h3 className="f-heading text-xs font-semibold uppercase tracking-wider text-white sm:text-sm">{title}</h3>
            <ul className="mt-2.5 space-y-1.5 text-[13px] sm:mt-4 sm:space-y-2.5 sm:text-sm">
              {items.map(([label, to]) => (
                <li key={label}>
                  <Link to={to} className="f-link">
                    {label}
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        ))}

        <div className="f-item" style={stagger(4)}>
          <h3 className="f-heading text-xs font-semibold uppercase tracking-wider text-white sm:text-sm">Account</h3>
          <ul className="mt-2.5 space-y-1.5 text-[13px] sm:mt-4 sm:space-y-2.5 sm:text-sm">
            {accountLinks.map(([label, to]) => (
              <li key={label}>
                <Link to={to} className="f-link">
                  {label}
                </Link>
              </li>
            ))}
            {user && (
              <li>
                <button onClick={onSignOut} className="f-link">
                  Log out
                </button>
              </li>
            )}
          </ul>
        </div>

        {/* the navbar's "Contact" link lands here */}
        <div id="contact" className="f-item col-span-2 sm:col-span-1" style={stagger(5)}>
          <h3 className="f-heading text-xs font-semibold uppercase tracking-wider text-white sm:text-sm">Stay in the loop</h3>
          <p className="mt-2 text-xs text-white/60 sm:mt-4 sm:text-sm">Eco tips and pickup updates, straight to your inbox.</p>
          {subscribed ? (
            <p className="subscribed mt-3 flex items-center gap-3 rounded-full bg-leaf/15 px-4 py-2.5 text-sm sm:mt-4 sm:py-3 font-medium text-white ring-1 ring-leaf/40" role="status">
              <span className="grid h-6 w-6 place-items-center rounded-full bg-leaf text-xs">✓</span>
              You're subscribed. Welcome aboard!
            </p>
          ) : (
            <form
              className="group mt-3 flex max-w-md overflow-hidden rounded-full sm:mt-4 bg-white/10 ring-1 ring-white/15 transition-shadow focus-within:shadow-[0_0_0_4px_rgba(34,160,69,0.25)] focus-within:ring-sage-400"
              onSubmit={onSubscribe}
              noValidate
            >
              <label htmlFor="newsletter" className="sr-only">
                Email address
              </label>
              <input
                id="newsletter"
                type="email"
                required
                value={email}
                onChange={(e) => {
                  setEmail(e.target.value)
                  setEmailError('')
                }}
                aria-invalid={!!emailError}
                aria-describedby={emailError ? 'newsletter-error' : undefined}
                placeholder="you@example.com"
                className="min-w-0 flex-1 bg-transparent px-4 py-2.5 text-sm sm:py-3 text-white placeholder:text-white/40 focus:outline-none"
              />
              <button
                className="m-1 grid h-9 w-9 shrink-0 sm:h-10 sm:w-10 place-items-center rounded-full bg-leaf text-white transition duration-300 hover:rotate-[-45deg] hover:scale-110 hover:bg-sage-600"
                aria-label="Subscribe"
              >
                <ArrowRight />
              </button>
            </form>
          )}
          {emailError && !subscribed && (
            <p id="newsletter-error" className="mt-2 pl-4 text-xs font-medium text-red-300" role="alert">
              {emailError}
            </p>
          )}
        </div>
      </div>

      <div className="relative border-t border-white/10">
        <div className="container-x flex items-center justify-between gap-3 py-3 text-[11px] text-white/50 sm:py-5 sm:text-xs">
          <p className="flex items-center gap-2">
            <svg viewBox="0 0 24 24" className="h-4 w-4 animate-spin-slow" aria-hidden="true">
              <RecyclePaths color="#8FB07A" />
            </svg>
            © {new Date().getFullYear()} EcoCycle<span className="hidden md:inline"> · One Platform · One Waste Lifecycle · One Circular Future</span>
          </p>
          <button
            onClick={() => window.scrollTo({ top: 0, behavior: 'smooth' })}
            className="back-top group flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-white/70 sm:gap-2 sm:px-3 sm:py-1.5 ring-1 ring-white/15 transition hover:bg-white/10 hover:text-white"
          >
            <span className="hidden sm:inline">Back to top</span>
            <span className="sm:hidden">Top</span>
            <ArrowRight className="h-3.5 w-3.5 -rotate-90 transition-transform group-hover:-translate-y-0.5" />
          </button>
        </div>
      </div>
    </footer>
  )
}
