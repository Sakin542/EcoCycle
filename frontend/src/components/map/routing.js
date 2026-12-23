// Turn-by-turn routes drawn on our own map (OSRM API).
//
// By default this uses the public routing service that openstreetmap.org uses for its own
// directions (FOSSGIS, https://routing.openstreetmap.de). It is free under a fair-use
// policy: fine for development and light use. For production, run your own OSRM server
// and point VITE_ROUTING_URL at it. Only the two coordinates of the trip are sent.

const BASE = (import.meta.env.VITE_ROUTING_URL || 'https://routing.openstreetmap.de').replace(/\/+$/, '')

export const MODES = [
  ['car', 'Drive', 'car'],
  ['bike', 'Cycle', 'bike'],
  ['foot', 'Walk', 'walk'],
]

/** Fetches a route. `from` / `to`: { latitude, longitude }. Resolves to { coords, distance (m), duration (s), steps }. */
export async function fetchRoute(from, to, mode = 'car', signal) {
  const path = `${from.longitude},${from.latitude};${to.longitude},${to.latitude}`
  const res = await fetch(`${BASE}/routed-${mode}/route/v1/driving/${path}?overview=full&geometries=geojson&steps=true`, { signal })
  if (!res.ok) throw new Error('The route service is busy. Please try again in a moment.')
  const data = await res.json()
  const route = data.routes?.[0]
  if (data.code !== 'Ok' || !route) throw new Error('No route found between these two points.')
  return {
    coords: route.geometry.coordinates.map(([lng, lat]) => [lat, lng]),
    distance: route.distance,
    duration: route.duration,
    steps: route.legs.flatMap((leg) => leg.steps).map((s) => ({ text: instruction(s), distance: s.distance })),
  }
}

export const fmtDistance = (m) => (m < 1000 ? `${Math.round(m / 10) * 10} m` : `${(m / 1000).toFixed(m < 10000 ? 1 : 0)} km`)

export function fmtDuration(s) {
  const min = Math.max(1, Math.round(s / 60))
  if (min < 60) return `${min} min`
  return `${Math.floor(min / 60)} h ${min % 60} min`
}

/** A short instruction from an OSRM step ("Turn left onto Road 27"). */
function instruction(step) {
  const { type, modifier = '' } = step.maneuver
  const road = step.name ? ` onto ${step.name}` : ''
  const dir = modifier.replace('sharp ', 'sharp ').replace('slight ', 'slight ')
  switch (type) {
    case 'depart':
      return `Head ${heading(step.maneuver.bearing_after)}${step.name ? ` on ${step.name}` : ''}`
    case 'arrive':
      return 'You have arrived'
    case 'roundabout':
    case 'rotary':
      return `At the roundabout, take exit ${step.maneuver.exit ?? ''}${road}`.replace('exit  ', 'the exit ')
    case 'merge':
      return `Merge ${dir}${road}`.trim()
    case 'fork':
      return `Keep ${dir} at the fork${road}`
    case 'end of road':
      return `At the end of the road, turn ${dir}${road}`
    case 'continue':
    case 'new name':
      return dir === 'straight' || !dir ? `Continue${road || ' straight'}` : `Continue ${dir}${road}`
    default:
      return dir === 'straight' ? `Go straight${road}` : dir === 'uturn' ? `Make a U-turn${road}` : `Turn ${dir}${road}`
  }
}

function heading(bearing = 0) {
  return ['north', 'north-east', 'east', 'south-east', 'south', 'south-west', 'west', 'north-west'][Math.round(bearing / 45) % 8]
}
