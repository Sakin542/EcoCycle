import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Logo } from '../icons'
import DIcon from './DashIcons'
import NotificationBell from './NotificationBell'

const initials = (name) =>
  name
    .split(/\s+/)
    .map((p) => p[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()

export default function Topbar({ user, onMenu, onSignOut }) {
  const [open, setOpen] = useState(false)
  const menuRef = useRef(null)
  const navigate = useNavigate()
  const go = (path) => {
    setOpen(false)
    navigate(path)
  }

  // close the profile menu on outside click or Escape
  useEffect(() => {
    if (!open) return
    const onDown = (e) => {
      if (!menuRef.current?.contains(e.target)) setOpen(false)
    }
    const onKey = (e) => {
      if (e.key === 'Escape') setOpen(false)
    }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open])

  // API roles are slugs like recycling_center_manager: show them as words.
  const role = user.role ? user.role.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase()) : 'User'

  return (
    <header className="sticky top-0 z-30 flex h-[72px] items-center gap-3 border-b border-ink/10 bg-cream/90 px-4 backdrop-blur-md sm:px-6">
      {/* Menu button (below lg): a soft tile with three bars of different lengths that line up on hover. */}
      <button
        type="button"
        onClick={onMenu}
        aria-label="Open menu"
        className="group relative grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-[#2F6B3F] to-forest text-cream shadow-[0_6px_16px_-6px_rgba(31,74,46,0.65)] ring-1 ring-white/10 transition duration-200 hover:-translate-y-0.5 hover:shadow-[0_10px_22px_-8px_rgba(31,74,46,0.7)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#E9A23B] focus-visible:ring-offset-2 focus-visible:ring-offset-cream active:translate-y-0 active:scale-95 lg:hidden motion-reduce:transition-none motion-reduce:hover:translate-y-0"
      >
        <span aria-hidden="true" className="flex w-5 flex-col items-start gap-[5px]">
          <span className="h-[2.5px] w-5 rounded-full bg-current transition-all duration-300 group-hover:w-5" />
          <span className="h-[2.5px] w-3 rounded-full bg-[#E9A23B] transition-all duration-300 group-hover:w-5 group-active:w-5" />
          <span className="h-[2.5px] w-4 rounded-full bg-current transition-all duration-300 group-hover:w-5 group-active:w-5" />
        </span>
      </button>

      {/* the sidebar (and its logo) is hidden below lg, so show the logo here */}
      <Link to="/" className="logo-link lg:hidden" aria-label="EcoCycle home">
        <Logo size="text-2xl" />
      </Link>

      <label className="relative hidden max-w-[520px] flex-1 md:block">
        <span className="sr-only">Search</span>
        <DIcon name="search" className="pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-ink/60" />
        <input
          type="search"
          placeholder="Search for services, recycling centers, or anything..."
          className="w-full rounded-full border border-ink/20 bg-white/60 py-2.5 pl-11 pr-4 text-sm placeholder:text-ink/45 transition focus:border-forest focus:bg-white focus:outline-none focus:ring-4 focus:ring-leaf/15"
        />
      </label>

      <div className="ml-auto flex items-center gap-3 sm:gap-5">
        <NotificationBell />

        <div className="relative" ref={menuRef}>
          <button
            onClick={() => setOpen((o) => !o)}
            className="flex items-center gap-3 rounded-full py-1 pl-1 pr-2 transition hover:bg-sage-100"
            aria-expanded={open}
            aria-haspopup="menu"
          >
            {user.profile_image_url ? (
              <img src={user.profile_image_url} alt="" className="h-11 w-11 rounded-full object-cover object-[50%_20%] ring-2 ring-white" />
            ) : (
              <span className="grid h-11 w-11 place-items-center rounded-full bg-gradient-to-br from-[#4E9A5B] to-forest font-semibold text-white ring-2 ring-white">
                {initials(user.name || 'U')}
              </span>
            )}
            <span className="hidden text-left sm:block">
              <span className="block text-sm font-semibold capitalize text-ink">{user.name}</span>
              <span className="block text-xs text-ink/60">{role}</span>
            </span>
            <DIcon name="chevron" className={`hidden h-4 w-4 text-ink/70 transition-transform sm:block ${open ? 'rotate-180' : ''}`} />
          </button>

          {open && (
            <div role="menu" className="dash-pop absolute right-0 mt-2 w-56 overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-ink/10">
              <div className="border-b border-ink/10 px-4 py-3">
                <p className="truncate text-sm font-semibold capitalize">{user.name}</p>
                <p className="truncate text-xs text-ink/60">{user.email}</p>
              </div>
              <button role="menuitem" className="flex w-full items-center gap-3 px-4 py-2.5 text-sm hover:bg-sage-50" onClick={() => go('/dashboard/profile')}>
                <DIcon name="user" className="h-4 w-4" /> Profile
              </button>
              <button role="menuitem" className="flex w-full items-center gap-3 px-4 py-2.5 text-sm hover:bg-sage-50" onClick={() => go('/dashboard/addresses')}>
                <DIcon name="pin" className="h-4 w-4" /> My addresses
              </button>
              <button role="menuitem" className="flex w-full items-center gap-3 border-t border-ink/10 px-4 py-2.5 text-sm text-red-700 hover:bg-red-50" onClick={onSignOut}>
                <DIcon name="logout" className="h-4 w-4" /> Log out
              </button>
            </div>
          )}
        </div>
      </div>
    </header>
  )
}
