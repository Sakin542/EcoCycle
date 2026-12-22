import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { resendVerification, verifyEmail } from '../api'
import { useAuth } from '../auth'
import AuthLayout, { FormError } from '../components/AuthLayout'

// Opened from the verification email: /verify-email?id=&hash=&expires=&signature=
// The signed values are passed straight to the API, which checks them.
export default function VerifyEmail() {
  const [params] = useSearchParams()
  const { user, updateUser } = useAuth()
  const [state, setState] = useState('verifying') // verifying | verified | failed
  const [message, setMessage] = useState('')
  const [resent, setResent] = useState('')
  const started = useRef(false)

  useEffect(() => {
    if (started.current) return // StrictMode runs effects twice in development
    started.current = true

    const values = Object.fromEntries(['id', 'hash', 'expires', 'signature'].map((k) => [k, params.get(k)]))
    if (Object.values(values).some((v) => !v)) {
      setState('failed')
      setMessage('This verification link is incomplete. Please open the link from your email again.')
      return
    }

    verifyEmail(values)
      .then(() => {
        setState('verified')
        updateUser({ email_verified: true })
      })
      .catch((err) => {
        setState('failed')
        setMessage(
          err.status === 403 ? 'This verification link is invalid or has expired. Request a new one below.' : err.message
        )
      })
  }, [params, updateUser])

  const resend = async () => {
    setResent('')
    try {
      await resendVerification()
      setResent('A new verification link is on its way. Check your inbox.')
    } catch (err) {
      setResent(err.message)
    }
  }

  if (state === 'verifying') {
    return <AuthLayout eyebrow="One moment" title="Verifying your email…" subtitle="This only takes a second." />
  }

  if (state === 'verified') {
    return (
      <AuthLayout eyebrow="You’re all set" title="Email verified" subtitle="Thanks for confirming your address. Welcome to EcoCycle!">
        <Link to={user ? '/dashboard' : '/login'} className="btn-primary block w-full py-3 text-center text-sm">
          {user ? 'Go to your dashboard' : 'Log in'}
        </Link>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout eyebrow="Email verification" title="We couldn’t verify your email" subtitle="Verification links expire after an hour.">
      <FormError message={message} />
      <div className="mt-5 space-y-3">
        {user ? (
          <button type="button" onClick={resend} className="btn-outline w-full py-3 text-sm">
            Send a new verification link
          </button>
        ) : (
          <Link to="/login" className="btn-primary block w-full py-3 text-center text-sm">
            Log in to request a new link
          </Link>
        )}
        {resent && (
          <p className="text-center text-sm text-ink/75" role="status">
            {resent}
          </p>
        )}
      </div>
    </AuthLayout>
  )
}
