import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { completeBinTask, failBinTask, isDemoMode, myBinTasks, startBinTask } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { PriorityBadge, TaskStatusBadge, useAlertLive } from '../components/bins/alertKit'
import { ConditionBadge, fmtWhen } from '../components/bins/binKit'
import { PhotoInput, firstError } from '../components/bins/monitorKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

function TaskCard({ task, onChanged }) {
  const toast = useToast()
  const [mode, setMode] = useState(null) // done | fail
  const [photo, setPhoto] = useState(null)
  const [weight, setWeight] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const b = task.bin
  const act = async (work, message) => {
    setBusy(true)
    setError('')
    try {
      await work()
      toast(message)
      setMode(null)
      onChanged()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  const active = task.can.complete
  return (
    <li className={`${panel} space-y-3 p-4 ${task.priority === 'urgent' ? 'ring-2 ring-red-300' : ''}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="flex flex-wrap items-center gap-2 text-xs">
            <span className="font-semibold text-ink/55">{task.task_code}</span>
            <PriorityBadge priority={task.priority} />
            <TaskStatusBadge status={task.status} label={task.status_label} />
          </p>
          <p className="mt-1 font-serif text-xl text-forest">{b?.name || b?.bin_code}</p>
          <p className="text-sm text-ink/65">
            {b?.bin_code} · {b?.location_text}
          </p>
        </div>
        {b?.condition && <ConditionBadge condition={b.condition} />}
      </div>
      <p className="text-xs text-ink/65">
        Due {fmtWhen(task.due_at)}
        {task.overdue && <span className="font-semibold text-red-800"> · ⏰ overdue</span>}
        {b?.fill_percentage != null && ` · last real level ${b.fill_percentage}%`}
        {task.estimated_load_kg != null && ` · about ${Math.round(task.estimated_load_kg)} kg (estimate)`}
        {task.route && ` · on route ${task.route.route_code}`}
      </p>
      {task.reason && <p className="text-xs text-ink/60">{task.reason}</p>}
      {task.failure_reason && task.status === 'failed' && <p className="text-xs text-red-800">Not done: {task.failure_reason}</p>}

      {active && !mode && (
        <div className="grid grid-cols-2 gap-2">
          {b?.navigate_url && (
            <a href={b.navigate_url} target="_blank" rel="noopener noreferrer" className="btn-primary col-span-2 justify-center py-3 text-sm">
              Navigate to the bin
            </a>
          )}
          {task.can.start && (
            <button type="button" disabled={busy} onClick={() => act(() => startBinTask(task.id), 'Started')} className="btn-outline col-span-2 justify-center py-3 text-sm">
              I'm at the bin
            </button>
          )}
          <button type="button" disabled={busy} onClick={() => setMode('done')} className="btn-primary justify-center py-3 text-sm">
            Emptied
          </button>
          <button type="button" disabled={busy} onClick={() => setMode('fail')} className="rounded-full py-3 text-sm font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
            Not done
          </button>
        </div>
      )}
      {mode === 'done' && (
        <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
          <PhotoInput file={photo} onChange={setPhoto} required label="Photo of the emptied bin" />
          <input type="number" inputMode="decimal" min={0} step="0.1" value={weight} onChange={(e) => setWeight(e.target.value)} placeholder="Weight in kg (optional)" aria-label="Weight in kg" className={inputClass()} />
          <div className="flex gap-2">
            <button type="button" onClick={() => setMode(null)} className="btn-outline flex-1 justify-center py-3 text-sm">
              Back
            </button>
            <button type="button" disabled={busy || !photo} onClick={() => act(() => completeBinTask(task.id, weight ? { collected_weight: weight } : {}, photo), 'Bin emptied. Thank you.')} className="btn-primary flex-1 justify-center py-3 text-sm disabled:opacity-50">
              {busy ? 'Saving…' : 'Save as emptied'}
            </button>
          </div>
        </div>
      )}
      {mode === 'fail' && (
        <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
          <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Why couldn't you empty it? *" aria-label="Reason" className={inputClass()} />
          <div className="flex gap-2">
            <button type="button" onClick={() => setMode(null)} className="btn-outline flex-1 justify-center py-3 text-sm">
              Back
            </button>
            <button type="button" disabled={busy || !reason.trim()} onClick={() => act(() => failBinTask(task.id, reason.trim()), 'Saved. Staff will plan it again.')} className="flex-1 rounded-full bg-red-700 py-3 text-sm font-semibold text-white disabled:opacity-50">
              Not done
            </button>
          </div>
        </div>
      )}
      <FormError message={error} />
    </li>
  )
}

/** /collector/bin-tasks (STEP 16): the collector's own bin tasks, urgent first. Live. */
export default function CollectorBinTasks() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.update-level')
  const [tab, setTab] = useState('active')
  const [rows, setRows] = useState(null)
  const [error, setError] = useState('')
  const load = useCallback(() => {
    if (!can || isDemoMode) return
    myBinTasks({ status: tab })
      .then((r) => (setRows(r), setError('')))
      .catch((e) => setError(e.message))
  }, [can, tab])
  useEffect(() => {
    setRows(null)
    load()
  }, [load])
  useAlertLive(load, ['task', 'alert'], can && !isDemoMode)

  return (
    <DashboardShell active="My Bin Tasks">
      {!can ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      ) : (
        <div className="mx-auto max-w-xl space-y-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">My bin tasks</h1>
            <p className="text-sm text-ink/70">Bins to empty, urgent first. Saving one as emptied updates the bin for everyone at once.</p>
            <Link to="/collector/smart-bins" className="mt-1 inline-block text-xs font-semibold text-forest underline">
              ← Bin levels
            </Link>
          </div>
          <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which tasks">
            {[
              ['active', 'To do'],
              ['done', 'Done (14 days)'],
            ].map(([v, l]) => (
              <button key={v} type="button" role="tab" aria-selected={tab === v} onClick={() => setTab(v)} className={`flex-1 rounded-full py-2 text-sm font-semibold ${tab === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
              </button>
            ))}
          </div>
          {isDemoMode ? (
            <p className={`${panel} p-6 text-sm text-ink/75`}>Bin tasks need the EcoCycle API.</p>
          ) : error ? (
            <FormError message={error} />
          ) : !rows ? (
            <div className={`${panel} h-[260px] animate-pulse`} aria-busy="true" />
          ) : rows.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>{tab === 'active' ? 'No bin tasks for you right now.' : 'Nothing in the last 14 days.'}</p>
          ) : (
            <ul className="space-y-2">
              {rows.map((t) => (
                <TaskCard key={t.id} task={t} onChanged={load} />
              ))}
            </ul>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
