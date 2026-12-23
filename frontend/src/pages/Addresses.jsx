import { useCallback, useEffect, useState } from 'react'
import { deleteAddress, isDemoMode, listAddresses, setDefaultAddress } from '../api'
import { FormError } from '../components/AuthLayout'
import AddressForm, { ADDRESS_TYPES } from '../components/addresses/AddressForm'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import AddressesMap from '../components/map/AddressesMap'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'

const typeLabel = (t) => ADDRESS_TYPES.find((x) => x.value === t)?.label ?? 'Address'
const title = (a) => a.label || typeLabel(a.address_type)

function AddressCard({ address, selected, onSelect, onEdit, onDefault, onDelete, busy }) {
  const hasPin = address.latitude != null
  return (
    <li>
      <article
        className={`${panel} p-4 transition ${selected ? 'ring-2 ring-forest/60' : 'hover:ring-forest/25'}`}
        aria-current={selected ? 'true' : undefined}
      >
        <button type="button" onClick={() => onSelect(address.id)} className="block w-full text-left" aria-label={`Show ${title(address)} on the map`}>
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
              <h3 className="flex flex-wrap items-center gap-2 font-semibold text-ink">
                {title(address)}
                {address.label && <span className="rounded-full bg-ink/[0.06] px-2 py-0.5 text-[11px] font-medium text-ink/70">{typeLabel(address.address_type)}</span>}
              </h3>
              <p className="mt-1 text-sm leading-relaxed text-ink/75">{address.formatted_address}</p>
              {!hasPin && <p className="mt-0.5 text-xs text-ink/55">No map pin yet</p>}
            </div>
            {address.is_default && <span className="shrink-0 rounded-full bg-forest px-2.5 py-1 text-[11px] font-semibold text-white">Default</span>}
          </div>
        </button>
        <div className="mt-3 flex flex-wrap gap-1 border-t border-ink/10 pt-3 text-xs font-semibold">
          <button type="button" onClick={() => onEdit(address)} className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100">
            Edit
          </button>
          {!address.is_default && (
            <button type="button" onClick={() => onDefault(address)} disabled={busy} className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100 disabled:opacity-50">
              Set as default
            </button>
          )}
          <button type="button" onClick={() => onDelete(address)} className="ml-auto rounded-lg px-2.5 py-1.5 text-red-700 hover:bg-red-50">
            Delete
          </button>
        </div>
      </article>
    </li>
  )
}

export default function Addresses() {
  const toast = useToast()
  const [addresses, setAddresses] = useState(null)
  const [meta, setMeta] = useState({ count: 0, max: 10 })
  const [loadError, setLoadError] = useState('')
  const [selectedId, setSelectedId] = useState(null)
  const [editing, setEditing] = useState(undefined) // undefined: closed, null: new, object: edit
  const [deleting, setDeleting] = useState(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(async () => {
    try {
      const { data, meta } = await listAddresses()
      setAddresses(data)
      setMeta(meta)
      setLoadError('')
    } catch (err) {
      setLoadError(err.message)
    }
  }, [])

  useEffect(() => {
    if (!isDemoMode) load()
  }, [load])

  const saved = async (address, isNew) => {
    setEditing(undefined)
    toast(isNew ? 'Address saved' : 'Address updated')
    await load()
    setSelectedId(address.id)
  }

  const makeDefault = async (address) => {
    setBusy(true)
    try {
      await setDefaultAddress(address.id)
      toast(`${title(address)} is now your default address`)
      await load()
    } catch (err) {
      toast(err.message, 'error')
    } finally {
      setBusy(false)
    }
  }

  const confirmDelete = async () => {
    setBusy(true)
    try {
      await deleteAddress(deleting.id)
      toast('Address deleted')
      setDeleting(null)
      if (selectedId === deleting.id) setSelectedId(null)
      await load()
    } catch (err) {
      // 409: still used by an active pickup.
      toast(err.message, 'error')
      setDeleting(null)
    } finally {
      setBusy(false)
    }
  }

  const full = addresses && meta.count >= meta.max

  return (
    <DashboardShell active="My Addresses">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-serif text-4xl text-forest">My addresses</h1>
          <p className="mt-1 text-sm text-ink/70">Where collection agents pick up your waste. Your default is used for new pickups.</p>
        </div>
        {addresses && (
          <div className="flex items-center gap-3">
            <span className="text-xs text-ink/55">
              {meta.count} of {meta.max} saved
            </span>
            <button type="button" onClick={() => setEditing(null)} disabled={full} className="btn-primary px-5 py-2.5 text-sm disabled:pointer-events-none disabled:opacity-50">
              Add address
            </button>
          </div>
        )}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>
          Saving addresses needs the EcoCycle API. Set <code className="rounded bg-ink/[0.06] px-1">VITE_API_URL</code> in <code className="rounded bg-ink/[0.06] px-1">frontend/.env</code> and restart the dev server.
        </p>
      ) : loadError ? (
        <FormError message={`We couldn't load your addresses. ${loadError}`} />
      ) : !addresses ? (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,400px)_minmax(0,1fr)]" aria-busy="true" aria-label="Loading addresses">
          <div className="space-y-3">
            {[0, 1].map((i) => (
              <div key={i} className={`${panel} h-[140px] animate-pulse`} />
            ))}
          </div>
          <div className={`${panel} h-[520px] animate-pulse`} />
        </div>
      ) : addresses.length === 0 ? (
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <span className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-sage-100 text-forest">
            <DIcon name="pin" className="h-7 w-7" />
          </span>
          <h2 className="mt-4 font-serif text-2xl text-forest">Add your first address</h2>
          <p className="mt-2 text-sm text-ink/70">Save your home or office so pickups can be booked in one tap. It becomes your default pickup address.</p>
          <button type="button" onClick={() => setEditing(null)} className="btn-primary mt-6 px-6 py-2.5 text-sm">
            Add address
          </button>
        </section>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,400px)_minmax(0,1fr)]">
          <ul className="space-y-3" aria-label="Saved addresses">
            {addresses.map((a) => (
              <AddressCard
                key={a.id}
                address={a}
                selected={a.id === selectedId}
                onSelect={setSelectedId}
                onEdit={setEditing}
                onDefault={makeDefault}
                onDelete={setDeleting}
                busy={busy}
              />
            ))}
          </ul>
          <section className={`${panel} relative h-[420px] overflow-hidden lg:sticky lg:top-[96px] lg:h-[calc(100vh-130px)]`} aria-label="Map of your addresses">
            <AddressesMap addresses={addresses} selectedId={selectedId} onSelect={setSelectedId} />
            {addresses.every((a) => a.latitude == null) && (
              <p className="pointer-events-none absolute inset-x-4 bottom-4 z-[500] rounded-xl bg-white/95 p-3 text-center text-sm text-ink/75 shadow">
                None of your addresses has a map pin yet. Edit one to place it on the map.
              </p>
            )}
          </section>
        </div>
      )}

      <AddressForm
        open={editing !== undefined}
        address={editing ?? null}
        isFirst={(addresses?.length ?? 0) === 0}
        onClose={() => setEditing(undefined)}
        onSaved={saved}
      />

      <ConfirmDialog
        open={!!deleting}
        title="Delete this address?"
        confirmLabel="Delete address"
        danger
        busy={busy}
        onCancel={() => setDeleting(null)}
        onConfirm={confirmDelete}
      >
        {deleting && (
          <>
            <strong className="text-ink">{title(deleting)}</strong>, {deleting.formatted_address}.
            {deleting.is_default && ' It’s your default address, so your most recently updated address will become the default.'} Past pickups keep this address in their history.
          </>
        )}
      </ConfirmDialog>
    </DashboardShell>
  )
}
