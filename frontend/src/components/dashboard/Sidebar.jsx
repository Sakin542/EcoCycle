import { Link } from 'react-router-dom'
import { useAuth } from '../../auth'
import { useNotifications } from '../../notifications'
import { hasPermission } from '../waste/catalogue'
import { Logo } from '../icons'
import DIcon from './DashIcons'
import { SidebarPlants } from './DashArt'

// Items with `target` scroll to a panel on the dashboard; items with `to` open their own page.
// Items with `permission` only show for users who have it (the API checks again).
export const navItems = [
  { label: 'Dashboard', icon: 'home', target: 'top' },
  { label: 'Schedule Pickup', icon: 'calendar', to: '/dashboard/request-collection', permission: 'pickups.create' },
  { label: 'Recurring Pickups', icon: 'clock', to: '/dashboard/recurring-pickups', permission: 'pickups.create' },
  { label: 'Collection History', icon: 'table', to: '/dashboard/collection-history', permission: 'collections.view-own' },
  { label: 'Missed Pickups', icon: 'bell', to: '/dashboard/missed-pickups', permission: 'pickups.create' },
  { label: 'My Waste', icon: 'trash', target: 'waste' },
  { label: 'Waste Categories', icon: 'recycle', to: '/dashboard/waste-categories' },
  { label: 'Waste Reports', icon: 'jar', to: '/dashboard/waste-reports', permission: 'waste-reports.create' },
  { label: 'Recycling Map', icon: 'pin', target: 'map' },
  { label: 'Rewards', icon: 'trophy', target: 'rewards' },
  { label: 'Impact', icon: 'leaf', target: 'impact' },
  { label: 'History', icon: 'clock', target: 'history' },
  { label: 'Notifications', icon: 'bell', to: '/dashboard/notifications', liveBadge: true },
  { label: 'My Addresses', icon: 'pin', to: '/dashboard/addresses' },
  { label: 'Profile & Settings', icon: 'gear', to: '/dashboard/profile' },
  { label: 'Manage Categories', icon: 'table', to: '/admin/waste-categories', permission: 'waste-categories.manage' },
  { label: 'Review Reports', icon: 'search', to: '/admin/waste-reports', permission: 'waste-reports.manage' },
  { label: 'Verify Reports', icon: 'star', to: '/admin/waste-report-verification', permission: 'waste-reports.verify' },
  { label: 'Cleanup Assignments', icon: 'calendar', to: '/admin/cleanup-assignments', permission: 'cleanups.manage' },
  { label: 'My Cleanups', icon: 'bag', to: '/collector/cleanup-assignments', permission: 'waste-reports.handle' },
  { label: 'My Pickups', icon: 'trash', to: '/collector/pickups', permission: 'pickups.view-assigned' },
  { label: 'Collection Scheduling', icon: 'calendar', to: '/admin/collection-scheduling', permission: 'pickups.manage' },
  { label: 'Collection Records', icon: 'table', to: '/admin/collection-history', permission: 'pickups.manage' },
  { label: 'Pickup Assignments', icon: 'bag', to: '/admin/pickup-assignments', permission: 'pickups.manage' },
  { label: 'Collectors', icon: 'user', to: '/admin/collectors', permission: 'pickups.manage' },
]

// The website's own logo, on a cream card so its dark leaf stays visible against the green sidebar.
function Brand() {
  return (
    <div>
      <Link to="/" className="logo-link inline-flex rounded-2xl bg-cream px-4 py-2.5 shadow-md ring-1 ring-white/20 transition hover:shadow-lg" aria-label="EcoCycle home">
        <Logo size="text-[26px]" />
      </Link>
      <p className="mt-2 pl-1 text-[11px] tracking-wide text-white/80">Reduce • Recycle • Restore</p>
    </div>
  )
}

export default function Sidebar({ open, onClose, active, onNavigate }) {
  const { user } = useAuth()
  const { unread } = useNotifications()
  const items = navItems.filter((item) => !item.permission || hasPermission(user, item.permission))

  return (
    <>
      {/* mobile backdrop */}
      <div
        className={`fixed inset-0 z-40 bg-ink/40 backdrop-blur-sm transition-opacity lg:hidden ${open ? 'opacity-100' : 'pointer-events-none opacity-0'}`}
        onClick={onClose}
        aria-hidden="true"
      />
      <aside
        className={`fixed inset-y-0 left-0 z-50 flex w-[255px] flex-col overflow-y-auto overflow-x-hidden bg-forest-800 text-white transition-transform duration-300 lg:translate-x-0 ${
          open ? 'translate-x-0' : '-translate-x-full'
        }`}
        aria-label="Dashboard navigation"
      >
        <div className="flex items-start justify-between pt-6 pl-4 pr-3">
          <Brand />
          <button className="rounded-lg p-1.5 text-white/80 hover:bg-white/10 lg:hidden" onClick={onClose} aria-label="Close menu">
            <DIcon name="close" />
          </button>
        </div>

        <nav className="mt-8 shrink-0 space-y-1 px-4">
          {items.map(({ label, icon, target, to, liveBadge }, i) => {
            const badge = liveBadge && unread > 0 ? (unread > 99 ? '99+' : unread) : null
            const isActive = active === label
            const className = `dash-rise group flex w-full items-center gap-4 rounded-xl px-4 py-3 text-left text-sm transition ${
              isActive ? 'bg-[#3E7A4A] font-semibold shadow-inner' : 'text-white/90 hover:bg-white/10'
            }`
            const content = (
              <>
                <DIcon name={icon} className="h-5 w-5 shrink-0 transition-transform group-hover:scale-110" />
                <span className="flex-1">{label}</span>
                {badge && <span className="grid h-5 min-w-5 place-items-center rounded-full bg-[#E9A23B] px-1.5 text-[11px] font-bold">{badge}</span>}
              </>
            )
            return to ? (
              <Link key={label} to={to} onClick={onClose} className={className} style={{ animationDelay: `${0.05 * i}s` }} aria-current={isActive ? 'page' : undefined}>
                {content}
              </Link>
            ) : (
              <button
                key={label}
                onClick={() => onNavigate(label, target)}
                className={className}
                style={{ animationDelay: `${0.05 * i}s` }}
                aria-current={isActive ? 'page' : undefined}
              >
                {content}
              </button>
            )
          })}
        </nav>

        {/* decoration fills whatever height is left; the sidebar scrolls on very short screens */}
        <div className="relative min-h-[280px] flex-1">
          <p className="absolute bottom-[150px] left-14 rotate-[-6deg] font-hand text-[32px] leading-[1.05] text-white">
            Small
            <br />
            <span className="ml-1">Steps</span>
            <br />
            <span className="ml-5">Big</span>
            <br />
            <span className="ml-5">Impact</span>{' '}
            <span className="dash-heart inline-block text-2xl">♡</span>
          </p>
          <SidebarPlants className="absolute -left-2 bottom-0 h-[220px] w-[240px]" />
        </div>
      </aside>
    </>
  )
}
