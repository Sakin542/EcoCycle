import { useEffect, useMemo } from 'react'
import { AttributionControl, MapContainer, Marker, TileLayer, Tooltip, useMap } from 'react-leaflet'
import MapBoundary from '../map/MapBoundary'
import { BANGLADESH_CENTER, BANGLADESH_ZOOM, STREET_ZOOM, TILE_ATTRIBUTION, TILE_URL, pin } from '../map/mapKit'

function Frame({ points }) {
  const map = useMap()
  const key = points.map((p) => p.id).join(',')

  useEffect(() => {
    map.invalidateSize()
    if (points.length === 0) return
    if (points.length === 1) map.setView([points[0].latitude, points[0].longitude], STREET_ZOOM - 1, { animate: false })
    else
      map.fitBounds(
        points.map((p) => [p.latitude, p.longitude]),
        { padding: [36, 36], maxZoom: STREET_ZOOM - 1, animate: false },
      )
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, map])

  return null
}

/** Read-only map of one or more reports. `onSelect(id)` makes pins clickable. */
export default function ReportsMap({ reports, selectedId, onSelect, className = 'h-full w-full' }) {
  const points = useMemo(() => reports.filter((r) => r.latitude != null && r.longitude != null), [reports])

  return (
    <MapBoundary>
      <MapContainer attributionControl={false} center={BANGLADESH_CENTER} zoom={BANGLADESH_ZOOM} scrollWheelZoom={!!onSelect} className={className}>
        <TileLayer url={TILE_URL} attribution={TILE_ATTRIBUTION} />
        <AttributionControl position="bottomright" prefix={false} />
        <Frame points={points} />
        {points.map((r) => (
          <Marker
            key={r.id}
            position={[r.latitude, r.longitude]}
            icon={pin({ tone: r.report_type === 'illegal_dumping' ? 'default' : 'saved', selected: r.id === selectedId })}
            eventHandlers={onSelect ? { click: () => onSelect(r.id) } : undefined}
            keyboard={!!onSelect}
            title={r.reference_number}
          >
            {points.length > 1 && (
              <Tooltip direction="top" offset={[0, -36]}>
                {r.reference_number} · {r.title}
              </Tooltip>
            )}
          </Marker>
        ))}
      </MapContainer>
    </MapBoundary>
  )
}
