import { createContext, useContext, useState } from 'react'
import { Navigate, useLocation } from 'react-router-dom'

// Signed-in user, remembered in localStorage so a refresh keeps you on the dashboard.
// When the Laravel API is connected, store its Sanctum token here alongside the user.
const KEY = 'ecocycle-user'
const AuthContext = createContext(null)

function readUser() {
  try {
    return JSON.parse(localStorage.getItem(KEY)) || null
  } catch {
    return null
  }
}

export function AuthProvider({ children }) {
  const [user, setUser] = useState(readUser)

  const signIn = (u) => {
    setUser(u)
    try {
      localStorage.setItem(KEY, JSON.stringify(u))
    } catch {
      /* storage blocked: stay signed in for this tab only */
    }
  }

  const signOut = () => {
    setUser(null)
    try {
      localStorage.removeItem(KEY)
    } catch {
      /* nothing stored */
    }
  }

  return <AuthContext.Provider value={{ user, signIn, signOut }}>{children}</AuthContext.Provider>
}

export const useAuth = () => useContext(AuthContext)

// Sends signed-out visitors to /login, remembering where they were going.
export function RequireAuth({ children }) {
  const { user } = useAuth()
  const location = useLocation()
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname }} />
  return children
}
