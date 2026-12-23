import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react'
import { isDemoMode, listNotifications, markAllNotificationsRead, markNotificationRead } from './api'
import { useAuth } from './auth'
import { useToast } from './components/ui/Toast'
import { acquireRealtime, realtimeEnabled, releaseRealtime } from './realtime'

// The signed-in user's notifications, kept live over the WebSocket.
//
// - New notifications arrive instantly on `users.{id}` and show a toast.
// - Reading one in another tab or device updates the count here too.
// - If the WebSocket is down, the list is fetched every 60 seconds instead, and
//   once more as soon as the connection comes back, so nothing is missed.
const NotificationsContext = createContext(null)
const LATEST = 10
const FALLBACK_POLL_MS = 60_000

export function NotificationsProvider({ children }) {
  const { user, token } = useAuth()
  const toast = useToast()
  const [items, setItems] = useState([])
  const [unread, setUnread] = useState(0)
  const [status, setStatus] = useState(realtimeEnabled ? 'connecting' : 'off') // connecting | connected | unavailable | off
  const wasConnected = useRef(false)
  const [echo, setEcho] = useState(null) // shared with other live features (the recycling map)
  const active = Boolean(user && token && !isDemoMode)

  const refresh = useCallback(() => {
    if (!active) return
    listNotifications({ per_page: LATEST })
      .then(({ data, meta }) => {
        setItems(data ?? [])
        setUnread(meta?.unread_count ?? 0)
      })
      .catch(() => {})
  }, [active])

  // First load, and forget everything on sign-out.
  useEffect(() => {
    if (active) refresh()
    else {
      setItems([])
      setUnread(0)
    }
  }, [active, refresh])

  // The WebSocket.
  useEffect(() => {
    if (!active || !realtimeEnabled) return undefined
    const echo = acquireRealtime(token)
    setEcho(echo)
    const connection = echo.connector.pusher.connection
    const onState = ({ current }) => {
      if (current === 'connected') {
        setStatus('connected')
        if (wasConnected.current) refresh() // catch up on anything sent while we were away
        wasConnected.current = true
      } else if (['unavailable', 'failed', 'disconnected'].includes(current)) {
        setStatus('unavailable')
      } else {
        setStatus('connecting')
      }
    }
    connection.bind('state_change', onState)
    if (connection.state === 'connected') onState({ current: 'connected' }) // reused connection

    echo
      .private(`users.${user.id}`)
      .listen('.notification.created', ({ notification, unread_count }) => {
        setItems((list) => [notification, ...list.filter((n) => n.id !== notification.id)].slice(0, LATEST))
        setUnread(unread_count)
        toast(notification.title)
      })
      .listen('.notifications.read', ({ ids, unread_count }) => {
        const now = new Date().toISOString()
        setItems((list) => list.map((n) => (!n.read_at && (ids === null || ids.includes(n.id)) ? { ...n, read_at: now } : n)))
        setUnread(unread_count)
      })

    return () => {
      wasConnected.current = false
      setEcho(null)
      connection.unbind('state_change', onState)
      echo.leaveChannel(`private-users.${user.id}`)
      releaseRealtime(echo)
    }
  }, [active, token, user?.id, refresh, toast])

  // Fallback while the WebSocket is not connected.
  useEffect(() => {
    if (!active || status === 'connected') return undefined
    const id = setInterval(refresh, FALLBACK_POLL_MS)
    const onFocus = () => document.visibilityState === 'visible' && refresh()
    document.addEventListener('visibilitychange', onFocus)
    return () => {
      clearInterval(id)
      document.removeEventListener('visibilitychange', onFocus)
    }
  }, [active, status, refresh])

  const markRead = useCallback(async (id) => {
    let changed = false
    setItems((list) =>
      list.map((n) => {
        if (n.id !== id || n.read_at) return n
        changed = true
        return { ...n, read_at: new Date().toISOString() }
      }),
    )
    if (changed) setUnread((u) => Math.max(0, u - 1))
    await markNotificationRead(id).catch(() => {})
  }, [])

  const markAllRead = useCallback(async () => {
    const now = new Date().toISOString()
    setItems((list) => list.map((n) => (n.read_at ? n : { ...n, read_at: now })))
    setUnread(0)
    await markAllNotificationsRead().catch(refresh)
  }, [refresh])

  return <NotificationsContext.Provider value={{ items, unread, status, echo, refresh, markRead, markAllRead }}>{children}</NotificationsContext.Provider>
}

const empty = { items: [], unread: 0, status: 'off', echo: null, refresh: () => {}, markRead: async () => {}, markAllRead: async () => {} }
export const useNotifications = () => useContext(NotificationsContext) ?? empty
