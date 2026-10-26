// Thin client for the Laravel auth endpoints (README: POST /api/v1/auth/login, /register, /forgot-password).
// Without VITE_API_URL set, requests are simulated so the UI can be used before the backend exists.
const API_URL = import.meta.env.VITE_API_URL

export const isDemoMode = !API_URL

async function post(path, body) {
  if (isDemoMode) {
    await new Promise((r) => setTimeout(r, 900))
    return { user: { name: body.name || body.email.split('@')[0], email: body.email } }
  }

  let res
  try {
    res = await fetch(`${API_URL}${path}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    })
  } catch {
    throw new Error("We couldn't reach the EcoCycle server. Please check your connection and try again.")
  }

  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    // Laravel validation errors arrive as { message, errors: { field: [msg] } }
    const err = new Error(data.message || 'Something went wrong. Please try again.')
    err.fields = Object.fromEntries(Object.entries(data.errors || {}).map(([k, v]) => [k, v[0]]))
    throw err
  }
  return data
}

export const login = (email, password, remember) => post('/auth/login', { email, password, remember })

export const register = ({ name, email, role, password }) =>
  post('/auth/register', { name, email, role, password, password_confirmation: password })

// Laravel's password broker emails a reset link; the response never reveals whether the account exists.
export const forgotPassword = (email) => post('/auth/forgot-password', { email })
