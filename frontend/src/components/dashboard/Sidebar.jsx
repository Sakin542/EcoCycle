import { Link } from 'react-router-dom'
import { useAuth } from '../../auth'
import { useNotifications } from '../../notifications'
import { useBinAlertCount } from '../bins/alertKit'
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
  { label: 'My Waste', icon: 'trash', to: '/dashboard/my-waste' },
  { label: 'Waste Categories', icon: 'recycle', to: '/dashboard/waste-categories' },
  { label: 'Waste Reports', icon: 'jar', to: '/dashboard/waste-reports', permission: 'waste-reports.create' },
  { label: 'Report a Bin', icon: 'bin', to: '/dashboard/bins', permission: 'smart-bins.report' },
  { label: 'My Bin Reports', icon: 'table', to: '/dashboard/bin-reports', permission: 'smart-bins.report' },
  { label: 'Recycling Map', icon: 'pin', to: '/dashboard/recycling-map' },
  { label: 'Recycling Centers', icon: 'recycle', to: '/recycling-centers' },
  { label: 'Submit Recyclables', icon: 'bag', to: '/dashboard/recycling/new', permission: 'recycling.submit' },
  { label: 'My Recycling', icon: 'table', to: '/dashboard/recycling', permission: 'recycling.submit' },
  { label: 'My Recycling Center', icon: 'recycle', to: '/manage/recycling-center', permission: 'recycling-center.manage-own' },
  { label: 'Recycling Counter', icon: 'bag', to: '/manage/recycling-counter', permission: 'incoming-waste.view' },
  { label: 'Cash Payouts', icon: 'wallet', to: '/manage/cash-payouts', permission: 'waste-bank.pay-cash' },
  { label: 'Price Suggestions', icon: 'chart', to: '/manage/price-suggestions', permission: 'material-prices.suggest' },
  { label: 'Waste Bank', icon: 'wallet', to: '/dashboard/waste-bank', permission: 'waste-bank.view-own' },
  { label: 'Material Prices', icon: 'chart', to: '/dashboard/material-prices' },
  { label: 'Marketplace', icon: 'bag', to: '/dashboard/marketplace', permission: 'marketplace.use' },
  { label: 'Rewards', icon: 'trophy', to: '/dashboard/rewards' },
  { label: 'Impact', icon: 'leaf', to: '/dashboard/impact' },
  { label: 'History', icon: 'clock', to: '/dashboard/history' },
  { label: 'Notifications', icon: 'bell', to: '/dashboard/notifications', liveBadge: true },
  { label: 'My Addresses', icon: 'pin', to: '/dashboard/addresses' },
  { label: 'Profile & Settings', icon: 'gear', to: '/dashboard/profile' },
  { label: 'Manage Categories', icon: 'table', to: '/admin/waste-categories', permission: 'waste-categories.manage' },
  { label: 'Review Reports', icon: 'search', to: '/admin/waste-reports', permission: 'waste-reports.manage' },
  { label: 'Verify Reports', icon: 'star', to: '/admin/waste-report-verification', permission: 'waste-reports.verify' },
  { label: 'Cleanup Assignments', icon: 'calendar', to: '/admin/cleanup-assignments', permission: 'cleanups.manage' },
  { label: 'My Cleanups', icon: 'bag', to: '/collector/cleanup-assignments', permission: 'waste-reports.handle' },
  { label: 'My Pickups', icon: 'trash', to: '/collector/pickups', permission: 'pickups.view-assigned' },
  { label: 'My Routes', icon: 'pin', to: '/collector/routes', permission: 'routes.view-assigned' },
  { label: 'My Vehicle', icon: 'truck', to: '/collector/vehicle', permission: 'vehicles.log-usage' },
  { label: 'Bin Levels', icon: 'bin', to: '/collector/smart-bins', permission: 'smart-bins.update-level' },
  { label: 'Bin Inspections', icon: 'search', to: '/collector/bin-inspections', permission: 'smart-bins.update-level' },
  { label: 'My Bin Tasks', icon: 'truck', to: '/collector/bin-tasks', permission: 'smart-bins.update-level' },
  { label: 'Collection Scheduling', icon: 'calendar', to: '/admin/collection-scheduling', permission: 'pickups.manage' },
  { label: 'Collection Records', icon: 'table', to: '/admin/collection-history', permission: 'pickups.manage' },
  { label: 'Pickup Assignments', icon: 'bag', to: '/admin/pickup-assignments', permission: 'pickups.manage' },
  { label: 'Collection Routes', icon: 'pin', to: '/admin/collection-routes', permission: 'routes.manage' },
  { label: 'Smart Bins', icon: 'bin', to: '/admin/smart-bins', permission: 'smart-bins.manage' },
  { label: 'Bin Monitoring', icon: 'star', to: '/admin/bin-monitoring', permission: 'smart-bins.manage' },
  { label: 'Bin Alerts', icon: 'bell', to: '/admin/smart-bin-alerts', permission: 'smart-bins.manage', alertBadge: true },
  { label: 'Bin Tasks', icon: 'table', to: '/admin/bin-collection-tasks', permission: 'smart-bins.manage' },
  { label: 'Collectors', icon: 'user', to: '/admin/collectors', permission: 'pickups.manage' },
  { label: 'Vehicles', icon: 'truck', to: '/admin/vehicles', permission: 'vehicles.view' },
  { label: 'Vehicle Costs', icon: 'table', to: '/admin/vehicles/cost-report', permission: 'vehicles.reports' },
  { label: 'Recycling Centers Admin', icon: 'recycle', to: '/admin/recycling-centers', permission: 'recycling-centers.manage' },
  { label: 'Recycling Admin', icon: 'table', to: '/admin/recycling', permission: 'recycling-centers.manage' },
  { label: 'Material Prices Admin', icon: 'chart', to: '/admin/material-prices', permission: 'material-prices.manage' },
  { label: 'Waste Bank Admin', icon: 'wallet', to: '/admin/waste-bank', permission: 'waste-bank.manage' },
  { label: 'Verifications', icon: 'star', to: '/admin/marketplace', permission: 'organizations.verify' },
  { label: 'Moderation', icon: 'search', to: '/admin/moderation', permission: 'marketplace.moderate' },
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
  // STEP 16: unresolved smart bin alerts, live (staff only).
  const alerts = useBinAlertCount()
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
          {items.map(({ label, icon, target, to, liveBadge, alertBadge }, i) => {
            const count = liveBadge ? unread : alertBadge ? alerts ?? 0 : 0
            const badge = count > 0 ? (count > 99 ? '99+' : count) : null
            const isActive = active === label
            // Every item is one line, so all items are the same height (long labels fit; anything longer ends in …).
            const className = `dash-rise group flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm transition ${
              isActive ? 'bg-[#3E7A4A] font-semibold shadow-inner' : 'text-white/90 hover:bg-white/10'
            }`
            const content = (
              <>
                <DIcon name={icon} className="h-5 w-5 shrink-0 transition-transform group-hover:scale-110" />
                <span className="min-w-0 flex-1 truncate whitespace-nowrap" title={label}>{label}</span>
                {badge && (
                  <span className={`grid h-5 min-w-5 place-items-center rounded-full px-1.5 text-[11px] font-bold ${alertBadge ? 'bg-red-600' : 'bg-[#E9A23B]'}`} aria-label={alertBadge ? `${badge} open bin alerts` : undefined}>
                    {badge}
                  </span>
                )}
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
        <div className="relative min-h-[220px] flex-1">
          <SidebarPlants className="absolute -left-2 bottom-0 h-[220px] w-[240px]" />
        </div>
      </aside>
    </>
  )
}

// Ink outline used by the corner doodles (same style as the site's sketch background).
const ink = { stroke: '#1C2A20', strokeWidth: 1.8, strokeLinejoin: 'round', strokeLinecap: 'round' }

/**
 * The "Small Steps, Big Impact" corner of the dashboard: the motto with a few hand-drawn
 * doodles around it (sun, recycling badge, potted sprout, watering can, drifting leaves),
 * in the empty bottom-right corner of the content. It sits behind the page content,
 * ignores the pointer, is hidden from screen readers and only shows on wide screens.
 */
export function DashboardMotto() {
  return (
    <div aria-hidden="true" className="pointer-events-none fixed bottom-4 right-6 -z-[5] hidden h-[380px] w-[300px] select-none lg:block">
      {/* sun */}
      <svg viewBox="0 0 64 64" className="dash-bob absolute right-6 top-0 h-14 w-14">
        <circle cx="32" cy="32" r="11" fill="#F4C95D" {...ink} />
        {[0, 45, 90, 135, 180, 225, 270, 315].map((a) => (
          <path key={a} d="M32 13v-7" {...ink} transform={`rotate(${a} 32 32)`} />
        ))}
      </svg>

      {/* recycling badge */}
      <svg viewBox="0 0 64 64" className="dash-sway absolute left-6 top-10 h-16 w-16" style={{ animationDelay: '-1.5s' }}>
        <circle cx="32" cy="32" r="26" fill="#E3EED8" {...ink} />
        <g fill="none" stroke="#2F6B2A" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round">
          <path d="M24 22l6-9 6 9M30 13l-8 14" />
          <path d="M44 34l-1 11-11 0M43 45l-9-15" />
          <path d="M20 44l-5-10 6-9M15 34h17" />
        </g>
      </svg>

      {/* drifting leaves */}
      <svg viewBox="0 0 48 48" className="dash-sway absolute right-2 top-28 h-8 w-8" style={{ animationDelay: '-3s' }}>
        <path d="M8 42C4 20 18 6 42 4c2 24-12 38-34 38z" fill="#8FB07A" {...ink} />
        <path d="M8 42L30 18" {...ink} fill="none" />
      </svg>
      <svg viewBox="0 0 48 48" className="dash-sway absolute left-1 top-[170px] h-6 w-6" style={{ animationDelay: '-0.7s' }}>
        <path d="M8 42C4 20 18 6 42 4c2 24-12 38-34 38z" fill="#5C8A4E" {...ink} />
      </svg>

      {/* motto */}
      <p className="absolute left-16 top-[118px] rotate-[-6deg] font-hand text-[34px] leading-[1.05] text-forest/80">
        Small
        <br />
        <span className="ml-1">Steps</span>
        <br />
        <span className="ml-5">Big</span>
        <br />
        <span className="ml-5">Impact</span> <span className="dash-heart inline-block text-2xl text-[#C2523F]">♡</span>
      </p>
      <p className="absolute left-[72px] top-[278px] rotate-[-4deg] font-hand text-[15px] tracking-wide text-ink/55">Reduce · Reuse · Recycle</p>

      {/* potted sprout */}
      <svg viewBox="0 0 80 90" className="absolute bottom-0 left-2 h-[84px] w-[74px]">
        <g className="dash-sway" style={{ transformOrigin: '40px 58px' }}>
          <path d="M40 58V30" {...ink} fill="none" />
          <path d="M40 40c-14 2-22-6-22-16 12 0 20 6 22 16z" fill="#8FB07A" {...ink} />
          <path d="M40 32c12-2 20-10 20-20-12 0-20 8-20 20z" fill="#5C8A4E" {...ink} />
          <path d="M40 48c8 0 14-5 15-12-8 0-14 5-15 12z" fill="#8FB07A" {...ink} />
        </g>
        <path d="M22 58h36l-5 28H27z" fill="#C9774D" {...ink} />
        <path d="M20 58h40v6H20z" fill="#D98A5F" {...ink} />
      </svg>

      {/* watering can */}
      <svg viewBox="0 0 96 64" className="dash-bob absolute bottom-3 right-4 h-[52px] w-[78px]" style={{ animationDelay: '-2s' }}>
        <path d="M30 22h34v30a6 6 0 01-6 6H36a6 6 0 01-6-6z" fill="#7FB3C9" {...ink} />
        <path d="M64 30l20-14 4 4-20 18" fill="#7FB3C9" {...ink} />
        <path d="M38 22c0-10 18-10 18 0" fill="none" {...ink} />
        <path d="M30 30c-10 0-14 8-10 16" fill="none" {...ink} />
        <g stroke="#7FB3C9" strokeWidth="2" strokeLinecap="round">
          <path d="M90 26l4 4M88 32l3 5M86 38l2 5" />
        </g>
      </svg>
    </div>
  )
}
