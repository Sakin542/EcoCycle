import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { resetPassword } from '../api'
import { useAuth } from '../auth'
import AuthLayout, { Field, FormError, PasswordInput, SubmitButton } from '../components/AuthLayout'

// Opened from the password-reset email: /reset-password?token=...&email=...
export default function ResetPassword() {
  const [params] = useSearchParams()
  const token = params.get('token') || ''
  const email = params.get('email') || ''
  const navigate = useNavigate()
  const { user, signOut } = useAuth()

  const [form, setForm] = useState({ password: '', confirm: '' })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [loading, setLoading] = useState(false)
  const [done, setDone] = useState(false)

  const set = (key) => (e) => {
    setForm((f) => ({ ...f, [key]: e.target.value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
  }

  if (!token || !email) {
    return (
      <AuthLayout eyebrow="Account help" title="This link is incomplete" subtitle="Open the link from your reset email again, or request a new one.">
        <Link to="/forgot-password" className="btn-primary block w-full py-3 text-center text-sm">
          Request a new reset link
        </Link>
      </AuthLayout>
    )
  }

  if (done) {
    return (
      <AuthLayout eyebrow="All set" title="Password updated" subtitle="You can now log in with your new password. Other devices have been signed out.">
        <button type="button" onClick={() => navigate('/login')} className="btn-primary w-full py-3 text-sm">
          Go to log in
        </button>
      </AuthLayout>
    )
  }

  const onSubmit = async (e) => {
    e.preventDefault()
    setFormError('')
    const er = {}
    if (form.password.length < 8) er.password = 'Use at least 8 characters.'
    if (form.confirm !== form.password) er.confirm = 'Passwords don’t match.'
    setErrors(er)
    if (Object.keys(er).length) return

    setLoading(true)
    try {
      await resetPassword({ token, email, password: form.password })
      // The API revoked every token, including this tab's: forget it locally too.
      if (user) await signOut()
      setDone(true)
    } catch (err) {
      setFormError(err.message)
      // An invalid or expired token is reported on the email field.
      if (err.fields?.email) setFormError(err.fields.email)
      if (err.fields?.password) setErrors({ password: err.fields.password })
    } finally {
      setLoading(false)
    }
  }

  return (
    <AuthLayout eyebrow="Account help" title="Choose a new password" subtitle={`Resetting the password for ${email}.`}>
      <form onSubmit={onSubmit} noValidate className="space-y-4">
        <FormError message={formError} />
        <Field label="New password" id="password" error={errors.password} hint="At least 8 characters, with upper- and lowercase letters and a number.">
          <PasswordInput id="password" value={form.password} onChange={set('password')} error={errors.password} autoComplete="new-password" />
        </Field>
        <Field label="Confirm new password" id="confirm" error={errors.confirm}>
          <PasswordInput id="confirm" value={form.confirm} onChange={set('confirm')} error={errors.confirm} autoComplete="new-password" />
        </Field>
        <SubmitButton loading={loading}>{loading ? 'Saving…' : 'Reset password'}</SubmitButton>
        <p className="text-center text-sm text-ink/70">
          Link expired?{' '}
          <Link to="/forgot-password" className="font-semibold text-forest hover:underline">
            Request a new one
          </Link>
        </p>
      </form>
    </AuthLayout>
  )
}
