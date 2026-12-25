// SAMPLE DATA for the dashboard until the Laravel API is connected.
// Each export mirrors an endpoint from the README so it can be swapped for a fetch:
//   stats / chart  -> GET /api/v1/waste-reports (aggregated)
//   pickups        -> GET /api/v1/collections
//   centers        -> GET /api/v1/recycling-centers
//   rewards        -> GET /api/v1/waste-bank (waste bank summary, STEP 19)
// Dates are generated relative to today so the sample never looks stale.

const day = (offset, hour = 0, minute = 0) => {
  const d = new Date()
  d.setDate(d.getDate() + offset)
  d.setHours(hour, minute, 0, 0)
  return d
}

export const fmtDay = (d) => d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
const fmtTime = (d) => d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' })

export function fmtWhen(d) {
  const tomorrow = day(1)
  const label = d.toDateString() === tomorrow.toDateString() ? 'Tomorrow' : fmtDay(d)
  return `${label}, ${fmtTime(d)}`
}

export const stats = [
  { key: 'collected', label: 'Total Waste Collected', value: 12.5, unit: 'kg', change: 12, icon: 'bin' },
  { key: 'recycled', label: 'Recycled Materials', value: 9.8, unit: 'kg', change: 15, icon: 'recycle' },
  { key: 'co2', label: 'CO₂ Saved', value: 18.4, unit: 'kg', change: 20, icon: 'leaf' },
  { key: 'points', label: 'Reward Points', value: 285, unit: 'pts', change: 10, icon: 'star' },
]

// Categorical order is fixed (never re-sorted), colours validated with the dataviz checker.
export const categories = [
  { key: 'plastic', label: 'Plastic', color: '#2F8A45' },
  { key: 'paper', label: 'Paper', color: '#C9970F' },
  { key: 'glass', label: 'Glass', color: '#2E9BD6' },
  { key: 'metal', label: 'Metal', color: '#7A3FB0' },
  { key: 'organic', label: 'Organic', color: '#A0452A' },
]

// Deterministic pseudo-random so the sample chart is stable between renders.
function seeded(n) {
  const x = Math.sin(n * 9301 + 49297) * 233280
  return x - Math.floor(x)
}

export function wasteSeries(days) {
  return Array.from({ length: days }, (_, i) => {
    const offset = i - days + 1
    const trend = 1 + (i / days) * 0.25
    const r = (k) => seeded(offset * 7 + k)
    return {
      date: day(offset),
      plastic: +((4.2 + r(1) * 1.2) * trend).toFixed(1),
      paper: +((3.0 + r(2) * 1.0) * trend).toFixed(1),
      glass: +((1.2 + r(3) * 0.6) * trend).toFixed(1),
      metal: +((1.0 + r(4) * 0.5) * trend).toFixed(1),
      organic: +((2.4 + r(5) * 0.8) * trend).toFixed(1),
    }
  })
}

export const pickups = [
  { id: 1, when: day(1, 10), materials: 'Plastic, Paper', kg: 2.5, place: 'Home', status: 'Scheduled' },
  { id: 2, when: day(3, 14), materials: 'Glass, Metal', kg: 3.0, place: 'Home', status: 'Pending' },
  { id: 3, when: day(5, 11), materials: 'Organic Waste', kg: 5.0, place: 'Home', status: 'Upcoming' },
]

export const activity = [
  { id: 1, icon: 'bin', title: 'Pickup completed', detail: `Plastic (2.5 kg) • ${fmtDay(day(-2))}`, tag: 'Completed' },
  { id: 2, icon: 'star', title: 'Reward points earned', detail: '+25 pts • Recycling', tag: 'Earned' },
  { id: 3, icon: 'calendar', title: 'Pickup scheduled', detail: `Paper (3.0 kg) • ${fmtDay(day(1))}`, tag: 'Scheduled' },
  { id: 4, icon: 'user', title: 'Profile updated', detail: 'Your account information has been updated', tag: 'Info' },
]

// Positions are % of the map box.
export const centers = [
  { id: 1, name: 'Green Earth Recycling Center', distance: 2.8, type: 'center', x: 15, y: 40 },
  { id: 2, name: 'Riverside Collection Point', distance: 1.4, type: 'point', x: 56, y: 18 },
  { id: 3, name: 'Parkview Drop-off', distance: 3.5, type: 'point', x: 82, y: 37 },
  { id: 4, name: 'Old Mill Recycling Hub', distance: 2.1, type: 'center', x: 38, y: 68 },
]
export const userLocation = { x: 50, y: 46 }

export const tips = [
  { icon: 'jar', title: 'Use reusable containers', body: 'Avoid single-use plastics and carry your own bottles and bags.' },
  { icon: 'bag', title: 'Choose products with less packaging', body: 'Buy in bulk and select eco-friendly brands.' },
  { icon: 'compost', title: 'Compost organic waste', body: 'Turn food scraps into nutrient-rich compost.' },
]

export const rewards = { points: 285, nextAt: 500 }
