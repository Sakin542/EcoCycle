import { useEffect, useState } from 'react'
import { SplitWords } from './AnimatedText'

// Centred card shell shared by the login and register pages.
// `wide` gives the register form room for its two-column rows.
export default function AuthLayout({ eyebrow, title, subtitle, wide = false, children }) {
  // braces matter: newer browsers return a Promise from scrollTo, which React would treat as a cleanup
  useEffect(() => {
    window.scrollTo(0, 0)
  }, [])

  return (
    <main className="container-x grid min-h-[calc(100vh-70px)] place-items-center py-10">
      <div className={`w-full ${wide ? 'max-w-xl' : 'max-w-[450px]'} rounded-2xl bg-cream shadow-card ring-1 ring-ink/10`}>
        <section className="p-6 sm:p-8">
          <p className="eyebrow">{eyebrow}</p>
          <h1 className="mt-2 font-serif text-3xl text-forest sm:text-[34px]">
            <SplitWords key={title} text={title} delay={0.1} />
          </h1>
          <p className="mt-1.5 text-sm text-ink/70">{subtitle}</p>
          <div className="mt-6">{children}</div>
        </section>
      </div>
    </main>
  )
}

export function Field({ label, id, error, hint, children, aside }) {
  return (
    <div>
      <div className="flex items-baseline justify-between">
        <label htmlFor={id} className="text-sm font-semibold text-ink">
          {label}
        </label>
        {aside}
      </div>
      <div className="mt-1.5">{children}</div>
      {error ? (
        <p id={`${id}-error`} className="mt-1.5 text-xs font-medium text-red-700">
          {error}
        </p>
      ) : (
        hint && <p className="mt-1.5 text-xs text-ink/55">{hint}</p>
      )}
    </div>
  )
}

export const inputClass = (error) =>
  `w-full rounded-xl border bg-white/70 px-3.5 py-2.5 text-sm text-ink placeholder:text-ink/35 transition focus:bg-white focus:outline-none focus:ring-4 ${
    error ? 'border-red-400 focus:border-red-500 focus:ring-red-100' : 'border-ink/15 focus:border-forest focus:ring-leaf/15'
  }`

export function PasswordInput({ id, value, onChange, error, autoComplete, placeholder = '••••••••' }) {
  const [show, setShow] = useState(false)
  return (
    <div className="relative">
      <input
        id={id}
        type={show ? 'text' : 'password'}
        value={value}
        onChange={onChange}
        autoComplete={autoComplete}
        placeholder={placeholder}
        aria-invalid={!!error}
        aria-describedby={error ? `${id}-error` : undefined}
        className={`${inputClass(error)} pr-16`}
      />
      <button
        type="button"
        onClick={() => setShow((s) => !s)}
        className="absolute inset-y-0 right-2 my-auto h-8 rounded-lg px-2.5 text-xs font-semibold text-forest hover:bg-sage-100"
        aria-label={show ? 'Hide password' : 'Show password'}
      >
        {show ? 'Hide' : 'Show'}
      </button>
    </div>
  )
}

export function SubmitButton({ loading, children }) {
  return (
    <button type="submit" disabled={loading} className="btn-primary w-full py-3 text-[15px] disabled:pointer-events-none disabled:opacity-70">
      {loading && <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />}
      {children}
    </button>
  )
}

export function FormError({ message }) {
  if (!message) return null
  return (
    <p className="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
      {message}
    </p>
  )
}
