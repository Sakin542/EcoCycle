import { useState } from 'react'
import { centers, userLocation } from '../../data/dashboard'
import DIcon from './DashIcons'

// Stylised neighbourhood map: parks, a river and streets in SVG, pins as HTML so they stay round at any size.
function MapArt() {
  return (
    <svg viewBox="0 0 400 200" preserveAspectRatio="xMidYMid slice" className="absolute inset-0 h-full w-full" aria-hidden="true">
      <rect width="400" height="200" fill="#E9EEDF" />
      <path d="M260 10c40 10 60 40 110 30v60c-40 10-70-10-100 0z" fill="#D2E3BE" />
      <path d="M20 130c30-10 60 0 80 20s10 50-30 50H10z" fill="#D2E3BE" />
      <path d="M150 160c20-10 50-6 60 10s-10 30-40 30-40-30-20-40z" fill="#D9E7C7" />
      <path d="M-10 60C40 50 70 80 110 70s70-50 120-40 80 60 180 40" stroke="#BFDCEB" strokeWidth="12" fill="none" strokeLinecap="round" />
      <g stroke="#FFFFFF" strokeLinecap="round" fill="none">
        <path d="M0 110h400M0 30l400 40M120 0l-40 200M240 0l30 200M330 0l-50 200" strokeWidth="5" />
        <path d="M0 160l400-30M60 0l20 200M180 0v200M0 80h120M200 140h200M300 40l90 60" strokeWidth="2.5" />
      </g>
    </svg>
  )
}

export default function RecyclingMap() {
  const [selected, setSelected] = useState(centers[0].id)
  const center = centers.find((c) => c.id === selected)

  return (
    <div>
      <div className="flex items-center justify-between">
        <h2 className="flex items-center gap-3 font-serif text-[22px] text-forest">
          <DIcon name="pin" className="h-6 w-6" />
          Recycling Map
        </h2>
        <a href="https://www.openstreetmap.org" target="_blank" rel="noreferrer" className="text-xs font-medium text-forest hover:underline">
          View Map
        </a>
      </div>

      <div className="relative mt-4 h-[180px] overflow-hidden rounded-xl ring-1 ring-ink/10">
        <MapArt />
        {centers.map((c, i) => (
          <button
            key={c.id}
            onClick={() => setSelected(c.id)}
            className={`dash-pin absolute -translate-x-1/2 -translate-y-full transition-transform hover:scale-110 ${selected === c.id ? 'z-10 scale-110' : ''}`}
            style={{ left: `${c.x}%`, top: `${c.y}%`, animationDelay: `${0.3 + i * 0.12}s` }}
            aria-label={`${c.name}, ${c.distance} km away`}
            aria-pressed={selected === c.id}
          >
            <svg viewBox="0 0 32 40" className="h-9 w-7 drop-shadow">
              <path d="M16 39s13-12 13-23A13 13 0 003 16c0 11 13 23 13 23z" fill={selected === c.id ? '#14532D' : '#1F7A3A'} stroke="#fff" strokeWidth="2" />
              <circle cx="16" cy="16" r="7" fill="#fff" />
              {c.type === 'center' ? (
                <path d="M13 19l-1.5-2.4 1.6-2.8M19 19h-3.2M16.3 12.4l1.6 2.7" stroke="#1F7A3A" strokeWidth="1.5" fill="none" strokeLinecap="round" />
              ) : (
                <circle cx="16" cy="16" r="2.6" fill="#1F7A3A" />
              )}
            </svg>
          </button>
        ))}
        {/* you are here */}
        <span className="absolute -translate-x-1/2 -translate-y-1/2" style={{ left: `${userLocation.x}%`, top: `${userLocation.y}%` }}>
          <span className="absolute inset-0 -m-3 animate-ping rounded-full bg-[#2E7BD6]/30" />
          <span className="relative block h-4 w-4 rounded-full bg-[#2E7BD6] ring-4 ring-white/80" />
        </span>
      </div>

      <div className="relative -mt-6 flex flex-col gap-3 px-2 sm:flex-row sm:items-end">
        <div key={center.id} className="dash-pop flex min-w-0 flex-1 gap-3 rounded-xl bg-white p-3 shadow-card ring-1 ring-ink/10">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-sage-100 text-forest">
            <DIcon name="recycle" />
          </span>
          <div className="min-w-0">
            <p className="truncate text-sm font-semibold text-ink">{center.name}</p>
            <p className="text-xs text-ink/60">{center.distance} km away</p>
            <a
              href={`https://www.openstreetmap.org/search?query=${encodeURIComponent(center.name)}`}
              target="_blank"
              rel="noreferrer"
              className="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-forest hover:underline"
            >
              Get Directions <DIcon name="arrowRight" className="h-3.5 w-3.5" />
            </a>
          </div>
        </div>
        <ul className="shrink-0 space-y-1.5 whitespace-nowrap rounded-xl bg-white p-3 text-xs text-ink/75 shadow-card ring-1 ring-ink/10">
          <li className="flex items-center gap-2">
            <DIcon name="recycle" className="h-4 w-4 text-forest" /> Recycling Center
          </li>
          <li className="flex items-center gap-2">
            <DIcon name="pin" className="h-4 w-4 text-forest" /> Collection Point
          </li>
          <li className="flex items-center gap-2">
            <span className="mx-0.5 h-3 w-3 rounded-full bg-[#2E7BD6] ring-2 ring-[#2E7BD6]/25" /> Your Location
          </li>
        </ul>
      </div>
    </div>
  )
}
