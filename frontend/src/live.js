// Live pages over WebSockets (Laravel Reverb). The server sends `record.changed` with only
// { topic, id } when a pickup, waste report, cleanup job or collector changes; pages then fetch
// again through the API, so every permission and privacy rule still applies.
import { useEffect, useRef, useState } from 'react'
import { useAuth } from './auth'
import { useNotifications } from './notifications'

/**
 * A number that goes up (bunched, 400 ms) whenever one of `topics` changes. Put it in the
 * dependencies of the page's fetch. `staff`: listen on the staff channels `live.{topic}`;
 * otherwise only the user's own records arrive, on their users.{id} channel. `id`: only that record.
 */
export function useLiveVersion(topics, { staff = false, id = null } = {}) {
  const { echo } = useNotifications()
  const { user } = useAuth()
  const [version, setVersion] = useState(0)
  const key = topics.join(',')
  const idRef = useRef(id)
  idRef.current = id

  useEffect(() => {
    if (!echo || !user) return undefined
    const wanted = key.split(',')
    let timer
    const handler = (e) => {
      if (!wanted.includes(e.topic)) return
      if (idRef.current != null && String(e.id) !== String(idRef.current)) return
      clearTimeout(timer)
      timer = setTimeout(() => setVersion((v) => v + 1), 400)
    }
    const channels = staff ? wanted.map((t) => echo.private(`live.${t}`)) : [echo.private(`users.${user.id}`)]
    channels.forEach((c) => c.listen('.record.changed', handler))
    return () => {
      clearTimeout(timer)
      channels.forEach((c) => c.stopListening('.record.changed', handler))
    }
  }, [echo, user, staff, key])

  return version
}
