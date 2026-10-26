import { useEffect, useState } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { goToContact } from '../contact'
import { Logo, MenuIcon } from './icons'

const links = [
  { label: 'Home', href: '#home' },
  { label: 'About', href: '#about' },
  { label: 'Services', href: '#services' },
  { label: 'How It Works', href: '#how-it-works' },
  { label: 'Impact', href: '#impact' },
  { label: 'Contact', href: '#contact' },
]

export default function Navbar() {
  const { pathname, hash, key } = useLocation()
  const { user, signOut } = useAuth()
  const navigate = useNavigate()
  const onHome = pathname === '/'
  const [open, setOpen] = useState(false)
  const [scrolled, setScrolled] = useState(false)
  const [progress, setProgress] = useState(0)
  const [active, setActive] = useState('#home')

  useEffect(() => {
    const onScroll = () => {
      const max = document.documentElement.scrollHeight - window.innerHeight
      setScrolled(window.scrollY > 8)
      setProgress(max > 0 ? window.scrollY / max : 0)
      if (!onHome) return
      // highlight the section currently under the navbar
      let current = '#home'
      for (const { href } of links) {
        const el = document.querySelector(href)
        if (el && el.getBoundingClientRect().top <= 120) current = href
      }
      setActive(current)
    }
    onScroll()
    window.addEventListener('scroll', onScroll, { passive: true })
    return () => window.removeEventListener('scroll', onScroll)
  }, [onHome])

  useEffect(() => {
    document.body.style.overflow = open ? 'hidden' : ''
  }, [open])

  useEffect(() => {
    setOpen(false)
  }, [pathname])

  // a /#contact (or /login#contact …) URL lands on the footer's email box on any page
  useEffect(() => {
    if (hash === '#contact') goToContact()
  }, [hash, key])

  // Escape closes the mobile menu
  useEffect(() => {
    if (!open) return
    const onKey = (e) => e.key === 'Escape' && setOpen(false)
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [open])

  const onSignOut = () => {
    signOut()
    setOpen(false)
    navigate('/')
  }

  const isActive = (href) => onHome && active === href

  // Contact stays on the current page: the footer (with its email box) is on every page.
  const onLinkClick = (href) => (e) => {
    setOpen(false)
    if (href === '#contact') {
      e.preventDefault()
      goToContact()
    }
  }

  return (
    <header
      className={`sticky top-0 z-50 border-b transition-all duration-300 ${
        scrolled ? 'border-ink/10 bg-cream/85 shadow-sm backdrop-blur-md' : 'border-ink/10 bg-cream'
      }`}
    >
      <nav className="container-x flex h-[70px] items-center justify-between gap-3" aria-label="Main">
        <Link to="/" className="logo-link shrink-0" aria-label="EcoCycle home">
          <Logo />
        </Link>

        <ul className="hidden items-center gap-7 lg:flex">
          {links.map(({ label, href }) => (
            <li key={href}>
              <Link
                to={`/${href}`}
                onClick={onLinkClick(href)}
                className={`relative py-2 text-sm transition-colors after:absolute after:-bottom-0.5 after:left-0 after:h-[2px] after:rounded-full after:bg-forest after:transition-all after:duration-300 ${
                  isActive(href) ? 'font-semibold text-forest after:w-full' : 'text-ink/80 after:w-0 hover:text-forest hover:after:w-full'
                }`}
              >
                {label}
              </Link>
            </li>
          ))}
        </ul>

        {/* auth buttons stay visible at every width; only the section links collapse */}
        <div className="flex items-center gap-2 sm:gap-3">
          {user ? (
            <>
              <button onClick={onSignOut} className="btn-outline hidden px-5 py-2.5 text-sm sm:inline-flex">
                Log out
              </button>
              <Link to="/dashboard" className="btn-primary px-5 py-2.5 text-sm">
                Dashboard
              </Link>
            </>
          ) : (
            <>
              <Link
                to="/login"
                className={`btn-outline px-4 py-2 text-sm sm:px-6 sm:py-2.5 ${pathname === '/login' ? 'bg-forest text-white' : ''}`}
              >
                Login
              </Link>
              <Link to="/register" className="btn-primary hidden px-5 py-2.5 text-sm sm:inline-flex">
                Get Started
              </Link>
            </>
          )}
          <button
            className="rounded-lg p-2 text-forest lg:hidden"
            onClick={() => setOpen((o) => !o)}
            aria-expanded={open}
            aria-controls="mobile-menu"
            aria-label={open ? 'Close menu' : 'Open menu'}
          >
            <MenuIcon open={open} />
          </button>
        </div>
      </nav>

      {/* scroll progress */}
      <div
        className="absolute bottom-[-1px] left-0 h-[2px] w-full origin-left bg-leaf transition-transform duration-150"
        style={{ transform: `scaleX(${progress})` }}
        aria-hidden="true"
      />

      {/* mobile menu */}
      <div
        id="mobile-menu"
        className={`overflow-hidden border-t border-ink/10 bg-cream transition-[max-height] duration-300 lg:hidden ${
          open ? 'max-h-[calc(100vh-70px)]' : 'max-h-0 border-t-0'
        }`}
      >
        <ul className="container-x flex flex-col py-4">
          {links.map(({ label, href }) => (
            <li key={href}>
              <Link
                to={`/${href}`}
                onClick={onLinkClick(href)}
                className={`block rounded-lg px-3 py-3 text-base ${isActive(href) ? 'bg-sage-100 font-semibold text-forest' : 'text-ink/80'}`}
              >
                {label}
              </Link>
            </li>
          ))}
          <li className="mt-4 grid grid-cols-2 gap-3">
            {user ? (
              <>
                <button onClick={onSignOut} className="btn-outline py-3 text-sm">
                  Log out
                </button>
                <Link to="/dashboard" className="btn-primary py-3 text-sm">
                  Dashboard
                </Link>
              </>
            ) : (
              <>
                <Link to="/login" className="btn-outline py-3 text-sm">
                  Login
                </Link>
                <Link to="/register" className="btn-primary py-3 text-sm">
                  Register
                </Link>
              </>
            )}
          </li>
        </ul>
      </div>
    </header>
  )
}
