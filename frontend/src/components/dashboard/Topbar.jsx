import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Logo } from '../icons'
import DIcon from './DashIcons'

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
      <button className="rounded-lg p-2 text-forest hover:bg-sage-100 lg:hidden" onClick={onMenu} aria-label="Open menu">
        <DIcon name="menu" className="h-6 w-6" />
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
        <button className="relative rounded-full p-2 text-ink/80 transition hover:bg-sage-100 hover:text-forest" aria-label="Notifications, 3 unread">
          <DIcon name="bell" className="dash-ring h-6 w-6" />
          <span className="absolute right-1 top-1 grid h-4 w-4 place-items-center rounded-full bg-[#E5484D] text-[10px] font-bold text-white ring-2 ring-cream">3</span>
        </button>

        <div className="relative" ref={menuRef}>
          <button
            onClick={() => setOpen((o) => !o)}
            className="flex items-center gap-3 rounded-full py-1 pl-1 pr-2 transition hover:bg-sage-100"
            aria-expanded={open}
            aria-haspopup="menu"
          >
            {user.profile_image_url ? (
              <img src={user.profile_image_url} alt="" className="h-11 w-11 rounded-full object-cover ring-2 ring-white" />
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
