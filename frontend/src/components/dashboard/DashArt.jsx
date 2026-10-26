// Hand-drawn style illustrations for the dashboard.
import volunteerImg from '../../assets/volunteer.webp'
import wateringImg from '../../assets/watering-boy.webp'

const INK = '#1C2A20'
const line = { stroke: INK, strokeWidth: 2.2, strokeLinejoin: 'round', strokeLinecap: 'round' }

function Leafy({ x, y, r = 0, s = 1, fill = '#5C8A4E' }) {
  return (
    <g transform={`translate(${x} ${y}) rotate(${r}) scale(${s})`}>
      <path d="M0 0C-4-16 4-30 16-34 18-20 12-6 0 0z" fill={fill} {...line} strokeWidth={1.6} />
      <path d="M0 0L12-28" stroke="#E8F1DD" strokeWidth="1.3" fill="none" />
    </g>
  )
}

function Vine({ x, y, flip = false, s = 1 }) {
  return (
    <g transform={`translate(${x} ${y}) scale(${flip ? -s : s} ${s})`}>
      <g className="dash-sway">
      <path d="M0 0C-4-40 4-80 -6-130" stroke="#3E7B3A" strokeWidth="2.4" fill="none" strokeLinecap="round" />
      <Leafy x={-2} y={-20} r={-40} />
      <Leafy x={1} y={-46} r={30} s={0.9} fill="#4E9A5B" />
      <Leafy x={-1} y={-72} r={-50} s={0.95} />
      <Leafy x={0} y={-98} r={25} s={0.8} fill="#4E9A5B" />
      <Leafy x={-5} y={-124} r={-10} s={0.75} />
      </g>
    </g>
  )
}

// Volunteer picking up litter (greeting card): the picture bobs between swaying vines.
export function VolunteerArt({ className = '' }) {
  return (
    <div className={`relative ${className}`}>
      <svg viewBox="0 0 360 200" className="absolute inset-0 h-full w-full" aria-hidden="true">
        <Vine x={40} y={196} s={1.2} />
        <Vine x={300} y={196} flip s={0.9} />
        <Leafy x={70} y={60} r={-30} s={1.1} fill="#4E9A5B" />
      </svg>
      <div className="absolute inset-x-0 bottom-0 flex h-[96%] justify-center">
        <img
          src={volunteerImg}
          alt="A volunteer in a safety vest picking up a can and filling a trash bag"
          width="384"
          height="398"
          className="dash-bob h-full w-auto drop-shadow-[0_8px_10px_rgba(28,42,32,0.15)]"
        />
      </div>
      {[
        [72, 38, 0],
        [80, 58, 0.8],
        [64, 24, 1.5],
      ].map(([left, top, delay], i) => (
        <svg
          key={i}
          viewBox="-12 -12 24 24"
          className="sparkle pointer-events-none absolute h-4 w-4"
          style={{ left: `${left}%`, top: `${top}%`, animationDelay: `${delay}s` }}
          aria-hidden="true"
        >
          <path d="M0-10C1-3 3-1 10 0 3 1 1 3 0 10-1 3-3 1-10 0-3-1-1-3 0-10z" fill="#F2C94C" />
        </svg>
      ))}
    </div>
  )
}

export function GiftBox({ className = '' }) {
  return (
    <svg viewBox="0 0 130 150" className={className} aria-hidden="true">
      <Vine x={14} y={148} s={0.7} />
      <Vine x={118} y={148} flip s={0.6} />
      <g className="dash-bob">
        <rect x="26" y="66" width="80" height="74" rx="4" fill="#3E9B4F" {...line} />
        <rect x="20" y="52" width="92" height="20" rx="4" fill="#4FB062" {...line} />
        <rect x="58" y="52" width="16" height="88" fill="#F2C94C" {...line} />
        <path d="M66 52c-14-20-34-20-30-6 3 8 20 8 30 6zM66 52c14-20 34-20 30-6-3 8-20 8-30 6z" fill="#F2C94C" {...line} />
        <path d="M36 82v40M96 82v40" stroke="#2F7D3F" strokeWidth="2" strokeLinecap="round" />
      </g>
    </svg>
  )
}

// Boy watering a sprout (dark call-to-action card): drops fall from the can onto a swaying seedling.
export function WateringArt({ className = '' }) {
  // positioning comes from the caller's className; the inner box is the drawing's own frame
  return (
    <div className={className} aria-hidden="true">
      <div className="relative h-full w-full">
      <svg viewBox="0 0 230 200" className="absolute inset-0 h-full w-full">
        {/* sun */}
        <g className="origin-[200px_30px] animate-spin-slow">
          {Array.from({ length: 8 }).map((_, i) => (
            <path key={i} d="M200 6v-6" stroke="#F2C94C" strokeWidth="3" strokeLinecap="round" transform={`rotate(${i * 45} 200 30)`} />
          ))}
        </g>
        <circle cx="200" cy="30" r="12" fill="#F2C94C" />
        {/* sprout being watered */}
        <ellipse cx="194" cy="196" rx="22" ry="6" fill="#A67646" />
        <g className="dash-sway">
          <path d="M194 194c-1-12 1-22-1-32" stroke="#6B4A2B" strokeWidth="2.6" fill="none" strokeLinecap="round" />
          <Leafy x={193} y={168} r={-50} s={0.7} fill="#4FB062" />
          <Leafy x={194} y={176} r={55} s={0.65} fill="#3E9B4F" />
        </g>
        {/* water drops */}
        {[0, 0.35, 0.7, 1.05].map((d, i) => (
          <path
            key={i}
            className="water-drop"
            style={{ animationDelay: `${d}s` }}
            d={`M${165 + (i % 2) * 4} 136c-2 3-3 5-3 6a3 3 0 006 0c0-1-1-3-3-6z`}
            fill="#8FD3F0"
          />
        ))}
      </svg>
      <img
        src={wateringImg}
        alt=""
        width="506"
        height="535"
        className="dash-bob absolute bottom-0 left-0 h-[88%] w-auto"
      />
      </div>
    </div>
  )
}

export function SidebarPlants({ className = '' }) {
  return (
    <svg viewBox="0 0 220 200" className={className} aria-hidden="true">
      <g className="dash-sway">
        <path d="M40 200C30 150 50 100 30 40" stroke="#6FA85C" strokeWidth="2.4" fill="none" />
        {[
          [36, 180, -50],
          [40, 160, 40],
          [36, 136, -60],
          [42, 112, 30],
          [36, 88, -50],
          [34, 64, 20],
        ].map(([x, y, r], i) => (
          <Leafy key={i} x={x} y={y} r={r} s={1.3} fill={i % 2 ? '#8FB07A' : '#5C8A4E'} />
        ))}
      </g>
      <g className="dash-sway" style={{ animationDelay: '-2s' }}>
        <path d="M150 200c-6-30 10-60 4-90" stroke="#6FA85C" strokeWidth="2.4" fill="none" />
        {[
          [150, 182, 50],
          [152, 160, -40],
          [154, 136, 40],
        ].map(([x, y, r], i) => (
          <Leafy key={i} x={x} y={y} r={r} s={1.15} fill={i % 2 ? '#5C8A4E' : '#8FB07A'} />
        ))}
      </g>
      <g className="dash-sway" style={{ animationDelay: '-1s' }}>
        <path d="M96 200c4-20-2-40 2-56" stroke="#6FA85C" strokeWidth="2" fill="none" />
        <Leafy x={96} y={186} r={-60} fill="#8FB07A" />
        <Leafy x={98} y={166} r={50} fill="#5C8A4E" />
      </g>
    </svg>
  )
}
