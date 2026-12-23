import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { getWasteReportSummary, isDemoMode, listWasteReports } from '../../api'
import DIcon from '../dashboard/DashIcons'
import { formatDate, StatusBadge } from './reportKit'

const COUNTS = [
  ['Open', (s) => s.submitted + s.under_review + s.verified + s.assigned + s.in_progress],
  ['Resolved', (s) => s.resolved + s.closed],
  ['Total', (s) => s.total],
]

/** Dashboard card: report shortcuts, a status summary and the three latest reports. */
export default function WasteReportsPanel({ className = '' }) {
  const [summary, setSummary] = useState(null)
  const [recent, setRecent] = useState(null)

  useEffect(() => {
    if (isDemoMode) return
    getWasteReportSummary()
      .then(setSummary)
      .catch(() => setSummary(false))
    listWasteReports({ per_page: 3 })
      .then(({ data }) => setRecent(data))
      .catch(() => setRecent([]))
  }, [])

  if (isDemoMode || summary === false) return null

  return (
    <section
      id="reports"
      className={`scroll-mt-24 rounded-2xl bg-[#FBFAF5] p-5 shadow-card ring-1 ring-ink/[0.06] ${className}`}
      aria-labelledby="reports-title"
    >
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="reports-title" className="flex items-center gap-3 font-serif text-[22px] text-forest">
          <DIcon name="pin" className="h-6 w-6" />
          Waste Reports
        </h2>
        <div className="flex flex-wrap gap-2">
          <Link to="/dashboard/waste-reports" className="btn-outline px-4 py-1.5 text-xs">
            My reports
          </Link>
          <Link to="/dashboard/waste-reports/create" className="btn-primary px-4 py-1.5 text-xs">
            Report a problem
          </Link>
        </div>
      </div>

      <div className="mt-4 grid grid-cols-1 gap-5 md:grid-cols-[220px_minmax(0,1fr)]">
        <dl className="grid grid-cols-3 gap-2 md:grid-cols-1">
          {COUNTS.map(([label, count]) => (
            <div key={label} className="rounded-xl bg-sage-100/60 px-3 py-2">
              <dt className="text-xs text-ink/60">{label}</dt>
              <dd className="font-serif text-2xl leading-tight text-forest tabular-nums">{summary ? count(summary) : '–'}</dd>
            </div>
          ))}
        </dl>
        {!recent ? (
          <div className="h-32 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
        ) : recent.length === 0 ? (
          <p className="self-center text-sm text-ink/65">No reports yet. Spotted dumped or overflowing waste? Report it and follow its progress here.</p>
        ) : (
          <ul className="divide-y divide-ink/[0.07]">
            {recent.map((r) => (
              <li key={r.id}>
                <Link to={`/dashboard/waste-reports/${r.id}`} className="flex items-center gap-3 py-2.5 hover:text-forest">
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium text-ink">{r.title}</p>
                    <p className="text-xs text-ink/55">
                      {r.reference_number} · {formatDate(r.submitted_at)}
                    </p>
                  </div>
                  <StatusBadge status={r.status} label={r.status_label} />
                </Link>
              </li>
            ))}
          </ul>
        )}
      </div>
    </section>
  )
}
