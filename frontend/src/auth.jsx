import { createContext, useCallback, useContext, useEffect, useState } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { logout as apiLogout, setAccessToken, setUnauthorizedHandler } from './api'

// The signed-in user and their Sanctum token, kept in sessionStorage: a page
// refresh keeps you signed in, closing the tab signs you out. The token is
// deliberately not put in localStorage, where it would live indefinitely and
// be readable by any script on the origin.
const KEY = 'ecocycle-session'
const AuthContext = createContext(null)

function readSession() {
  try {
    const session = JSON.parse(sessionStorage.getItem(KEY))
    if (session?.user) return session
  } catch {
    /* storage blocked or corrupt */
  }
  return { user: null, token: null }
}

function writeSession(session) {
  try {
    if (session.user) sessionStorage.setItem(KEY, JSON.stringify(session))
    else sessionStorage.removeItem(KEY)
  } catch {
    /* storage blocked: stay signed in for this page only */
  }
}

export function AuthProvider({ children }) {
  const [session, setSession] = useState(() => {
    const s = readSession()
    setAccessToken(s.token)
    return s
  })

  const update = useCallback((next) => {
    setAccessToken(next.token)
    writeSession(next)
    setSession(next)
  }, [])

  const signIn = useCallback((user, token = null) => update({ user, token }), [update])

  // Merge fresh fields (e.g. email_verified) into the stored user.
  const updateUser = useCallback((fields) => {
    setSession((s) => {
      if (!s.user) return s
      const next = { ...s, user: { ...s.user, ...fields } }
      writeSession(next)
      return next
    })
  }, [])

  // Revokes the token on the server, then forgets it locally either way.
  const signOut = useCallback(async () => {
    if (session.token) await apiLogout().catch(() => {})
    update({ user: null, token: null })
  }, [session.token, update])

  // An expired or revoked token ends the session.
  useEffect(() => {
    setUnauthorizedHandler(() => update({ user: null, token: null }))
  }, [update])

  return (
    <AuthContext.Provider value={{ user: session.user, token: session.token, signIn, signOut, updateUser }}>
      {children}
    </AuthContext.Provider>
  )
}

export const useAuth = () => useContext(AuthContext)

// Sends signed-out visitors to /login, remembering where they were going.
export function RequireAuth({ children }) {
  const { user } = useAuth()
  const location = useLocation()
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname }} />
  return children
}
