import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { register } from '../api'
import AuthLayout, { Field, FormError, PasswordInput, SubmitButton, inputClass } from '../components/AuthLayout'

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

const PHONE_RE = /^\+?[0-9]{7,15}$/ // same rule as the API

const roles = [
  { value: 'citizen', label: 'Citizen', body: 'Report waste & recycle' },
  { value: 'collector', label: 'Collector', body: 'Manage pickups & routes' },
  { value: 'recycler', label: 'Recycler', body: 'Process & recover materials' },
  { value: 'organization', label: 'Organization', body: 'Track sustainability goals' },
]

const strengthLabels = ['Too weak', 'Weak', 'Fair', 'Good', 'Strong']
const strengthColors = ['bg-red-400', 'bg-red-400', 'bg-amber-400', 'bg-lime-500', 'bg-leaf']

function passwordStrength(pw) {
  if (!pw) return 0
  let score = 0
  if (pw.length >= 8) score++
  if (/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++
  if (/\d/.test(pw)) score++
  if (/[^A-Za-z0-9]/.test(pw) || pw.length >= 12) score++
  return score
}

export default function Register() {
  const [form, setForm] = useState({ name: '', email: '', phone: '', role: 'citizen', password: '', confirm: '', terms: false })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [loading, setLoading] = useState(false)
  const { signIn } = useAuth()
  const navigate = useNavigate()
  const strength = passwordStrength(form.password)

  const set = (key) => (e) => {
    const value = e.target.type === 'checkbox' ? e.target.checked : e.target.value
    setForm((f) => ({ ...f, [key]: value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
  }

  const validate = () => {
    const er = {}
    if (form.name.trim().length < 2) er.name = 'Please enter your full name.'
    if (!form.email.trim()) er.email = 'Please enter your email address.'
    else if (!EMAIL_RE.test(form.email)) er.email = 'That doesn’t look like a valid email address.'
    const phoneDigits = form.phone.replace(/[\s\-().]/g, '')
    if (!phoneDigits) er.phone = 'Please enter your phone number.'
    else if (!PHONE_RE.test(phoneDigits)) er.phone = 'Enter a valid phone number, e.g. 01712345678 or +8801712345678.'
    if (form.password.length < 8) er.password = 'Use at least 8 characters.'
    else if (strength < 2) er.password = 'Add uppercase letters, numbers or symbols to strengthen it.'
    if (form.confirm !== form.password) er.confirm = 'Passwords don’t match.'
    if (!form.terms) er.terms = 'Please accept the terms to continue.'
    setErrors(er)
    return Object.keys(er).length === 0
  }

  const onSubmit = async (e) => {
    e.preventDefault()
    setFormError('')
    if (!validate()) return
    setLoading(true)
    try {
      // The account is always created as a Resident; the role picker only personalises onboarding for now.
      const data = await register({ ...form, name: form.name.trim(), email: form.email.trim(), phone: form.phone.trim() })
      signIn({ ...data.user, role: data.user.role || form.role || 'citizen' }, data.token)
      navigate('/dashboard')
    } catch (err) {
      setFormError(err.message)
      if (err.fields) setErrors(err.fields)
    } finally {
      setLoading(false)
    }
  }

  return (
    <AuthLayout wide eyebrow="Join the movement" title="Create your account" subtitle="It takes less than a minute to start making an impact.">
      <form onSubmit={onSubmit} noValidate className="space-y-4">
        <FormError message={formError} />

        <fieldset>
          <legend className="text-sm font-semibold text-ink">I'm joining as a…</legend>
          <div className="mt-2 grid grid-cols-2 gap-2.5">
            {roles.map(({ value, label, body }) => (
              <label
                key={value}
                className={`cursor-pointer rounded-xl border p-3 transition has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/20 ${
                  form.role === value ? 'border-forest bg-sage-100 ring-1 ring-forest' : 'border-ink/15 bg-white/60 hover:border-forest/50'
                }`}
              >
                <input type="radio" name="role" value={value} checked={form.role === value} onChange={set('role')} className="sr-only" />
                <span className="block text-sm font-semibold text-forest">{label}</span>
                <span className="mt-0.5 block text-xs text-ink/60">{body}</span>
              </label>
            ))}
          </div>
        </fieldset>

        <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
          <Field label="Full name" id="name" error={errors.name}>
            <input
              id="name"
              autoComplete="name"
              placeholder="Jane Doe"
              value={form.name}
              onChange={set('name')}
              aria-invalid={!!errors.name}
              aria-describedby={errors.name ? 'name-error' : undefined}
              className={inputClass(errors.name)}
            />
          </Field>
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
        </div>

        <Field label="Phone number" id="phone" error={errors.phone}>
          <input
            id="phone"
            type="tel"
            inputMode="tel"
            autoComplete="tel"
            placeholder="01712345678"
            value={form.phone}
            onChange={set('phone')}
            aria-invalid={!!errors.phone}
            aria-describedby={errors.phone ? 'phone-error' : undefined}
            className={inputClass(errors.phone)}
          />
        </Field>

        <Field label="Password" id="password" error={errors.password}>
          <PasswordInput id="password" value={form.password} onChange={set('password')} error={errors.password} autoComplete="new-password" />
          {form.password && (
            <div className="mt-2 flex items-center gap-3" aria-live="polite">
              <div className="flex flex-1 gap-1">
                {[0, 1, 2, 3].map((i) => (
                  <span key={i} className={`h-1.5 flex-1 rounded-full transition-colors ${i < strength ? strengthColors[strength] : 'bg-ink/10'}`} />
                ))}
              </div>
              <span className="w-16 text-right text-xs font-medium text-ink/60">{strengthLabels[strength]}</span>
            </div>
          )}
        </Field>

        <Field label="Confirm password" id="confirm" error={errors.confirm}>
          <PasswordInput id="confirm" value={form.confirm} onChange={set('confirm')} error={errors.confirm} autoComplete="new-password" />
        </Field>

        <div>
          <label className="flex cursor-pointer items-start gap-2.5 text-sm text-ink/75">
            <input
              type="checkbox"
              checked={form.terms}
              onChange={set('terms')}
              aria-invalid={!!errors.terms}
              className="mt-0.5 h-4 w-4 shrink-0 rounded accent-forest"
            />
            <span>
              I agree to the{' '}
              <a href="#terms" className="font-semibold text-forest hover:underline">
                Terms of Service
              </a>{' '}
              and{' '}
              <a href="#privacy" className="font-semibold text-forest hover:underline">
                Privacy Policy
              </a>
              .
            </span>
          </label>
          {errors.terms && <p className="mt-1.5 text-xs font-medium text-red-700">{errors.terms}</p>}
        </div>

        <SubmitButton loading={loading}>{loading ? 'Creating account…' : 'Create account'}</SubmitButton>
        <p className="text-center text-sm text-ink/70">
          Already have an account?{' '}
          <Link to="/login" className="font-semibold text-forest hover:underline">
            Log in
          </Link>
        </p>
      </form>
    </AuthLayout>
  )
}
