import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { login } from '../api'
import AuthLayout, { Field, FormError, PasswordInput, SubmitButton, inputClass } from '../components/AuthLayout'

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

export default function Login() {
  const [form, setForm] = useState({ email: '', password: '', remember: true })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [loading, setLoading] = useState(false)
  const { signIn } = useAuth()
  const navigate = useNavigate()

  const set = (key) => (e) => {
    const value = e.target.type === 'checkbox' ? e.target.checked : e.target.value
    setForm((f) => ({ ...f, [key]: value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
  }

  const validate = () => {
    const er = {}
    if (!form.email.trim()) er.email = 'Please enter your email address.'
    else if (!EMAIL_RE.test(form.email)) er.email = 'That doesn’t look like a valid email address.'
    if (!form.password) er.password = 'Please enter your password.'
    setErrors(er)
    return Object.keys(er).length === 0
  }

  const onSubmit = async (e) => {
    e.preventDefault()
    setFormError('')
    if (!validate()) return
    setLoading(true)
    try {
      const data = await login(form.email.trim(), form.password, form.remember)
      signIn({ ...data.user, role: data.user.role || form.role || 'citizen' })
      navigate('/dashboard')
    } catch (err) {
      setFormError(err.message)
      if (err.fields) setErrors(err.fields)
    } finally {
      setLoading(false)
    }
  }

  return (
    <AuthLayout eyebrow="Welcome back" title="Log in to EcoCycle" subtitle="Track your pickups, rewards and environmental impact.">
      <form onSubmit={onSubmit} noValidate className="space-y-4">
        <FormError message={formError} />
        <Field label="Email address" id="email" error={errors.email}>
          <input
            id="email"
            type="email"
            autoComplete="email"
            placeholder="you@example.com"
            value={form.email}
            onChange={set('email')}
            aria-invalid={!!errors.email}
            aria-describedby={errors.email ? 'email-error' : undefined}
            className={inputClass(errors.email)}
          />
        </Field>
        <Field
          label="Password"
          id="password"
          error={errors.password}
          aside={
            <Link to="/forgot-password" className="text-xs font-semibold text-forest hover:underline">
              Forgot password?
            </Link>
          }
        >
          <PasswordInput id="password" value={form.password} onChange={set('password')} error={errors.password} autoComplete="current-password" />
        </Field>
        <label className="flex cursor-pointer items-center gap-2.5 text-sm text-ink/75">
          <input type="checkbox" checked={form.remember} onChange={set('remember')} className="h-4 w-4 rounded accent-forest" />
          Keep me signed in
        </label>
        <SubmitButton loading={loading}>{loading ? 'Signing in…' : 'Log in'}</SubmitButton>
        <p className="text-center text-sm text-ink/70">
          New to EcoCycle?{' '}
          <Link to="/register" className="font-semibold text-forest hover:underline">
            Create an account
          </Link>
        </p>
      </form>
    </AuthLayout>
  )
}
