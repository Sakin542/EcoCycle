import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useNotifications } from '../../notifications'
import DIcon from './DashIcons'

/** "just now", "5 min ago", "3 h ago", or a date. */
export function timeAgo(iso) {
  if (!iso) return ''
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000)
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)} min ago`
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`
  return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
}

const STATUS = {
  connected: ['bg-[#3FA34D]', 'Live'],
  connecting: ['bg-[#E9A23B]', 'Connecting…'],
  unavailable: ['bg-ink/30', 'Offline: checking every minute'],
  off: ['bg-ink/30', 'Live updates are off'],
}

/** One notification row, shared by the bell and the notifications page. */
export function NotificationRow({ n, onOpen }) {
  return (
    <button type="button" onClick={() => onOpen(n)} className={`flex w-full gap-3 px-4 py-3 text-left transition hover:bg-sage-50 ${n.read_at ? '' : 'bg-[#F3F8EE]'}`}>
      <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${n.read_at ? 'bg-transparent' : 'bg-forest'}`} aria-hidden="true" />
      <span className="min-w-0 flex-1">
        <span className={`block text-sm ${n.read_at ? 'text-ink/80' : 'font-semibold text-ink'}`}>{n.title}</span>
        <span className="mt-0.5 line-clamp-2 block text-xs text-ink/60">{n.message}</span>
        <span className="mt-1 block text-[11px] text-ink/45">
          {timeAgo(n.created_at)}
          {!n.read_at && <span className="sr-only"> · unread</span>}
        </span>
      </span>
    </button>
  )
}

export default function NotificationBell() {
  const { items, unread, status, markRead, markAllRead } = useNotifications()
  const [open, setOpen] = useState(false)
  const ref = useRef(null)
  const navigate = useNavigate()
  const [dot, statusText] = STATUS[status] ?? STATUS.off

  useEffect(() => {
    if (!open) return undefined
    const onDown = (e) => !ref.current?.contains(e.target) && setOpen(false)
    const onKey = (e) => e.key === 'Escape' && setOpen(false)
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open])

  const openOne = (n) => {
    markRead(n.id)
    setOpen(false)
    if (n.data?.path) navigate(n.data.path)
  }

  return (
    <div className="relative" ref={ref}>
      <button
        type="button"
        onClick={() => setOpen((o) => !o)}
        className="relative rounded-full p-2 text-ink/80 transition hover:bg-sage-100 hover:text-forest"
        aria-label={`Notifications, ${unread} unread`}
        aria-expanded={open}
        aria-haspopup="dialog"
      >
        <DIcon name="bell" className="dash-ring h-6 w-6" />
        {unread > 0 && (
          <span className="absolute right-0.5 top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-[#E5484D] px-1 text-[10px] font-bold text-white ring-2 ring-cream">
            {unread > 99 ? '99+' : unread}
          </span>
        )}
      </button>

      {open && (
        <div role="dialog" aria-label="Notifications" className="dash-pop fixed inset-x-3 top-[76px] z-40 overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-ink/10 sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-[380px]">
          <div className="flex items-center justify-between border-b border-ink/10 px-4 py-3">
            <div>
              <p className="text-sm font-semibold text-ink">Notifications</p>
              <p className="flex items-center gap-1.5 text-[11px] text-ink/55">
                <span className={`h-1.5 w-1.5 rounded-full ${dot}`} aria-hidden="true" />
                {statusText}
              </p>
            </div>
            {unread > 0 && (
              <button type="button" onClick={markAllRead} className="text-xs font-semibold text-forest hover:underline">
                Mark all read
              </button>
            )}
          </div>
          <div className="max-h-[min(60vh,calc(100dvh-180px))] divide-y divide-ink/[0.06] overflow-y-auto">
            {items.length === 0 ? (
              <p className="px-4 py-8 text-center text-sm text-ink/55">You have no notifications yet.</p>
            ) : (
              items.map((n) => <NotificationRow key={n.id} n={n} onOpen={openOne} />)
            )}
          </div>
          <button type="button" onClick={() => (setOpen(false), navigate('/dashboard/notifications'))} className="block w-full border-t border-ink/10 px-4 py-2.5 text-center text-xs font-semibold text-forest hover:bg-sage-50">
            See all notifications
          </button>
        </div>
      )}
    </div>
  )
}
