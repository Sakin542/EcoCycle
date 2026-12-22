// Client for the EcoCycle Laravel API (docs: backend/docs/API.md).
//
// Auth model: Sanctum Bearer tokens. The token lives in memory and in
// sessionStorage (see auth.jsx), so it is gone when the tab closes and is
// never kept in long-lived localStorage. Every API response is an envelope
// { success, message, data, meta }; these helpers return `data`.
//
// Without VITE_API_URL, requests are simulated (demo mode) so the UI works
// before the backend is running.
const API_URL = import.meta.env.VITE_API_URL?.replace(/\/+$/, '')

export const isDemoMode = !API_URL

let accessToken = null
let onUnauthorized = () => {}

export const setAccessToken = (token) => {
  accessToken = token || null
}

// auth.jsx registers a handler that signs the user out when the API says 401.
export const setUnauthorizedHandler = (fn) => {
  onUnauthorized = fn
}

async function request(method, path, body) {
  let res
  try {
    res = await fetch(`${API_URL}${path}`, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body !== undefined && { 'Content-Type': 'application/json' }),
        ...(accessToken && { Authorization: `Bearer ${accessToken}` }),
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch {
    throw new Error("We couldn't reach the EcoCycle server. Please check your connection and try again.")
  }

  const payload = await res.json().catch(() => ({}))

  if (!res.ok) {
    if (res.status === 401 && accessToken) onUnauthorized()
    // Validation errors arrive as { message, errors: { field: [msg] } }
    const err = new Error(
      res.status === 429 ? 'Too many attempts. Please wait a minute and try again.' : payload.message || 'Something went wrong. Please try again.'
    )
    err.status = res.status
    err.fields = Object.fromEntries(Object.entries(payload.errors || {}).map(([k, v]) => [k, v[0]]))
    throw err
  }

  return payload.data ?? null
}

const demo = (result) => new Promise((resolve) => setTimeout(() => resolve(result), 900))
const demoUser = ({ name, email, phone }) => ({
  name: name || email.split('@')[0],
  email,
  phone: phone || null,
  role: 'resident',
  email_verified: false,
})

// --- Sign up / sign in -----------------------------------------------------

/** Resolves to { user, token, token_type, expires_at }. */
export const register = ({ name, email, phone, password }) =>
  isDemoMode
    ? demo({ user: demoUser({ name, email, phone }), token: null })
    : request('POST', '/auth/register', { name, email, phone, password, password_confirmation: password })

/** `remember` asks for a 7-day token instead of 24 hours. */
export const login = (email, password, remember) =>
  isDemoMode ? demo({ user: demoUser({ email }), token: null }) : request('POST', '/auth/login', { email, password, remember })

export const logout = () => (isDemoMode ? demo(null) : request('POST', '/auth/logout'))

export const fetchCurrentUser = () => (isDemoMode ? demo(null) : request('GET', '/auth/user'))

// --- Email verification ----------------------------------------------------

/** Re-sends the verification email to the signed-in user. */
export const resendVerification = () =>
  isDemoMode ? demo({ email_verified: false }) : request('POST', '/auth/email/verification-notification')

/** `params` are the query values from the emailed /verify-email link. */
export const verifyEmail = ({ id, hash, expires, signature }) => {
  if (isDemoMode) return demo({ email_verified: true })
  const query = new URLSearchParams({ expires, signature })
  return request('GET', `/auth/email/verify/${encodeURIComponent(id)}/${encodeURIComponent(hash)}?${query}`)
}

// --- Passwords -------------------------------------------------------------

// Laravel's password broker emails a reset link; the response never reveals whether the account exists.
export const forgotPassword = (email) => (isDemoMode ? demo(null) : request('POST', '/auth/forgot-password', { email }))

export const resetPassword = ({ token, email, password }) =>
  isDemoMode
    ? demo(null)
    : request('POST', '/auth/reset-password', { token, email, password, password_confirmation: password })
