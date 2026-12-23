import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import RecyclingMap from '../components/dashboard/RecyclingMap'

/** /dashboard/recycling-map: the live recycling map, full size. */
export default function RecyclingMapPage() {
  return (
    <DashboardShell active="Recycling Map">
      <div className="mb-5">
        <h1 className="font-serif text-4xl text-forest">Recycling map</h1>
        <p className="mt-1 text-sm text-ink/70">Recycling centres and collection bins near you. Your position and bin fill levels update live.</p>
      </div>
      <section className={`${panel} p-4 sm:p-5`}>
        <RecyclingMap full height="h-[calc(100vh-320px)] min-h-[380px]" />
      </section>
    </DashboardShell>
  )
}
