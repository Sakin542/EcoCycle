import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, myBinReports } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import { fmtWhen } from '../components/bins/binKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

const RESULT = {
  waiting: { icon: '⏳', tone: 'bg-ink/[0.06] text-ink/75' },
  confirmed: { icon: '✓', tone: 'bg-[#E3EED8] text-[#2F6B2A]' },
  resolved: { icon: '✓✓', tone: 'bg-[#DCEBF0] text-[#1E5B6E]' },
  not_confirmed: { icon: '✕', tone: 'bg-[#F8E5CF] text-[#8A4B0F]' },
}

/** /dashboard/bin-reports (STEP 15): the resident's own bin reports and what came of them (live). */
export default function ResidentBinReports() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.report')
  const [page, setPage] = useState(1)
  const [rows, setRows] = useState(null)
  const [meta, setMeta] = useState(null)
  const [error, setError] = useState('')
  const version = useLiveVersion(['bin-reports'])

  const load = useCallback(() => {
    if (!can || isDemoMode) return
    myBinReports({ page, per_page: 20 })
      .then((r) => (setRows(r.data), setMeta(r.meta), setError('')))
      .catch((e) => setError(e.message))
  }, [can, page])
  useEffect(() => {
    load()
  }, [load, version])

  return (
    <DashboardShell active="My Bin Reports">
      <div className="mx-auto max-w-3xl space-y-3">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">My bin reports</h1>
            <p className="text-sm text-ink/70">What you reported, and what the collectors found. This page updates by itself.</p>
          </div>
          <Link to="/dashboard/bins" className="btn-primary px-4 py-2 text-sm">
            Report a bin
          </Link>
        </div>
        {!can ? (
          <p className={`${panel} p-8 text-center text-sm text-ink/70`}>This page is for residents.</p>
        ) : isDemoMode ? (
          <p className={`${panel} p-6 text-sm text-ink/75`}>Bin reports need the EcoCycle API.</p>
        ) : error ? (
          <FormError message={error} />
        ) : !rows ? (
          <div className={`${panel} h-[260px] animate-pulse`} aria-busy="true" />
        ) : rows.length === 0 ? (
          <div className={`${panel} p-8 text-center text-sm text-ink/65`}>
            <p>You have not reported a bin yet.</p>
            <Link to="/dashboard/bins" className="mt-2 inline-block font-semibold text-forest underline">
              Find a bin near you
            </Link>
          </div>
        ) : (
          <>
            <ul className="space-y-2">
              {rows.map((r) => {
                const tone = RESULT[r.result] ?? RESULT.waiting
                return (
                  <li key={r.id} className={`${panel} flex gap-3 p-4`}>
                    {r.photo_url ? <img src={r.photo_url} alt="" className="h-20 w-24 shrink-0 rounded-xl object-cover ring-1 ring-ink/10" /> : <div className="grid h-20 w-24 shrink-0 place-items-center rounded-xl bg-ink/[0.04] text-xs text-ink/45">No photo</div>}
                    <div className="min-w-0 flex-1 space-y-1">
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div className="min-w-0">
                          <p className="font-semibold text-forest">
                            {r.type_label} · {r.bin?.name || r.bin?.bin_code}
                          </p>
                          <p className="truncate text-xs text-ink/60">
                            {r.bin?.bin_code} · {r.bin?.location_text}
                          </p>
                        </div>
                        <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone.tone}`}>
                          <span aria-hidden="true">{tone.icon}</span>
                          {r.result_label}
                        </span>
                      </div>
                      {r.note && <p className="text-xs text-ink/70">“{r.note}”</p>}
                      {r.result_note && <p className="rounded-lg bg-ink/[0.04] px-2 py-1 text-xs text-ink/75">EcoCycle: {r.result_note}</p>}
                      <p className="text-[11px] text-ink/50">
                        Sent {fmtWhen(r.created_at)}
                        {r.people_reported > 1 ? ` · ${r.people_reported} people reported this` : ''}
                        {r.checked_at ? ` · checked ${fmtWhen(r.checked_at)}` : ''}
                      </p>
                    </div>
                  </li>
                )
              })}
            </ul>
            {meta?.pagination?.last_page > 1 && <Pager pagination={meta.pagination} onPage={setPage} />}
          </>
        )}
      </div>
    </DashboardShell>
  )
}
