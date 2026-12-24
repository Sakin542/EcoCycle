import { useCallback, useEffect, useState } from 'react'
import {
  cancelRecurringPickup,
  createRecurringPickup,
  isDemoMode,
  listAddresses,
  listPickupSlots,
  listRecurringPickups,
  listWasteCategories,
  pauseRecurringPickup,
  resumeRecurringPickup,
  updateRecurringPickup,
} from '../api'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { Badge, errorText, isoDate, REQUEST_TYPES, UNITS, WEEKDAYS } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

const RECURRENCE = [
  ['daily', 'Every day'],
  ['weekly', 'Every week'],
  ['biweekly', 'Every two weeks'],
  ['monthly', 'Every month'],
  ['custom', 'Every few days (custom)'],
]

const blank = () => ({
  address_id: '',
  waste_category_id: '',
  request_type: 'regular_household',
  estimated_quantity: '',
  quantity_unit: 'kg',
  notes: '',
  recurrence_type: 'weekly',
  recurrence_interval: 1,
  preferred_weekday: 6,
  preferred_day_of_month: 1,
  preferred_time_slot_id: '',
  start_date: isoDate(1),
  end_date: '',
})

function ScheduleForm({ initial, addresses, categories, slots, onSaved, onCancel }) {
  const toast = useToast()
  const [form, setForm] = useState(initial)
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const t = form.recurrence_type

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError('')
    const body = {
      ...form,
      address_id: Number(form.address_id),
      waste_category_id: Number(form.waste_category_id),
      preferred_time_slot_id: Number(form.preferred_time_slot_id),
      estimated_quantity: form.estimated_quantity ? Number(form.estimated_quantity) : null,
      recurrence_interval: t === 'custom' || t === 'daily' ? Number(form.recurrence_interval) : 1,
      preferred_weekday: ['weekly', 'biweekly'].includes(t) ? Number(form.preferred_weekday) : null,
      preferred_day_of_month: t === 'monthly' ? Number(form.preferred_day_of_month) : null,
      end_date: form.end_date || null,
      notes: form.notes || null,
    }
    try {
      const saved = initial.id ? await updateRecurringPickup(initial.id, body) : await createRecurringPickup(body)
      toast(initial.id ? 'Recurring pickup updated' : 'Recurring pickup created')
      onSaved(saved)
    } catch (err) {
      setErrors(err.fields || {})
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className={`${panel} space-y-4 p-5 sm:p-6`} aria-label={initial.id ? 'Edit recurring pickup' : 'New recurring pickup'}>
      <h2 className="font-serif text-2xl text-forest">{initial.id ? 'Edit recurring pickup' : 'New recurring pickup'}</h2>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Address" id="rp-address" error={errors.address_id}>
          <select id="rp-address" value={form.address_id} onChange={set('address_id')} className={inputClass(errors.address_id)}>
            <option value="">Choose…</option>
            {addresses.map((a) => (
              <option key={a.id} value={a.id}>
                {a.display_label} · {a.formatted_address}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Waste category" id="rp-cat" error={errors.waste_category_id}>
          <select id="rp-cat" value={form.waste_category_id} onChange={set('waste_category_id')} className={inputClass(errors.waste_category_id)}>
            <option value="">Choose…</option>
            {categories.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Type" id="rp-type" error={errors.request_type}>
          <select id="rp-type" value={form.request_type} onChange={set('request_type')} className={inputClass(errors.request_type)}>
            {REQUEST_TYPES.filter(([v]) => v !== 'report_cleanup').map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </Field>
        <div className="grid grid-cols-[1fr_auto] gap-3">
          <Field label="Usual quantity" id="rp-qty" error={errors.estimated_quantity}>
            <input id="rp-qty" type="number" min="0.1" step="0.1" value={form.estimated_quantity} onChange={set('estimated_quantity')} className={inputClass(errors.estimated_quantity)} />
          </Field>
          <Field label="Unit" id="rp-unit">
            <select id="rp-unit" value={form.quantity_unit} onChange={set('quantity_unit')} className={inputClass()}>
              {UNITS.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
          </Field>
        </div>
      </div>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <Field label="Repeats" id="rp-rec" error={errors.recurrence_type}>
          <select id="rp-rec" value={t} onChange={set('recurrence_type')} className={inputClass(errors.recurrence_type)}>
            {RECURRENCE.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </Field>
        {['weekly', 'biweekly'].includes(t) && (
          <Field label="On" id="rp-day" error={errors.preferred_weekday}>
            <select id="rp-day" value={form.preferred_weekday} onChange={set('preferred_weekday')} className={inputClass(errors.preferred_weekday)}>
              {WEEKDAYS.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
          </Field>
        )}
        {t === 'monthly' && (
          <Field label="Day of month" id="rp-dom" error={errors.preferred_day_of_month} hint="1–28">
            <input id="rp-dom" type="number" min="1" max="28" value={form.preferred_day_of_month} onChange={set('preferred_day_of_month')} className={inputClass(errors.preferred_day_of_month)} />
          </Field>
        )}
        {(t === 'custom' || t === 'daily') && (
          <Field label={t === 'custom' ? 'Every … days' : 'Every … day(s)'} id="rp-int" error={errors.recurrence_interval}>
            <input id="rp-int" type="number" min="1" max="90" value={form.recurrence_interval} onChange={set('recurrence_interval')} className={inputClass(errors.recurrence_interval)} />
          </Field>
        )}
        <Field label="Time slot" id="rp-slot" error={errors.preferred_time_slot_id}>
          <select id="rp-slot" value={form.preferred_time_slot_id} onChange={set('preferred_time_slot_id')} className={inputClass(errors.preferred_time_slot_id)}>
            <option value="">Choose…</option>
            {slots.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name} {s.window}
              </option>
            ))}
          </select>
        </Field>
      </div>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Start date" id="rp-start" error={errors.start_date}>
          <input id="rp-start" type="date" min={isoDate(0)} value={form.start_date} onChange={set('start_date')} className={inputClass(errors.start_date)} />
        </Field>
        <Field label="End date (optional)" id="rp-end" error={errors.end_date}>
          <input id="rp-end" type="date" min={form.start_date} value={form.end_date} onChange={set('end_date')} className={inputClass(errors.end_date)} />
        </Field>
      </div>
      <Field label="Instructions for the collector" id="rp-notes" error={errors.notes}>
        <textarea id="rp-notes" value={form.notes} onChange={set('notes')} maxLength={1000} className={`${inputClass(errors.notes)} min-h-[60px]`} />
      </Field>
      <FormError message={error} />
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Saving…' : initial.id ? 'Save changes' : 'Create schedule'}
        </button>
      </div>
      <p className="text-xs text-ink/55">Each pickup is booked a few days ahead. If the slot is full or it is a holiday, we try another slot that day or skip it and tell you.</p>
    </form>
  )
}

/** /dashboard/recurring-pickups */
export default function RecurringPickups() {
  const toast = useToast()
  const [schedules, setSchedules] = useState(null)
  const [addresses, setAddresses] = useState([])
  const [categories, setCategories] = useState([])
  const [slots, setSlots] = useState([])
  const [editing, setEditing] = useState(null) // null | blank() | schedule form
  const [cancelling, setCancelling] = useState(null)
  const [error, setError] = useState('')

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'])
  const load = useCallback(() => {
    listRecurringPickups()
      .then(setSchedules)
      .catch((e) => setError(e.message))
  }, [])

  useEffect(() => {
    if (isDemoMode) return
    load()
    listAddresses().then(({ data }) => setAddresses(data)).catch(() => {})
    listWasteCategories({ per_page: 50 }).then(({ data }) => setCategories(data)).catch(() => {})
    listPickupSlots().then(setSlots).catch(() => {})
  }, [load, liveV])

  const act = async (fn, message) => {
    try {
      await fn()
      toast(message)
      load()
    } catch (err) {
      toast(errorText(err), 'error')
    }
  }

  const toForm = (s) => ({
    ...blank(),
    id: s.id,
    address_id: String(s.address?.id ?? ''),
    waste_category_id: String(s.category?.id ?? ''),
    request_type: s.request_type,
    estimated_quantity: s.estimated_quantity ?? '',
    quantity_unit: s.quantity_unit ?? 'kg',
    notes: s.notes ?? '',
    recurrence_type: s.recurrence_type,
    recurrence_interval: s.recurrence_interval,
    preferred_weekday: s.preferred_weekday ?? 6,
    preferred_day_of_month: s.preferred_day_of_month ?? 1,
    preferred_time_slot_id: String(s.time_slot?.id ?? ''),
    start_date: s.start_date,
    end_date: s.end_date ?? '',
  })

  const describe = (s) => {
    const day = WEEKDAYS.find(([v]) => v === s.preferred_weekday)?.[1]
    if (s.recurrence_type === 'weekly') return `Every ${day}`
    if (s.recurrence_type === 'biweekly') return `Every other ${day}`
    if (s.recurrence_type === 'monthly') return `Monthly on day ${s.preferred_day_of_month}`
    if (s.recurrence_type === 'custom') return `Every ${s.recurrence_interval} days`
    return s.recurrence_interval > 1 ? `Every ${s.recurrence_interval} days` : 'Every day'
  }

  return (
    <DashboardShell active="Recurring Pickups">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Recurring pickups</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Set a regular schedule once and we book each pickup for you, a few days ahead.</p>
        </div>
        {!editing && (
          <button type="button" onClick={() => setEditing(blank())} className="btn-primary px-5 py-2.5 text-sm">
            New recurring pickup
          </button>
        )}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Recurring pickups need the EcoCycle API.</p>
      ) : (
        <div className="space-y-5">
          {editing && (
            <ScheduleForm
              key={editing.id ?? 'new'}
              initial={editing}
              addresses={addresses}
              categories={categories}
              slots={slots}
              onCancel={() => setEditing(null)}
              onSaved={() => {
                setEditing(null)
                load()
              }}
            />
          )}
          {error ? (
            <FormError message={error} />
          ) : !schedules ? (
            <div className={`${panel} h-40 animate-pulse`} />
          ) : schedules.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No recurring pickups yet.</p>
          ) : (
            <ul className="grid grid-cols-1 gap-4 md:grid-cols-2">
              {schedules.map((s) => (
                <li key={s.id} className={`${panel} space-y-3 p-5`}>
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="font-serif text-xl text-forest">{describe(s)}</p>
                      <p className="text-sm text-ink/70">
                        {s.time_slot?.name} {s.time_slot?.window} · {s.category?.name}
                      </p>
                    </div>
                    <Badge status={s.status === 'active' ? 'scheduled' : s.status === 'paused' ? 'pending' : 'cancelled'} label={s.status_label} />
                  </div>
                  <p className="text-xs text-ink/60">{s.address?.formatted_address}</p>
                  <p className="text-sm text-ink/75">
                    {s.next_scheduled_at ? (
                      <>
                        Next pickup: <span className="font-semibold">{formatDate(s.next_scheduled_at)}</span>
                      </>
                    ) : (
                      'No more pickups scheduled.'
                    )}
                    <span className="block text-xs text-ink/55">
                      From {formatDate(s.start_date)}
                      {s.end_date ? ` until ${formatDate(s.end_date)}` : ''}
                    </span>
                  </p>
                  {['active', 'paused'].includes(s.status) && (
                    <div className="flex flex-wrap gap-2 border-t border-ink/10 pt-3">
                      {s.status === 'active' ? (
                        <button type="button" onClick={() => act(() => pauseRecurringPickup(s.id), 'Paused')} className="btn-outline px-4 py-1.5 text-xs">
                          Pause
                        </button>
                      ) : (
                        <button type="button" onClick={() => act(() => resumeRecurringPickup(s.id), 'Resumed')} className="btn-primary px-4 py-1.5 text-xs">
                          Resume
                        </button>
                      )}
                      <button type="button" onClick={() => setEditing(toForm(s))} className="btn-outline px-4 py-1.5 text-xs">
                        Edit
                      </button>
                      <button type="button" onClick={() => setCancelling(s)} className="rounded-full px-4 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50">
                        Cancel
                      </button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}

      <ConfirmDialog
        open={!!cancelling}
        title="Cancel this recurring pickup?"
        confirmLabel="Cancel schedule"
        danger
        onConfirm={async () => {
          await act(() => cancelRecurringPickup(cancelling.id), 'Recurring pickup cancelled')
          setCancelling(null)
        }}
        onCancel={() => setCancelling(null)}
      >
        No new pickups will be booked. Pickups already booked stay as they are.
      </ConfirmDialog>
    </DashboardShell>
  )
}
