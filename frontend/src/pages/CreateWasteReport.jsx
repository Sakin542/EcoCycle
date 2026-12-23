import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { createWasteReport, isDemoMode, listAddresses, listWasteCategories } from '../api'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import LocationPicker from '../components/map/LocationPicker'
import { round7 } from '../components/map/mapKit'
import ImagePicker from '../components/reports/ImagePicker'
import { PRIORITIES, REPORT_TYPES, typeLabel } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import CategoryIcon, { iconTone } from '../components/waste/CategoryIcon'

const OPTIONAL_CATEGORY = ['illegal_dumping', 'other']
const today = () => new Date().toISOString().slice(0, 10)

function Section({ title, hint, children }) {
  return (
    <section className={`${panel} p-5 sm:p-6`}>
      <h2 className="font-serif text-2xl text-forest">{title}</h2>
      {hint && <p className="mt-0.5 text-sm text-ink/60">{hint}</p>}
      <div className="mt-4 space-y-4">{children}</div>
    </section>
  )
}

function SafetyNote() {
  return (
    <div className="flex gap-3 rounded-xl bg-[#FCEFD9] p-4 text-sm text-[#6E3B08] ring-1 ring-[#E9A23B]/40" role="note">
      <CategoryIcon name="triangle-alert" className="mt-0.5 h-5 w-5 shrink-0" />
      <div>
        <p className="font-semibold">Stay safe while reporting</p>
        <p className="mt-1 leading-relaxed">
          Don't confront anyone or try to stop dumping yourself. Don't enter private, fenced or unsafe areas. Photos taken from a safe public spot are enough
          for our team.
        </p>
      </div>
    </div>
  )
}

/** Device location, only when the user presses the button. Never watched in the background. */
function useCurrentLocation(onFound) {
  const [state, setState] = useState({ busy: false, message: '' })

  const locate = () => {
    if (!('geolocation' in navigator)) {
      setState({ busy: false, message: 'Your browser can’t share its location. Choose the spot on the map instead.' })
      return
    }
    setState({ busy: true, message: '' })
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        onFound({ lat: round7(pos.coords.latitude), lng: round7(pos.coords.longitude) })
        const accuracy = Math.round(pos.coords.accuracy)
        setState({ busy: false, message: accuracy > 100 ? `Location found to within about ${accuracy} m. Drag the pin if it’s off.` : '' })
      },
      (err) =>
        setState({
          busy: false,
          message:
            err.code === err.PERMISSION_DENIED
              ? 'Location access was blocked. You can still tap the map or type the coordinates.'
              : 'Your location isn’t available right now. Tap the map or type the coordinates instead.',
        }),
      { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 },
    )
  }

  return [state, locate]
}

function Confirmation({ report }) {
  return (
    <section className={`${panel} mx-auto max-w-xl p-8 text-center`} aria-live="polite">
      <span className="mx-auto grid h-16 w-16 place-items-center rounded-full bg-sage-100 text-forest">
        <DIcon name="recycle" className="h-8 w-8" />
      </span>
      <h1 className="mt-4 font-serif text-4xl text-forest">Report submitted</h1>
      <p className="mt-2 text-sm text-ink/70">Thank you. Our team will review it and you’ll get a notification as it moves along.</p>
      <p className="mt-6 text-xs text-ink/55">Your reference number</p>
      <p className="mt-1 font-serif text-3xl tracking-wide text-ink">{report.reference_number}</p>
      <div className="mt-8 flex flex-wrap justify-center gap-3">
        <Link to={`/dashboard/waste-reports/${report.id}`} className="btn-primary px-6 py-2.5 text-sm">
          View report
        </Link>
        <Link to="/dashboard/waste-reports" className="btn-outline px-6 py-2.5 text-sm">
          My reports
        </Link>
      </div>
    </section>
  )
}

export default function CreateWasteReport() {
  const toast = useToast()
  const [params] = useSearchParams()
  const [form, setForm] = useState(() => ({
    report_type: REPORT_TYPES.some(([v]) => v === params.get('type')) ? params.get('type') : 'general',
    title: '',
    description: '',
    waste_category_id: '',
    priority: params.get('type') === 'illegal_dumping' ? 'high' : 'medium',
    address_id: '',
    location_description: '',
    observed_at: '',
    is_anonymous_public: true,
  }))
  const [point, setPoint] = useState(null)
  const [coords, setCoords] = useState({ lat: '', lng: '' })
  const [images, setImages] = useState([])
  const [categories, setCategories] = useState(null)
  const [addresses, setAddresses] = useState([])
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [reviewing, setReviewing] = useState(false)
  const [busy, setBusy] = useState(false)
  const [created, setCreated] = useState(null)

  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }))
  const isDumping = form.report_type === 'illegal_dumping'
  const categoryRequired = !OPTIONAL_CATEGORY.includes(form.report_type)

  useEffect(() => {
    if (isDemoMode) return
    listWasteCategories({ per_page: 50 })
      .then(({ data }) => {
        setCategories(data)
        const preset = data.find((c) => c.slug === params.get('category'))
        if (preset) setForm((f) => ({ ...f, waste_category_id: String(preset.id) }))
      })
      .catch((e) => setFormError(`Couldn’t load waste categories. ${e.message}`))
    listAddresses()
      .then(({ data }) => setAddresses(data))
      .catch(() => {})
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Keep the typed coordinates and the map pin in step.
  const placePoint = (p) => {
    setPoint(p)
    setCoords(p ? { lat: String(p.lat), lng: String(p.lng) } : { lat: '', lng: '' })
    setErrors((x) => ({ ...x, latitude: undefined, longitude: undefined }))
  }
  const [locating, locate] = useCurrentLocation((p) => {
    placePoint(p)
    setForm((f) => ({ ...f, address_id: '' }))
  })

  const typeCoords = (key) => (e) => {
    const next = { ...coords, [key]: e.target.value }
    setCoords(next)
    const lat = Number(next.lat)
    const lng = Number(next.lng)
    const valid = next.lat !== '' && next.lng !== '' && Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180
    setPoint(valid ? { lat: round7(lat), lng: round7(lng) } : null)
  }

  const chooseAddress = (e) => {
    const id = e.target.value
    setForm((f) => ({ ...f, address_id: id }))
    const address = addresses.find((a) => String(a.id) === id)
    if (address?.latitude != null) placePoint({ lat: Number(address.latitude), lng: Number(address.longitude) })
    if (address && !form.location_description) setForm((f) => ({ ...f, address_id: id, location_description: address.formatted_address?.slice(0, 255) ?? '' }))
  }

  const category = useMemo(() => categories?.find((c) => String(c.id) === form.waste_category_id), [categories, form.waste_category_id])

  const validate = () => {
    const e = {}
    if (form.title.trim().length < 5) e.title = 'Give the report a short title (at least 5 characters).'
    if (form.description.trim().length < 10) e.description = 'Describe what you saw (at least 10 characters).'
    if (categoryRequired && !form.waste_category_id) e.waste_category_id = 'Choose the type of waste.'
    if (!point) e.latitude = 'Mark the location on the map, use your current location, or pick a saved address with a map pin.'
    if (isDumping && images.length === 0) e.images = 'Add at least one photo of the dumped waste.'
    if (form.observed_at && form.observed_at > today()) e.observed_at = 'The date can’t be in the future.'
    setErrors(e)
    return Object.keys(e).length === 0
  }

  const review = (e) => {
    e.preventDefault()
    setFormError('')
    if (validate()) {
      setReviewing(true)
      window.scrollTo({ top: 0, behavior: 'smooth' })
    } else {
      setFormError('Please fix the highlighted fields.')
    }
  }

  const submit = async () => {
    setBusy(true)
    setFormError('')
    try {
      const report = await createWasteReport(
        {
          ...form,
          waste_category_id: form.waste_category_id || undefined,
          address_id: form.address_id || undefined,
          latitude: point.lat,
          longitude: point.lng,
          observed_at: form.observed_at || undefined,
        },
        images,
      )
      toast(`Report ${report.reference_number} submitted`)
      setCreated(report)
      window.scrollTo({ top: 0 })
    } catch (err) {
      const fields = err.fields || {}
      const imageError = Object.entries(fields).find(([k]) => k.startsWith('images'))?.[1]
      setErrors({ ...fields, ...(imageError && { images: imageError }) })
      setReviewing(false)
      setFormError(Object.keys(fields).length ? 'Please fix the highlighted fields.' : err.message)
    } finally {
      setBusy(false)
    }
  }

  if (created) {
    return (
      <DashboardShell active="Waste Reports">
        <Confirmation report={created} />
      </DashboardShell>
    )
  }

  return (
    <DashboardShell active="Waste Reports">
      <Link to="/dashboard/waste-reports" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        My reports
      </Link>
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">{isDumping ? 'Report illegal dumping' : 'Report a waste problem'}</h1>
        <p className="mt-1 max-w-2xl text-sm text-ink/70">Tell us what you saw and where. Our team reviews every report and keeps you updated.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Reporting needs the EcoCycle API.</p>
      ) : reviewing ? (
        <section className={`${panel} mx-auto max-w-3xl p-6`} aria-labelledby="review-title">
          <h2 id="review-title" className="font-serif text-3xl text-forest">
            Check your report
          </h2>
          <p className="mt-1 text-sm text-ink/60">Nothing has been sent yet.</p>
          <dl className="mt-5 grid grid-cols-1 gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
            {[
              ['Type', typeLabel(form.report_type)],
              ['Waste category', category?.name ?? 'Not sure'],
              ['Title', form.title],
              ['Priority', PRIORITIES.find(([v]) => v === form.priority)?.[1]],
              ['Location', `${point.lat.toFixed(5)}, ${point.lng.toFixed(5)}`],
              ['Place description', form.location_description || '—'],
              ['Date seen', form.observed_at || 'Not given'],
              ['Photos', `${images.length}`],
            ].map(([k, v]) => (
              <div key={k}>
                <dt className="text-xs text-ink/55">{k}</dt>
                <dd className="mt-0.5 font-medium text-ink">{v}</dd>
              </div>
            ))}
            <div className="sm:col-span-2">
              <dt className="text-xs text-ink/55">Description</dt>
              <dd className="mt-0.5 whitespace-pre-line text-ink/85">{form.description}</dd>
            </div>
          </dl>
          <FormError message={formError} />
          <div className="mt-6 flex flex-wrap justify-end gap-3">
            <button type="button" onClick={() => setReviewing(false)} disabled={busy} className="btn-outline px-5 py-2.5 text-sm">
              Edit report
            </button>
            <button type="button" onClick={submit} disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:opacity-70">
              {busy && <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />}
              {busy ? 'Submitting…' : 'Submit report'}
            </button>
          </div>
        </section>
      ) : (
        <form onSubmit={review} noValidate className="mx-auto grid max-w-5xl gap-5">
          <FormError message={formError} />

          <Section title="What’s the problem?">
            <fieldset>
              <legend className="text-sm font-semibold text-ink">Report type</legend>
              <div className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {REPORT_TYPES.map(([value, label, hint]) => (
                  <label
                    key={value}
                    className={`cursor-pointer rounded-xl p-3 ring-1 transition has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/30 ${
                      form.report_type === value ? 'bg-sage-100/70 ring-2 ring-forest' : 'bg-white/70 ring-ink/10 hover:ring-forest/40'
                    }`}
                  >
                    <input
                      type="radio"
                      name="report_type"
                      value={value}
                      checked={form.report_type === value}
                      onChange={set('report_type')}
                      className="sr-only"
                    />
                    <span className="block text-sm font-semibold text-ink">{label}</span>
                    <span className="mt-0.5 block text-xs leading-snug text-ink/60">{hint}</span>
                  </label>
                ))}
              </div>
            </fieldset>
            {isDumping && <SafetyNote />}

            <Field label="Title" id="r-title" error={errors.title}>
              <input
                id="r-title"
                value={form.title}
                onChange={set('title')}
                maxLength={150}
                placeholder="e.g. Plastic bags dumped by the canal"
                className={inputClass(errors.title)}
              />
            </Field>

            <fieldset>
              <legend className="text-sm font-semibold text-ink">
                Waste category {categoryRequired ? '' : <span className="font-normal text-ink/55">(optional, if you can tell)</span>}
              </legend>
              {!categories ? (
                <div className="mt-2 h-24 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
              ) : (
                <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                  {categories.map((c) => (
                    <label
                      key={c.id}
                      className={`flex cursor-pointer items-center gap-2.5 rounded-xl p-2.5 ring-1 transition has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/30 ${
                        form.waste_category_id === String(c.id) ? 'bg-sage-100/70 ring-2 ring-forest' : 'bg-white/70 ring-ink/10 hover:ring-forest/40'
                      }`}
                    >
                      <input
                        type="radio"
                        name="waste_category_id"
                        value={c.id}
                        checked={form.waste_category_id === String(c.id)}
                        onChange={set('waste_category_id')}
                        className="sr-only"
                      />
                      <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-lg ${iconTone(c.icon)}`}>
                        <CategoryIcon name={c.icon} className="h-5 w-5" />
                      </span>
                      <span className="text-sm font-semibold text-ink">{c.name}</span>
                    </label>
                  ))}
                  {!categoryRequired && (
                    <label
                      className={`flex cursor-pointer items-center rounded-xl p-2.5 text-sm font-semibold ring-1 has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/30 ${
                        form.waste_category_id === '' ? 'bg-sage-100/70 ring-2 ring-forest' : 'bg-white/70 text-ink/70 ring-ink/10'
                      }`}
                    >
                      <input
                        type="radio"
                        name="waste_category_id"
                        value=""
                        checked={form.waste_category_id === ''}
                        onChange={set('waste_category_id')}
                        className="sr-only"
                      />
                      Not sure / mixed
                    </label>
                  )}
                </div>
              )}
              {category && <p className="mt-2 text-xs text-ink/60">{category.description}</p>}
              {errors.waste_category_id && <p className="mt-1.5 text-xs font-medium text-red-700">{errors.waste_category_id}</p>}
            </fieldset>

            <Field label="Description" id="r-description" error={errors.description} hint="What is there, roughly how much, and since when.">
              <textarea
                id="r-description"
                value={form.description}
                onChange={set('description')}
                maxLength={2000}
                className={`${inputClass(errors.description)} min-h-[110px] resize-y`}
              />
            </Field>
          </Section>

          <Section title="Photos" hint="Clear photos help the team judge the problem without a site visit.">
            <ImagePicker value={images} onChange={setImages} error={errors.images} required={isDumping} />
          </Section>

          <Section title="Where is it?" hint="Tap the map to drop a pin, drag it to adjust, or use one of the options below.">
            <div className="flex flex-wrap items-end gap-3">
              <button type="button" onClick={locate} disabled={locating.busy} className="btn-outline px-4 py-2 text-xs disabled:opacity-60">
                <DIcon name="pin" className="h-4 w-4" />
                {locating.busy ? 'Finding you…' : 'Use my current location'}
              </button>
              {addresses.length > 0 && (
                <div className="min-w-[220px] flex-1">
                  <label htmlFor="r-address" className="text-xs font-semibold text-ink/70">
                    Or a saved address
                  </label>
                  <select id="r-address" value={form.address_id} onChange={chooseAddress} className={`${inputClass(errors.address_id)} mt-1`}>
                    <option value="">Choose a saved address</option>
                    {addresses.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.label || a.address_type} — {a.formatted_address}
                        {a.latitude == null ? ' (no map pin)' : ''}
                      </option>
                    ))}
                  </select>
                </div>
              )}
            </div>
            {locating.message && (
              <p className="text-xs text-ink/70" role="status">
                {locating.message}
              </p>
            )}
            <LocationPicker value={point} onChange={placePoint} height={320} />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <Field label="Latitude" id="r-lat" error={errors.latitude}>
                <input
                  id="r-lat"
                  inputMode="decimal"
                  value={coords.lat}
                  onChange={typeCoords('lat')}
                  placeholder="23.8103"
                  className={inputClass(errors.latitude)}
                />
              </Field>
              <Field label="Longitude" id="r-lng" error={errors.longitude}>
                <input
                  id="r-lng"
                  inputMode="decimal"
                  value={coords.lng}
                  onChange={typeCoords('lng')}
                  placeholder="90.4125"
                  className={inputClass(errors.longitude)}
                />
              </Field>
            </div>
            <Field
              label="Describe the place"
              id="r-place"
              error={errors.location_description}
              hint="Optional. A landmark helps, e.g. “behind the bus stand, next to the mosque”."
            >
              <input
                id="r-place"
                value={form.location_description}
                onChange={set('location_description')}
                maxLength={255}
                className={inputClass(errors.location_description)}
              />
            </Field>
          </Section>

          <Section
            title="How urgent is it?"
            hint="Your suggestion helps us sort reports. Our team may adjust it. For emergencies such as fires or chemical spills, call 999."
          >
            <fieldset>
              <legend className="sr-only">Priority</legend>
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                {PRIORITIES.map(([value, label, hint]) => (
                  <label
                    key={value}
                    className={`cursor-pointer rounded-xl p-3 ring-1 transition has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/30 ${
                      form.priority === value ? 'bg-sage-100/70 ring-2 ring-forest' : 'bg-white/70 ring-ink/10 hover:ring-forest/40'
                    }`}
                  >
                    <input type="radio" name="priority" value={value} checked={form.priority === value} onChange={set('priority')} className="sr-only" />
                    <span className="block text-sm font-semibold text-ink">{label}</span>
                    <span className="mt-0.5 block text-xs leading-snug text-ink/60">{hint}</span>
                  </label>
                ))}
              </div>
            </fieldset>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field
                label={isDumping ? 'When did you see it?' : 'When did you see it? (optional)'}
                id="r-observed"
                error={errors.observed_at}
                hint="Leave blank if you’re not sure."
              >
                <input
                  id="r-observed"
                  type="date"
                  max={today()}
                  value={form.observed_at}
                  onChange={set('observed_at')}
                  className={inputClass(errors.observed_at)}
                />
              </Field>
              <label className="flex items-start gap-3 self-center text-sm">
                <input
                  type="checkbox"
                  checked={form.is_anonymous_public}
                  onChange={set('is_anonymous_public')}
                  className="mt-0.5 h-4 w-4 rounded accent-forest"
                />
                <span>
                  Keep my name off any public view of this report
                  <span className="block text-xs text-ink/55">Only EcoCycle staff can see who reported it.</span>
                </span>
              </label>
            </div>
          </Section>

          <div className="flex justify-end gap-3">
            <Link to="/dashboard/waste-reports" className="btn-outline px-5 py-2.5 text-sm">
              Cancel
            </Link>
            <button type="submit" className="btn-primary px-6 py-2.5 text-sm">
              Review report
            </button>
          </div>
        </form>
      )}
    </DashboardShell>
  )
}
