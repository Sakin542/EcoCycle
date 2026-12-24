import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { changePassword, getProfile, isDemoMode, updateProfile } from '../api'
import { useAuth } from '../auth'
import { Field, FormError, PasswordInput, inputClass } from '../components/AuthLayout'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import AvatarCropper from '../components/ui/AvatarCropper'
import { useToast } from '../components/ui/Toast'

const PHONE_RE = /^\+?[0-9]{7,15}$/ // same rule as the API
const MAX_IMAGE_BYTES = 2 * 1024 * 1024 // the server's limit for the framed photo
const MAX_ORIGINAL_BYTES = 15 * 1024 * 1024 // what you may pick: it is framed and shrunk before upload
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp']

const initials = (name = '') =>
  name
    .split(/\s+/)
    .map((p) => p[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()

const memberSince = (iso) => (iso ? new Date(iso).toLocaleDateString(undefined, { month: 'long', year: 'numeric' }) : '')

function SaveButton({ busy, children }) {
  return (
    <button type="submit" disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:pointer-events-none disabled:opacity-70">
      {busy && <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />}
      {children}
    </button>
  )
}

function Portrait({ profile, onPick, onRemove, busy }) {
  const input = useRef(null)
  const status = profile.status === 'active' ? 'Active' : 'Suspended'

  return (
    <section className={`${panel} p-6 text-center`} aria-label="Your account">
      <div className="relative mx-auto h-32 w-32">
        {profile.profile_image_url ? (
          <img src={profile.profile_image_url} alt="Your profile photo" className="h-32 w-32 rounded-full object-cover object-[50%_20%] ring-4 ring-white shadow-md" />
        ) : (
          <span className="grid h-32 w-32 place-items-center rounded-full bg-gradient-to-br from-[#4E9A5B] to-forest font-serif text-4xl text-white ring-4 ring-white shadow-md">
            {initials(profile.name)}
          </span>
        )}
        {busy && <span className="absolute inset-0 grid place-items-center rounded-full bg-ink/40"><span className="h-8 w-8 animate-spin rounded-full border-4 border-white/40 border-t-white" /></span>}
      </div>

      <input ref={input} type="file" accept={IMAGE_TYPES.join(',')} className="sr-only" id="profile-image" onChange={(e) => (onPick(e.target.files?.[0]), (e.target.value = ''))} />
      <div className="mt-4 flex justify-center gap-2">
        <button type="button" onClick={() => input.current?.click()} disabled={busy} className="btn-outline px-4 py-2 text-xs">
          {profile.profile_image_url ? 'Change photo' : 'Add photo'}
        </button>
        {profile.profile_image_url && (
          <button type="button" onClick={onRemove} disabled={busy} className="rounded-full px-4 py-2 text-xs font-semibold text-red-700 hover:bg-red-50">
            Remove
          </button>
        )}
      </div>
      <p className="mt-2 text-xs text-ink/55">JPG, PNG or WebP. You can frame it before it is saved.</p>

      <h1 className="mt-5 break-words font-serif text-3xl capitalize text-forest">{profile.name}</h1>
      <p className="mt-1 break-all text-sm text-ink/70">{profile.email}</p>

      <dl className="mt-6 space-y-3 border-t border-ink/10 pt-5 text-left text-sm">
        <div className="flex justify-between gap-3">
          <dt className="text-ink/60">Role</dt>
          <dd className="font-semibold text-ink">{profile.role_name ?? '—'}</dd>
        </div>
        <div className="flex justify-between gap-3">
          <dt className="text-ink/60">Account</dt>
          <dd>
            <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${status === 'Active' ? 'bg-sage-100 text-forest' : 'bg-red-50 text-red-800'}`}>{status}</span>
          </dd>
        </div>
        <div className="flex justify-between gap-3">
          <dt className="text-ink/60">Email</dt>
          <dd>
            {profile.email_verified ? (
              <span className="rounded-full bg-sage-100 px-2.5 py-0.5 text-xs font-semibold text-forest">Verified</span>
            ) : (
              <span className="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Not verified</span>
            )}
          </dd>
        </div>
        <div className="flex justify-between gap-3">
          <dt className="text-ink/60">Member since</dt>
          <dd className="text-ink">{memberSince(profile.created_at)}</dd>
        </div>
      </dl>
    </section>
  )
}

function DetailsForm({ profile, onSaved }) {
  const [form, setForm] = useState({ name: profile.name ?? '', phone: profile.phone ?? '' })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)

  const set = (key) => (e) => {
    setForm((f) => ({ ...f, [key]: e.target.value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
  }

  const submit = async (e) => {
    e.preventDefault()
    setFormError('')
    const er = {}
    if (form.name.trim().length < 2) er.name = 'Please enter your full name.'
    if (!PHONE_RE.test(form.phone.replace(/[\s\-().]/g, ''))) er.phone = 'Enter a valid phone number, e.g. 01712345678 or +8801712345678.'
    setErrors(er)
    if (Object.keys(er).length) return

    setBusy(true)
    try {
      onSaved(await updateProfile({ name: form.name.trim(), phone: form.phone.trim() }), 'Profile saved')
    } catch (err) {
      setFormError(err.message)
      if (err.fields) setErrors(err.fields)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className={`${panel} space-y-5 p-6`} aria-labelledby="details-title">
      <h2 id="details-title" className="font-serif text-[22px] text-forest">
        Personal details
      </h2>
      <FormError message={formError} />
      <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
        <Field label="Full name" id="name" error={errors.name}>
          <input id="name" autoComplete="name" value={form.name} onChange={set('name')} aria-invalid={!!errors.name} aria-describedby={errors.name ? 'name-error' : undefined} className={inputClass(errors.name)} />
        </Field>
        <Field label="Phone number" id="phone" error={errors.phone}>
          <input id="phone" type="tel" inputMode="tel" autoComplete="tel" value={form.phone} onChange={set('phone')} aria-invalid={!!errors.phone} aria-describedby={errors.phone ? 'phone-error' : undefined} className={inputClass(errors.phone)} />
        </Field>
      </div>
      <Field label="Email address" id="email" hint="Email changes aren't available yet, because a new address would need to be verified first.">
        <input id="email" value={profile.email} readOnly className={`${inputClass()} cursor-not-allowed bg-ink/[0.04] text-ink/70`} />
      </Field>
      <div className="flex justify-end">
        <SaveButton busy={busy}>{busy ? 'Saving…' : 'Save changes'}</SaveButton>
      </div>
    </form>
  )
}

function PasswordForm() {
  const toast = useToast()
  const [form, setForm] = useState({ current: '', next: '', confirm: '' })
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)

  const set = (key) => (e) => {
    setForm((f) => ({ ...f, [key]: e.target.value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
  }

  const submit = async (e) => {
    e.preventDefault()
    setFormError('')
    const er = {}
    if (!form.current) er.current = 'Enter your current password.'
    if (form.next.length < 8 || !/[a-z]/.test(form.next) || !/[A-Z]/.test(form.next) || !/\d/.test(form.next))
      er.next = 'Use at least 8 characters with upper- and lowercase letters and a number.'
    if (form.confirm !== form.next) er.confirm = 'Passwords don’t match.'
    setErrors(er)
    if (Object.keys(er).length) return

    setBusy(true)
    try {
      await changePassword({ currentPassword: form.current, newPassword: form.next })
      setForm({ current: '', next: '', confirm: '' })
      toast('Password changed. Your other devices have been signed out.')
    } catch (err) {
      setFormError(err.message)
      if (err.fields?.current_password) setErrors({ current: err.fields.current_password })
      else if (err.fields?.new_password) setErrors({ next: err.fields.new_password })
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className={`${panel} space-y-5 p-6`} aria-labelledby="password-title">
      <div>
        <h2 id="password-title" className="font-serif text-[22px] text-forest">
          Change password
        </h2>
        <p className="mt-1 text-sm text-ink/65">You’ll stay signed in here. Other devices will be signed out.</p>
      </div>
      <FormError message={formError} />
      <Field label="Current password" id="current-password" error={errors.current}>
        <PasswordInput id="current-password" value={form.current} onChange={set('current')} error={errors.current} autoComplete="current-password" />
      </Field>
      <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
        <Field label="New password" id="new-password" error={errors.next}>
          <PasswordInput id="new-password" value={form.next} onChange={set('next')} error={errors.next} autoComplete="new-password" />
        </Field>
        <Field label="Confirm new password" id="confirm-password" error={errors.confirm}>
          <PasswordInput id="confirm-password" value={form.confirm} onChange={set('confirm')} error={errors.confirm} autoComplete="new-password" />
        </Field>
      </div>
      <div className="flex justify-end">
        <SaveButton busy={busy}>{busy ? 'Changing…' : 'Change password'}</SaveButton>
      </div>
    </form>
  )
}

export default function Profile() {
  const { updateUser } = useAuth()
  const toast = useToast()
  const [profile, setProfile] = useState(null)
  const [loadError, setLoadError] = useState('')
  const [imageBusy, setImageBusy] = useState(false)
  const [cropFile, setCropFile] = useState(null)

  useEffect(() => {
    if (isDemoMode) return
    getProfile()
      .then(setProfile)
      .catch((err) => setLoadError(err.message))
  }, [])

  // Keep the top bar (name, photo, role) in step with the saved profile.
  const saved = (next, message) => {
    setProfile(next)
    updateUser({ name: next.name, phone: next.phone, profile_image_url: next.profile_image_url, role: next.role })
    if (message) toast(message)
  }

  // Choosing a photo opens "Adjust photo"; the framed square (600 px, small) is what gets uploaded.
  const pickImage = (file) => {
    if (!file) return
    if (!IMAGE_TYPES.includes(file.type)) return toast('Choose a JPG, PNG or WebP image.', 'error')
    if (file.size > MAX_ORIGINAL_BYTES) return toast('That image is larger than 15 MB. Choose a smaller one.', 'error')
    setCropFile(file)
  }

  const uploadImage = async (file) => {
    setCropFile(null)
    if (file.size > MAX_IMAGE_BYTES) return toast('That image is larger than 2 MB. Choose a smaller one.', 'error')
    setImageBusy(true)
    try {
      saved(await updateProfile({}, { image: file }), 'Photo updated')
    } catch (err) {
      toast(err.fields?.profile_image || err.message, 'error')
    } finally {
      setImageBusy(false)
    }
  }

  const removeImage = async () => {
    setImageBusy(true)
    try {
      saved(await updateProfile({}, { removeImage: true }), 'Photo removed')
    } catch (err) {
      toast(err.message, 'error')
    } finally {
      setImageBusy(false)
    }
  }

  return (
    <DashboardShell active="Profile & Settings">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Profile & settings</h1>
        <p className="mt-1 text-sm text-ink/70">Your personal details, photo and password.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>
          Profile editing needs the EcoCycle API. Set <code className="rounded bg-ink/[0.06] px-1">VITE_API_URL</code> in <code className="rounded bg-ink/[0.06] px-1">frontend/.env</code> and restart the dev server.
        </p>
      ) : loadError ? (
        <FormError message={`We couldn't load your profile. ${loadError}`} />
      ) : !profile ? (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[320px_minmax(0,1fr)]" aria-busy="true" aria-label="Loading profile">
          <div className={`${panel} h-[480px] animate-pulse`} />
          <div className="space-y-5">
            <div className={`${panel} h-[300px] animate-pulse`} />
            <div className={`${panel} h-[280px] animate-pulse`} />
          </div>
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[320px_minmax(0,1fr)]">
          <Portrait profile={profile} onPick={pickImage} onRemove={removeImage} busy={imageBusy} />
          {cropFile && <AvatarCropper file={cropFile} onCancel={() => setCropFile(null)} onDone={uploadImage} />}
          <div className={`min-w-0 space-y-5 ${fillColumn}`}>
            <DetailsForm key={profile.updated_at} profile={profile} onSaved={saved} />
            <PasswordForm />
            <Link to="/dashboard/addresses" className={`${panel} flex items-center gap-4 p-5 transition hover:ring-forest/30`}>
              <span className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-sage-100 text-forest">
                <DIcon name="pin" className="h-5 w-5" />
              </span>
              <span className="flex-1">
                <span className="block font-semibold text-ink">My addresses</span>
                <span className="block text-sm text-ink/65">
                  {profile.addresses?.length
                    ? `Default: ${profile.addresses.find((a) => a.is_default)?.formatted_address ?? 'none set'}. ${profile.addresses.length} saved.`
                    : 'Add the places where we should collect your waste.'}
                </span>
              </span>
              <DIcon name="chevron" className="h-4 w-4 -rotate-90 text-ink/50" />
            </Link>
          </div>
        </div>
      )}
    </DashboardShell>
  )
}
