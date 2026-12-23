import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../auth'
import Sidebar, { DashboardMotto } from './Sidebar'
import Topbar from './Topbar'

/**
 * Sidebar + top bar around a dashboard sub-page (profile, addresses, ...).
 * `active` is the sidebar label to highlight. Sidebar items that scroll to a
 * dashboard panel take the user back to the dashboard.
 */
export default function DashboardShell({ active, children }) {
  const { user, signOut } = useAuth()
  const navigate = useNavigate()
  const [menuOpen, setMenuOpen] = useState(false)

  useEffect(() => {
    window.scrollTo(0, 0)
  }, [])

  const onSignOut = async () => {
    await signOut()
    navigate('/')
  }

  return (
    <div className="min-h-screen lg:pl-[255px]">
      <Sidebar open={menuOpen} onClose={() => setMenuOpen(false)} active={active} onNavigate={() => navigate('/dashboard')} />
      <DashboardMotto />
      <div className="min-w-0">
        <Topbar user={user} onMenu={() => setMenuOpen(true)} onSignOut={onSignOut} />
        <main className="mx-auto max-w-[1280px] p-4 sm:p-6">{children}</main>
      </div>
    </div>
  )
}

export const panel = 'rounded-2xl bg-[#FBFAF5] shadow-card ring-1 ring-ink/[0.06]'

/**
 * A column of boxes in a two-column page: on large screens the column fills the row and its
 * last box stretches, so the boxes of both columns end on the same line.
 */
export const fillColumn = 'lg:flex lg:flex-col [&>*:last-child]:grow'
