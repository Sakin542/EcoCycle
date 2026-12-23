import L from 'leaflet'
import 'leaflet/dist/leaflet.css'

// OpenStreetMap's standard tiles. Their licence (ODbL) and tile policy ask for a
// visible "© OpenStreetMap" credit; it is currently hidden in index.css on request
// (delete that rule to show it again). Leaflet's own prefix is removed (prefix={false}).
// https://operations.osmfoundation.org/policies/tiles/
export const TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
export const TILE_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'

// Whole-country view, centred on Bangladesh.
export const BANGLADESH_CENTER = [23.685, 90.3563]
export const BANGLADESH_ZOOM = 7
export const STREET_ZOOM = 16

export const reducedMotion = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

/**
 * Brand-coloured HTML pins instead of Leaflet's default PNG markers (which also
 * break under Vite's asset handling). `tone`: 'default' | 'saved' | 'picking'.
 */
export function pin({ tone = 'saved', selected = false } = {}) {
  const fill = { default: '#1F4A2E', saved: '#5C8A4E', picking: '#22A045' }[tone]
  const ring = selected ? '<circle cx="16" cy="15" r="14" fill="none" stroke="#22A045" stroke-width="3" opacity=".45"/>' : ''
  return L.divIcon({
    className: 'eco-pin',
    html: `<svg width="32" height="42" viewBox="0 0 32 42" aria-hidden="true">${ring}<path d="M16 41c-1-4-12-15-12-25a12 12 0 1 1 24 0c0 10-11 21-12 25z" fill="${fill}" stroke="#fff" stroke-width="2"/><circle cx="16" cy="16" r="4.5" fill="#fff"/></svg>`,
    iconSize: [32, 42],
    iconAnchor: [16, 41],
    popupAnchor: [0, -36],
  })
}

/** Round to 7 decimals, the precision the API stores (DECIMAL(10,7)). */
export const round7 = (n) => Math.round(n * 1e7) / 1e7
