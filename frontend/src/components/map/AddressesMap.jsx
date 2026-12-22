import { useEffect, useMemo } from 'react'
import { AttributionControl, MapContainer, Marker, TileLayer, Tooltip, useMap } from 'react-leaflet'
import MapBoundary from './MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL, pin, reducedMotion } from './mapKit'

// Frames all pins once, then follows the selected one.
function Frame({ points, selected }) {
  const map = useMap()

  useEffect(() => {
    if (points.length === 0) return
    if (points.length === 1) map.setView([points[0].latitude, points[0].longitude], STREET_ZOOM - 1)
    else
      map.fitBounds(
        points.map((a) => [a.latitude, a.longitude]),
        { padding: [40, 40], maxZoom: STREET_ZOOM - 1 },
      )
    // Only when the set of pins changes.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [points.map((p) => p.id).join(','), map])

  useEffect(() => {
    if (!selected) return
    const target = [selected.latitude, selected.longitude]
    map.invalidateSize()
    const { x, y } = map.getSize()
    if (!x || !y || reducedMotion()) map.setView(target, STREET_ZOOM, { animate: false })
    else map.flyTo(target, STREET_ZOOM, { duration: 0.6 })
  }, [selected, map])

  return null
}

/** All saved addresses that have coordinates. Clicking a pin selects its address. */
export default function AddressesMap({ addresses, selectedId, onSelect }) {
  const points = useMemo(() => addresses.filter((a) => a.latitude != null && a.longitude != null), [addresses])
  const selected = points.find((a) => a.id === selectedId) ?? null

  return (
    <MapBoundary>
      <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom className="h-full w-full">
        <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
        <AttributionControl position="bottomright" prefix={false} />
        <Frame points={points} selected={selected} />
        {points.map((a) => (
          <Marker
            key={a.id}
            position={[a.latitude, a.longitude]}
            icon={pin({
              tone: a.is_default ? 'default' : 'saved',
              selected: a.id === selectedId,
            })}
            eventHandlers={{ click: () => onSelect(a.id) }}
            title={a.label || a.address_type}
            keyboard
          >
            <Tooltip direction="top" offset={[0, -36]}>
              {a.label || a.address_type.replace(/^\w/, (c) => c.toUpperCase())}
              {a.is_default ? ' (default)' : ''}
            </Tooltip>
          </Marker>
        ))}
      </MapContainer>
    </MapBoundary>
  )
}
