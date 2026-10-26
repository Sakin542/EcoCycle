import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { forgotPassword } from '../api'
import AuthLayout, { Field, FormError, SubmitButton, inputClass } from '../components/AuthLayout'

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const RESEND_AFTER = 30 // seconds

export default function ForgotPassword() {
  const [email, setEmail] = useState('')
  const [error, setError] = useState('')
  const [formError, setFormError] = useState('')
  const [loading, setLoading] = useState(false)
  const [sentTo, setSentTo] = useState('')
  const [cooldown, setCooldown] = useState(0)

  useEffect(() => {
    if (cooldown <= 0) return
    const t = setTimeout(() => setCooldown((c) => c - 1), 1000)
    return () => clearTimeout(t)
  }, [cooldown])

  const send = async (address) => {
    setFormError('')
    setLoading(true)
    try {
      await forgotPassword(address)
      setSentTo(address)
      setCooldown(RESEND_AFTER)
    } catch (err) {
      setFormError(err.message)
      if (err.fields?.email) setError(err.fields.email)
    } finally {
      setLoading(false)
    }
  }

  const onSubmit = (e) => {
    e.preventDefault()
    const value = email.trim()
    if (!value) return setError('Please enter your email address.')
    if (!EMAIL_RE.test(value)) return setError('That doesn’t look like a valid email address.')
    send(value)
  }

  if (sentTo) {
    return (
      <AuthLayout eyebrow="Check your inbox" title="Reset link sent" subtitle="Follow the link in the email to choose a new password.">
        <div className="dash-pop rounded-xl bg-sage-100 p-5 text-center ring-1 ring-forest/10" role="status">
          <span className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-leaf text-white">
            <svg viewBox="0 0 24 24" className="h-7 w-7" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M3 6h18v12H3zM3 7l9 6 9-6" />
            </svg>
          </span>
          <p className="mt-4 text-sm leading-relaxed text-ink/75">
            If an EcoCycle account exists for <strong className="break-all text-forest">{sentTo}</strong>, you’ll receive a password reset link
            shortly. It may take a few minutes, so check your spam folder too.
          </p>
        </div>

        {formError && (
          <div className="mt-4">
            <FormError message={formError} />
          </div>
        )}

        <div className="mt-5 space-y-3">
          <button
            type="button"
            onClick={() => send(sentTo)}
            disabled={cooldown > 0 || loading}
            className="btn-outline w-full py-3 text-sm disabled:pointer-events-none disabled:opacity-50"
          >
            {loading ? 'Sending…' : cooldown > 0 ? `Resend email in ${cooldown}s` : 'Resend email'}
          </button>
          <button
            type="button"
            onClick={() => {
              setSentTo('')
              setCooldown(0)
            }}
            className="w-full text-center text-sm font-semibold text-forest hover:underline"
          >
            Use a different email
          </button>
        </div>

        <p className="mt-6 text-center text-sm text-ink/70">
          Remembered it?{' '}
          <Link to="/login" className="font-semibold text-forest hover:underline">
            Back to log in
          </Link>
        </p>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout eyebrow="Account help" title="Forgot your password?" subtitle="Enter the email you signed up with and we’ll send you a reset link.">
      <form onSubmit={onSubmit} noValidate className="space-y-4">
        <FormError message={formError} />
        <Field label="Email address" id="email" error={error}>
          <input
            id="email"
            type="email"
            autoComplete="email"
            autoFocus
            placeholder="you@example.com"
            value={email}
            onChange={(e) => {
              setEmail(e.target.value)
              setError('')
            }}
            aria-invalid={!!error}
            aria-describedby={error ? 'email-error' : undefined}
            className={inputClass(error)}
          />
        </Field>
        <SubmitButton loading={loading}>{loading ? 'Sending link…' : 'Send reset link'}</SubmitButton>
        <p className="text-center text-sm text-ink/70">
          <Link to="/login" className="inline-flex items-center gap-1.5 font-semibold text-forest hover:underline">
            <svg viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M20 12H4M10 6l-6 6 6 6" />
            </svg>
            Back to log in
          </Link>
        </p>
      </form>
    </AuthLayout>
  )
}
