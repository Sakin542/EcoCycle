import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { isDemoMode, listNotifications } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { NotificationRow } from '../components/dashboard/NotificationBell'
import { useNotifications } from '../notifications'
import { Pager } from './WasteCategories'

/** /dashboard/notifications: every notification, newest first. New ones appear live. */
export default function Notifications() {
  const { items: live, unread, markRead, markAllRead } = useNotifications()
  const navigate = useNavigate()
  const [onlyUnread, setOnlyUnread] = useState(false)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  // Reload when a new notification arrives over the WebSocket, or something is read elsewhere.
  const newest = live[0]?.id
  useEffect(() => {
    if (isDemoMode) return undefined
    let current = true
    listNotifications({ page, per_page: 20, unread: onlyUnread ? 1 : undefined })
      .then((r) => current && (setResult(r), setError('')))
      .catch((e) => current && setError(e.message))
    return () => {
      current = false
    }
  }, [page, onlyUnread, newest, unread])
  useEffect(() => setPage(1), [onlyUnread])

  const open = (n) => {
    markRead(n.id)
    if (n.data?.path) navigate(n.data.path)
  }
  const rows = result?.data

  return (
    <DashboardShell active="Notifications">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Notifications</h1>
          <p className="mt-1 text-sm text-ink/70">Updates on your reports, pickups and work. New ones appear here as they happen.</p>
        </div>
        <div className="flex items-center gap-3">
          <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
            <input type="checkbox" checked={onlyUnread} onChange={(e) => setOnlyUnread(e.target.checked)} />
            Unread only
          </label>
          {unread > 0 && (
            <button type="button" onClick={markAllRead} className="btn-outline px-4 py-2 text-xs">
              Mark all read ({unread})
            </button>
          )}
        </div>
      </div>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Notifications need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !rows ? (
        <div className={`${panel} h-[300px] animate-pulse`} />
      ) : rows.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{onlyUnread ? 'Nothing unread.' : 'You have no notifications yet.'}</p>
      ) : (
        <>
          <div className={`${panel} divide-y divide-ink/[0.06] overflow-hidden`}>
            {rows.map((n) => (
              <NotificationRow key={n.id} n={n} onOpen={open} />
            ))}
          </div>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}
