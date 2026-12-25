import { useEffect, useId, useRef } from 'react'

/**
 * Modal confirmation built on <dialog>: focus is trapped and Escape cancels.
 * `danger` styles the confirm button for destructive actions.
 */
export default function ConfirmDialog({ open, title, children, confirmLabel, cancelLabel = 'Cancel', onConfirm, onCancel, busy = false, danger = false }) {
  const ref = useRef(null)
  // One id per dialog: several dialogs on a page must not share a title id.
  const titleId = useId()

  useEffect(() => {
    const dialog = ref.current
    if (!dialog) return
    if (open && !dialog.open) dialog.showModal()
    if (!open && dialog.open) dialog.close()
  }, [open])

  return (
    <dialog
      ref={ref}
      onCancel={(e) => {
        e.preventDefault()
        if (!busy) onCancel()
      }}
      className="w-[min(92vw,420px)] rounded-2xl bg-[#FBFAF5] p-0 text-ink shadow-2xl backdrop:bg-ink/40 backdrop:backdrop-blur-sm"
      aria-labelledby={titleId}
    >
      <div className="p-6">
        <h2 id={titleId} className="font-serif text-2xl text-forest">
          {title}
        </h2>
        <div className="mt-2 text-sm leading-relaxed text-ink/75">{children}</div>
        <div className="mt-6 flex justify-end gap-3">
          <button type="button" onClick={onCancel} disabled={busy} className="btn-outline px-5 py-2.5 text-sm">
            {cancelLabel}
          </button>
          <button
            type="button"
            onClick={onConfirm}
            disabled={busy}
            className={`rounded-full px-5 py-2.5 text-sm font-semibold text-white transition disabled:opacity-60 ${
              danger ? 'bg-red-700 hover:bg-red-800' : 'bg-forest hover:bg-forest-700'
            }`}
          >
            {busy ? 'Working…' : confirmLabel}
          </button>
        </div>
      </div>
    </dialog>
  )
}
