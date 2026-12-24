import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { createAddress, geocodeSearch, getBangladeshLocations, reverseGeocode, updateAddress } from '../../api'
import { Field, FormError, inputClass } from '../AuthLayout'
import LocationPicker from '../map/LocationPicker'
import { round7 } from '../map/mapKit'

export const ADDRESS_TYPES = [
  { value: 'home', label: 'Home' },
  { value: 'office', label: 'Office' },
  { value: 'school', label: 'School' },
  { value: 'business', label: 'Business' },
  { value: 'other', label: 'Other' },
]

const empty = {
  address_type: 'home',
  label: '',
  division: '',
  district: '',
  upazila: '',
  area: '',
  street_address: '',
  postal_code: '',
  latitude: '',
  longitude: '',
  is_default: false,
}

const fromAddress = (a) =>
  a
    ? {
        ...empty,
        ...a,
        label: a.label ?? '',
        upazila: a.upazila ?? '',
        area: a.area ?? '',
        postal_code: a.postal_code ?? '',
        latitude: a.latitude ?? '',
        longitude: a.longitude ?? '',
      }
    : empty

const select = (error) =>
  `${inputClass(error)} appearance-none bg-[url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%231C2A20' stroke-width='2'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E")] bg-[right_0.9rem_center] bg-no-repeat pr-9`

/** Fields that describe where the address is: typing in them moves the pin (until it is placed by hand). */
const ADDRESS_FIELDS = ['division', 'district', 'upazila', 'area', 'street_address']

/**
 * Add or edit an address inside a side drawer. `address` null = new.
 * Calls onSaved(address) after the API accepts it.
 *
 * The address and the map follow each other: typing the address places the pin (OpenStreetMap
 * search, after a short pause), and dropping or dragging the pin fills the address from the map.
 * Once the pin is placed by hand it stays put; "Find my address on the map" moves it again.
 */
export default function AddressForm({ open, address, isFirst, onClose, onSaved }) {
  const dialog = useRef(null)
  const [form, setForm] = useState(empty)
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)
  const [tree, setTree] = useState(null)
  const [treeError, setTreeError] = useState('')
  const [lookup, setLookup] = useState({ state: 'idle', message: '' })
  // Where the pin came from: 'saved' | 'map' (placed by hand) | 'search' (from the typed address).
  const pinSource = useRef(null)
  const [typed, setTyped] = useState(0)

  useEffect(() => {
    const d = dialog.current
    if (!d) return
    if (open && !d.open) d.showModal()
    if (!open && d.open) d.close()
    if (open) {
      pinSource.current = address?.latitude != null ? 'saved' : null
      setForm(fromAddress(address))
      setErrors({})
      setFormError('')
      setLookup({ state: 'idle', message: '' })
    }
  }, [open, address])

  useEffect(() => {
    if (!open || tree) return
    getBangladeshLocations()
      .then((t) => setTree(t.divisions))
      .catch((e) => setTreeError(e.message))
  }, [open, tree])

  const division = useMemo(() => tree?.find((d) => d.name === form.division), [tree, form.division])
  const district = useMemo(() => division?.districts.find((d) => d.name === form.district), [division, form.district])

  const point =
    form.latitude !== '' && form.longitude !== '' && !isNaN(+form.latitude) && !isNaN(+form.longitude) ? { lat: +form.latitude, lng: +form.longitude } : null
  const focus = useMemo(() => {
    const up = district?.upazilas.find((u) => u.name === form.upazila)
    if (up?.lat) return { lat: up.lat, lng: up.lng, zoom: 13 }
    if (district?.lat) return { lat: district.lat, lng: district.lng, zoom: 11 }
    if (division?.lat) return { lat: division.lat, lng: division.lng, zoom: 9 }
    return null
  }, [division, district, form.upazila])

  const set = (key, value) => {
    setForm((f) => ({ ...f, [key]: value }))
    setErrors((er) => ({ ...er, [key]: undefined }))
    if (ADDRESS_FIELDS.includes(key)) setTyped((n) => n + 1)
  }
  const onInput = (key) => (e) => set(key, e.target.type === 'checkbox' ? e.target.checked : e.target.value)
  const setPlace = (fields) => {
    setForm((f) => ({ ...f, ...fields }))
    setTyped((n) => n + 1)
  }

  /** The typed address → a pin. `force`: also move a pin placed by hand. */
  const findOnMap = useCallback(
    async (force = false) => {
      if (!form.district || (!force && (pinSource.current === 'map' || pinSource.current === 'saved'))) return
      setLookup({ state: 'searching', message: 'Finding your address on the map…' })
      try {
        const hit = await geocodeSearch({ street_address: form.street_address.trim() || undefined, area: form.area.trim() || undefined, upazila: form.upazila || undefined, district: form.district, division: form.division || undefined })
        pinSource.current = 'search'
        setForm((f) => ({ ...f, latitude: round7(hit.latitude), longitude: round7(hit.longitude) }))
        setErrors((er) => ({ ...er, latitude: undefined, longitude: undefined }))
        setLookup({
          state: 'done',
          message: hit.precision === 'address' ? 'Pin placed from your address. Drag it to the exact gate or door.' : 'Your exact street was not found, so the pin is in your area. Drag it to the right place.',
        })
      } catch (err) {
        setLookup({ state: 'error', message: err.message })
      }
    },
    [form.district, form.division, form.upazila, form.area, form.street_address],
  )
  // Typing the address moves the pin after a short pause (not while a pin placed by hand is kept).
  useEffect(() => {
    if (!open || typed === 0) return undefined
    const t = setTimeout(() => findOnMap(false), 900)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [typed, open])

  const pick = useCallback(({ lat, lng }) => {
    pinSource.current = 'map'
    setForm((f) => ({ ...f, latitude: lat, longitude: lng }))
    setErrors((er) => ({ ...er, latitude: undefined, longitude: undefined }))
    // Choosing on the map fills the address from it.
    fillFrom({ lat, lng })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tree])

  const useMyLocation = () => {
    if (!navigator.geolocation) return setLookup({ state: 'error', message: 'This browser can’t share your location.' })
    setLookup({ state: 'locating', message: 'Finding your location…' })
    navigator.geolocation.getCurrentPosition(
      (pos) => pick({ lat: round7(pos.coords.latitude), lng: round7(pos.coords.longitude) }),
      () => setLookup({ state: 'error', message: 'Location access was blocked. Click the map instead.' }),
      { enableHighAccuracy: true, timeout: 10000 },
    )
  }

  /** A map point → the address fields (they do not move the pin back: that would loop). */
  const fillFrom = async (at) => {
    if (!at) return
    setLookup({ state: 'loading', message: 'Looking up the address for this spot…' })
    try {
      const { suggestion } = await reverseGeocode(at.lat, at.lng)
      setForm((f) => {
        // Only reset the lower levels when the lookup moves to a different division/district.
        const division = suggestion.division ?? f.division
        const divisionChanged = division !== f.division
        const district = suggestion.district ?? (divisionChanged ? '' : f.district)
        const districtChanged = divisionChanged || district !== f.district
        // A city neighbourhood that is also a thana (e.g. Dhanmondi) fills the thana too.
        const places = tree?.find((d) => d.name === division)?.districts.find((d) => d.name === district)
        const names = [...(places?.upazilas ?? []), ...(places?.thanas ?? [])].map((u) => u.name)
        // Spellings differ (OSM "Shahbag" / "Kolabagan", the list "Shahbagh" / "Kalabagan"):
        // compare the consonants only.
        const key = (x) => (x ?? '').toLowerCase().replace(/[^a-z]/g, '').replace(/[aeiouh]/g, '')
        const match = suggestion.area ? names.find((n) => key(n) === key(suggestion.area)) : null
        const upazila = match ?? (districtChanged ? '' : f.upazila)
        return {
          ...f,
          division,
          district,
          upazila,
          area: suggestion.area ?? f.area,
          street_address: suggestion.street_address ?? f.street_address,
          postal_code: suggestion.postal_code ?? f.postal_code,
        }
      })
      setLookup({ state: 'done', message: 'Address filled from the map (OpenStreetMap). Check each field and correct anything that’s off.' })
    } catch (err) {
      setLookup({ state: 'error', message: err.message })
    }
  }
  const fillFromPin = () => fillFrom(point)

  const submit = async (e) => {
    e.preventDefault()
    setFormError('')
    const er = {}
    if (!form.division) er.division = 'Choose a division.'
    if (!form.district) er.district = 'Choose a district.'
    if (form.street_address.trim().length < 3) er.street_address = 'Enter the house, road or building.'
    if (form.postal_code && !/^\d{4}$/.test(form.postal_code)) er.postal_code = 'Postal codes have 4 digits.'
    const hasLat = form.latitude !== ''
    const hasLng = form.longitude !== ''
    if (hasLat !== hasLng) er[hasLat ? 'longitude' : 'latitude'] = 'Enter both coordinates, or neither.'
    if (hasLat && (isNaN(+form.latitude) || +form.latitude < -90 || +form.latitude > 90)) er.latitude = 'Latitude must be between -90 and 90.'
    if (hasLng && (isNaN(+form.longitude) || +form.longitude < -180 || +form.longitude > 180)) er.longitude = 'Longitude must be between -180 and 180.'
    setErrors(er)
    if (Object.keys(er).length) return

    const payload = {
      address_type: form.address_type,
      label: form.label.trim() || null,
      division: form.division,
      district: form.district,
      upazila: form.upazila || null,
      area: form.area.trim() || null,
      street_address: form.street_address.trim(),
      postal_code: form.postal_code || null,
      latitude: hasLat ? +form.latitude : null,
      longitude: hasLng ? +form.longitude : null,
      ...(form.is_default && { is_default: true }),
    }

    setBusy(true)
    try {
      onSaved(address ? await updateAddress(address.id, payload) : await createAddress(payload), !address)
    } catch (err) {
      setFormError(err.message)
      if (err.fields) setErrors(err.fields)
    } finally {
      setBusy(false)
    }
  }

  return (
    <dialog
      ref={dialog}
      onCancel={(e) => {
        e.preventDefault()
        if (!busy) onClose()
      }}
      className="m-0 ml-auto h-full max-h-none w-full max-w-[560px] bg-[#FBFAF5] p-0 text-ink shadow-2xl backdrop:bg-ink/40 backdrop:backdrop-blur-sm"
      aria-labelledby="address-form-title"
    >
      <form onSubmit={submit} noValidate className="flex h-full flex-col">
        <header className="flex items-center justify-between border-b border-ink/10 px-4 py-4 sm:px-6">
          <h2 id="address-form-title" className="font-serif text-2xl text-forest">
            {address ? 'Edit address' : 'Add an address'}
          </h2>
          <button
            type="button"
            onClick={onClose}
            disabled={busy}
            className="rounded-lg p-2 text-2xl leading-none text-ink/60 hover:bg-sage-100 hover:text-forest"
            aria-label="Close"
          >
            ×
          </button>
        </header>

        <div className="flex-1 space-y-5 overflow-y-auto px-4 py-5 sm:px-6">
          <FormError message={formError || (treeError && `Couldn't load the location lists. ${treeError}`)} />

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Label" id="address_type" error={errors.address_type}>
              <select id="address_type" value={form.address_type} onChange={onInput('address_type')} className={select(errors.address_type)}>
                {ADDRESS_TYPES.map((t) => (
                  <option key={t.value} value={t.value}>
                    {t.label}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Name (optional)" id="label" error={errors.label} hint="e.g. Parents’ house">
              <input id="label" maxLength={50} value={form.label} onChange={onInput('label')} className={inputClass(errors.label)} />
            </Field>
          </div>

          <fieldset className="space-y-4">
            <legend className="sr-only">Area</legend>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Division" id="division" error={errors.division}>
                <select
                  id="division"
                  value={form.division}
                  disabled={!tree}
                  onChange={(e) => setPlace({ division: e.target.value, district: '', upazila: '' })}
                  aria-invalid={!!errors.division}
                  aria-describedby={errors.division ? 'division-error' : undefined}
                  className={select(errors.division)}
                >
                  <option value="">{tree ? 'Choose…' : 'Loading…'}</option>
                  {tree?.map((d) => (
                    <option key={d.name} value={d.name}>
                      {d.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field label="District" id="district" error={errors.district}>
                <select
                  id="district"
                  value={form.district}
                  disabled={!division}
                  onChange={(e) => setPlace({ district: e.target.value, upazila: '' })}
                  aria-invalid={!!errors.district}
                  aria-describedby={errors.district ? 'district-error' : undefined}
                  className={select(errors.district)}
                >
                  <option value="">{division ? 'Choose…' : 'Division first'}</option>
                  {division?.districts.map((d) => (
                    <option key={d.name} value={d.name}>
                      {d.name}
                    </option>
                  ))}
                </select>
              </Field>
              <div className="sm:col-span-2">
                <Field label="Upazila / city thana" id="upazila" error={errors.upazila}>
                  <select id="upazila" value={form.upazila} disabled={!district} onChange={onInput('upazila')} className={select(errors.upazila)}>
                    <option value="">{district ? 'Not listed' : 'District first'}</option>
                    {district?.thanas?.length > 0 && (
                      <optgroup label={`City areas (thanas) · ${district.thanas.length}`}>
                        {district.thanas.map((u) => (
                          <option key={`t-${u.name}`} value={u.name}>
                            {u.name}
                          </option>
                        ))}
                      </optgroup>
                    )}
                    {district && (
                      <optgroup label={`Upazilas · ${district.upazilas.length}`}>
                        {district.upazilas.map((u) => (
                          <option key={u.name} value={u.name}>
                            {u.name}
                          </option>
                        ))}
                      </optgroup>
                    )}
                  </select>
                </Field>
              </div>
            </div>
            <p className="-mt-2 text-xs text-ink/55">
              {district?.thanas?.length ? `${district.name} city areas (e.g. ${district.thanas.slice(0, 2).map((t) => t.name).join(', ')}) are listed first, then the upazilas.` : 'Choose the upazila, or leave it empty if yours is not listed.'}
            </p>

            <div className="grid grid-cols-1 gap-4 min-[420px]:grid-cols-[minmax(0,1fr)_120px]">
              <Field label="Area (optional)" id="area" error={errors.area}>
                <input
                  id="area"
                  maxLength={100}
                  placeholder="Neighbourhood or village"
                  value={form.area}
                  onChange={onInput('area')}
                  className={inputClass(errors.area)}
                />
              </Field>
              <Field label="Postal code" id="postal_code" error={errors.postal_code}>
                <input
                  id="postal_code"
                  inputMode="numeric"
                  maxLength={4}
                  placeholder="1209"
                  value={form.postal_code}
                  onChange={onInput('postal_code')}
                  className={inputClass(errors.postal_code)}
                />
              </Field>
            </div>
            <Field label="Street address" id="street_address" error={errors.street_address}>
              <input
                id="street_address"
                maxLength={255}
                placeholder="House 12, Road 27"
                value={form.street_address}
                onChange={onInput('street_address')}
                aria-invalid={!!errors.street_address}
                aria-describedby={errors.street_address ? 'street_address-error' : undefined}
                className={inputClass(errors.street_address)}
              />
            </Field>
          </fieldset>

          <section aria-labelledby="map-heading" className="space-y-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <h3 id="map-heading" className="text-sm font-semibold text-ink">
                Location on the map <span className="font-normal text-ink/55">(optional)</span>
              </h3>
              <div className="flex flex-wrap gap-x-3 gap-y-1 text-xs font-semibold">
                <button type="button" onClick={useMyLocation} className="text-forest hover:underline">
                  Use my current location
                </button>
                <button
                  type="button"
                  onClick={() => findOnMap(true)}
                  disabled={!form.district || lookup.state === 'searching'}
                  className="text-forest hover:underline disabled:text-ink/35 disabled:no-underline"
                >
                  Find my address on the map
                </button>
                <button
                  type="button"
                  onClick={fillFromPin}
                  disabled={!point || lookup.state === 'loading'}
                  className="text-forest hover:underline disabled:text-ink/35 disabled:no-underline"
                >
                  Fill address from pin
                </button>
              </div>
            </div>
            {/* Mounted only while open: Leaflet must measure a visible container. */}
            {open && <LocationPicker value={point} onChange={pick} focus={focus} />}
            <p className="text-xs text-ink/55">Type your address and the pin moves there, or click the map to choose the spot: the address fills in from it. Drag the pin to the exact gate or door.</p>
            {lookup.message && (
              <p role="status" className={`rounded-lg px-3 py-2 text-xs ${lookup.state === 'error' ? 'bg-red-50 text-red-800' : 'bg-sage-100 text-forest'}`}>
                {lookup.message}
              </p>
            )}
            <div className="grid grid-cols-1 gap-4 min-[380px]:grid-cols-2">
              <Field label="Latitude" id="latitude" error={errors.latitude}>
                <input
                  id="latitude"
                  inputMode="decimal"
                  placeholder="23.7461"
                  value={form.latitude}
                  onChange={onInput('latitude')}
                  className={inputClass(errors.latitude)}
                />
              </Field>
              <Field label="Longitude" id="longitude" error={errors.longitude}>
                <input
                  id="longitude"
                  inputMode="decimal"
                  placeholder="90.3742"
                  value={form.longitude}
                  onChange={onInput('longitude')}
                  className={inputClass(errors.longitude)}
                />
              </Field>
            </div>
            {point && (
              <button
                type="button"
                onClick={() => {
                  pinSource.current = null
                  setForm((f) => ({ ...f, latitude: '', longitude: '' }))
                }}
                className="text-xs font-semibold text-red-700 hover:underline"
              >
                Clear location
              </button>
            )}
          </section>

          {!address?.is_default && !isFirst && (
            <label className="flex items-center gap-3 text-sm">
              <input type="checkbox" checked={form.is_default} onChange={onInput('is_default')} className="h-4 w-4 rounded accent-forest" />
              Use as my default pickup address
            </label>
          )}
          {isFirst && !address && <p className="text-xs text-ink/55">Your first address becomes your default pickup address.</p>}
        </div>

        <footer className="flex flex-wrap justify-end gap-3 border-t border-ink/10 px-4 py-4 sm:px-6">
          <button type="button" onClick={onClose} disabled={busy} className="btn-outline px-5 py-2.5 text-sm">
            Cancel
          </button>
          <button type="submit" disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:pointer-events-none disabled:opacity-70">
            {busy && <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />}
            {busy ? 'Saving…' : address ? 'Save changes' : 'Save address'}
          </button>
        </footer>
      </form>
    </dialog>
  )
}
