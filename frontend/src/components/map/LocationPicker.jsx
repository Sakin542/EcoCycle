import { useEffect, useMemo, useRef } from 'react'
import { AttributionControl, MapContainer, Marker, TileLayer, useMap, useMapEvents } from 'react-leaflet'
import MapBoundary from './MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL, pin, reducedMotion, round7 } from './mapKit'

function ClickToPlace({ onPick }) {
  useMapEvents({
    click: (e) => onPick({ lat: round7(e.latlng.lat), lng: round7(e.latlng.lng) }),
  })
  return null
}

// Moves the view when the point (or the area to show) changes from outside the map.
function FollowView({ point, focus }) {
  const map = useMap()
  const last = useRef(null)

  useEffect(() => {
    const target = point ? [point.lat, point.lng] : focus ? [focus.lat, focus.lng] : null
    if (!target) return
    const key = target.join(',')
    if (key === last.current) return
    last.current = key
    const zoom = point ? Math.max(map.getZoom(), STREET_ZOOM - 1) : (focus.zoom ?? 11)
    // Re-measure first: animating a map whose container has no size yields NaN coordinates.
    map.invalidateSize()
    const { x, y } = map.getSize()
    if (!x || !y || reducedMotion()) map.setView(target, zoom, { animate: false })
    else map.flyTo(target, zoom, { duration: 0.6 })
  }, [point, focus, map])

  return null
}

/**
 * Click the map or drag the pin to choose a location.
 * `value`: { lat, lng } or null. `focus`: { lat, lng, zoom } to show an area
 * (e.g. the selected district) before a point is chosen.
 */
export default function LocationPicker({ value, onChange, focus, height = 280 }) {
  const markerRef = useRef(null)
  const handlers = useMemo(
    () => ({
      dragend() {
        const ll = markerRef.current?.getLatLng()
        if (ll) onChange({ lat: round7(ll.lat), lng: round7(ll.lng) })
      },
    }),
    [onChange],
  )

  return (
    <div className="overflow-hidden rounded-xl ring-1 ring-ink/15" style={{ height }}>
      <MapBoundary>
        <MapContainer
          attributionControl={false}
          center={value ? [value.lat, value.lng] : BANGLADESH_CENTER}
          zoom={value ? STREET_ZOOM : BANGLADESH_ZOOM}
          scrollWheelZoom
          className="h-full w-full cursor-crosshair"
        >
          <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
          <AttributionControl position="bottomright" prefix={false} />
          <ClickToPlace onPick={onChange} />
          <FollowView point={value} focus={focus} />
          {value && (
            <Marker
              position={[value.lat, value.lng]}
              draggable
              autoPan
              eventHandlers={handlers}
              ref={markerRef}
              icon={pin({ tone: 'picking' })}
              keyboard
              title="Drag to adjust the location"
            />
          )}
        </MapContainer>
      </MapBoundary>
    </div>
  )
}
