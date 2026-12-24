import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { cancelCollectionRequest, getCollection, isDemoMode, updateCollectionRequest } from '../api'
import { FormError } from '../components/AuthLayout'
import { Badge, CollectionProgress, CollectionTimeline, errorText, SlotPicker } from '../components/collection/collectionKit'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import ReportsMap from '../components/reports/ReportsMap'
import PickupTracking from '../components/routes/PickupTracking'
import { formatDate } from '../components/reports/reportKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { useLiveVersion } from '../live'

function Card({ title, children }) {
  return (
    <section className={`${panel} p-5`}>
      <h2 className="mb-3 font-serif text-xl text-forest">{title}</h2>
      {children}
    </section>
  )
}

/** /dashboard/collections/:id — one of the resident's own pickups. */
export default function CollectionDetail() {
  const { id } = useParams()
  const toast = useToast()
  const [c, setC] = useState(null)
  const [error, setError] = useState(null)
  const [moving, setMoving] = useState(false)
  const [date, setDate] = useState('')
  const [slot, setSlot] = useState(null)
  const [moveError, setMoveError] = useState('')
  const [cancelling, setCancelling] = useState(false)
  const [busy, setBusy] = useState(false)

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['pickups'], { id })
  const load = useCallback(() => {
    getCollection(id)
      .then((d) => {
        setC(d)
        setError(null)
      })
      .catch(setError)
  }, [id])
  useEffect(() => {
    if (!isDemoMode) load()
  }, [load, liveV])

  const move = async () => {
    setBusy(true)
    setMoveError('')
    try {
      await updateCollectionRequest(c.id, { requested_date: date, pickup_time_slot_id: slot })
      toast('Pickup moved')
      setMoving(false)
      load()
    } catch (err) {
      setMoveError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  const cancel = async () => {
    setBusy(true)
    try {
      await cancelCollectionRequest(c.id)
      toast('Pickup cancelled')
      setCancelling(false)
      load()
    } catch (err) {
      toast(errorText(err), 'error')
      setCancelling(false)
    } finally {
      setBusy(false)
    }
  }

  const runs = c?.collections ?? []
  const last = runs[runs.length - 1]

  return (
    <DashboardShell active="Collection History">
      <Link to="/dashboard/collection-history" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        Collection history
      </Link>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Pickups need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error.status === 404 ? 'This pickup was not found.' : error.message} />
      ) : !c ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
          <div className={`space-y-5 ${fillColumn}`}>
            <header className={`${panel} space-y-4 p-5 sm:p-6`}>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-semibold tracking-wide text-ink/50">{c.request_code}</p>
                  <h1 className="mt-1 font-serif text-3xl text-forest">{c.request_type_label}</h1>
                  <p className="mt-1 text-sm text-ink/60">Requested {formatDate(c.created_at, true)}</p>
                </div>
                <Badge status={c.status} label={c.status_label} />
              </div>
              <CollectionProgress request={c} />
              <dl className="grid grid-cols-1 gap-4 border-t border-ink/10 pt-4 text-sm sm:grid-cols-3">
                {[
                  ['Category', [c.category?.name, c.item?.name].filter(Boolean).join(' · ') || '—'],
                  ['Pickup', `${formatDate(c.requested_date)}${c.time_slot ? ` · ${c.time_slot.name} ${c.time_slot.window}` : ''}`],
                  ['Estimated', c.estimated_quantity != null ? `${c.estimated_quantity} ${c.quantity_unit}` : 'Not given'],
                ].map(([k, v]) => (
                  <div key={k}>
                    <dt className="text-xs text-ink/55">{k}</dt>
                    <dd className="mt-1 font-medium text-ink">{v}</dd>
                  </div>
                ))}
              </dl>
              {c.waste_description && <p className="whitespace-pre-line text-sm text-ink/80">{c.waste_description}</p>}
              {c.special_instructions && <p className="rounded-xl bg-white/70 p-3 text-sm text-ink/80 ring-1 ring-ink/[0.06]">Instructions: {c.special_instructions}</p>}
              {(c.can.edit || c.can.cancel) && (
                <div className="flex flex-wrap gap-2 border-t border-ink/10 pt-4">
                  {c.can.edit && (
                    <button
                      type="button"
                      onClick={() => {
                        setDate(c.requested_date)
                        setSlot(c.time_slot?.id ?? null)
                        setMoving((m) => !m)
                      }}
                      className="btn-outline px-4 py-2 text-xs"
                    >
                      Change date or time
                    </button>
                  )}
                  {c.can.cancel && (
                    <button type="button" onClick={() => setCancelling(true)} className="rounded-full px-4 py-2 text-xs font-semibold text-red-700 hover:bg-red-50">
                      Cancel pickup
                    </button>
                  )}
                </div>
              )}
              {moving && (
                <div className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10">
                  <SlotPicker date={date} onDate={(d) => (setDate(d), setSlot(null))} slotId={slot} onSlot={setSlot} addressId={c.address?.id} ignoreRequestId={c.id} error={moveError} label="New date" />
                  <button type="button" disabled={busy || !slot} onClick={move} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
                    {busy ? 'Saving…' : 'Move pickup'}
                  </button>
                </div>
              )}
            </header>
            <PickupTracking requestId={c.id} status={c.status} />

            <Card title="Collection">
              {!last ? (
                <p className="text-sm text-ink/60">No collector has been assigned yet.</p>
              ) : (
                <div className="space-y-4">
                  {runs.map((run, i) => (
                    <div key={run.id} className={`space-y-2 ${i > 0 ? 'border-t border-ink/10 pt-4' : ''}`}>
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-sm font-semibold text-ink">
                          {runs.length > 1 ? `Visit ${i + 1}` : 'Visit'} · {formatDate(run.scheduled_date)} {run.time_slot?.window}
                        </p>
                        <Badge status={run.status} label={run.status_label} />
                      </div>
                      <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
                        <div>
                          <dt className="text-xs text-ink/55">Collector</dt>
                          <dd className="font-medium">{run.collector?.name ?? '—'}</dd>
                        </div>
                        <div>
                          <dt className="text-xs text-ink/55">Vehicle</dt>
                          <dd className="font-medium">{run.vehicle ? `${run.vehicle.vehicle_code} (${run.vehicle.vehicle_type})` : '—'}</dd>
                        </div>
                        <div>
                          <dt className="text-xs text-ink/55">Collected</dt>
                          <dd className="font-medium">
                            {run.actual_weight != null ? `${run.actual_weight} kg` : run.actual_quantity != null ? `${run.actual_quantity} ${c.quantity_unit}` : '—'}
                            {run.actual_collection_date && <span className="block text-xs font-normal text-ink/55">{formatDate(run.actual_collection_date, true)}</span>}
                          </dd>
                        </div>
                      </dl>
                      {run.notes && <p className="text-sm text-ink/75">Collector's note: {run.notes}</p>}
                      {run.failure_reason && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{run.failure_reason}</p>}
                      {run.proof_image_url && (
                        <a href={run.proof_image_url} target="_blank" rel="noreferrer" className="inline-block">
                          <img src={run.proof_image_url} alt="Collection evidence" className="h-32 rounded-xl object-cover ring-1 ring-ink/10" />
                        </a>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </Card>

            {c.missed_pickup_reports?.length > 0 && (
              <Card title="Missed pickup reports">
                <ul className="space-y-2">
                  {c.missed_pickup_reports.map((m) => (
                    <li key={m.id} className="rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/10">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-semibold">{m.reason_label}</span>
                        <Badge status={m.status} label={m.status_label} />
                      </div>
                      <p className="mt-1 text-xs text-ink/55">Reported {formatDate(m.reported_at, true)}</p>
                      {m.resolution_notes && <p className="mt-1 text-ink/80">{m.resolution_notes}</p>}
                    </li>
                  ))}
                </ul>
              </Card>
            )}
          </div>

          <aside className="space-y-5">
            {c.address && (
              <section className={`${panel} overflow-hidden`} aria-label="Address">
                {c.address.latitude != null && (
                  <div className="h-[200px]">
                    <ReportsMap reports={[{ id: c.id, latitude: c.address.latitude, longitude: c.address.longitude, reference_number: c.request_code, title: c.address.label }]} />
                  </div>
                )}
                <p className="p-4 text-sm text-ink/80">
                  <span className="block font-semibold">{c.address.label}</span>
                  {c.address.formatted_address}
                </p>
              </section>
            )}
            <Card title="Updates">
              <CollectionTimeline history={c.status_history} />
            </Card>
            {c.notifications?.length > 0 && (
              <Card title="Notifications">
                <ul className="space-y-2 text-sm">
                  {c.notifications.map((n) => (
                    <li key={n.id}>
                      <p className="font-semibold text-ink">{n.title}</p>
                      <p className="text-xs text-ink/55">{formatDate(n.created_at, true)}</p>
                    </li>
                  ))}
                </ul>
              </Card>
            )}
            {['scheduled', 'assigned', 'in_progress', 'missed', 'completed', 'partially_completed'].includes(c.status) && (
              <Link to={`/dashboard/missed-pickups?request=${c.id}`} className="btn-outline block px-4 py-2 text-center text-xs">
                Report a missed pickup
              </Link>
            )}
          </aside>
        </div>
      )}

      <ConfirmDialog open={cancelling} title="Cancel this pickup?" confirmLabel="Cancel pickup" danger busy={busy} onConfirm={cancel} onCancel={() => setCancelling(false)}>
        The pickup stays in your history as cancelled.
      </ConfirmDialog>
    </DashboardShell>
  )
}
