// Line icons for the dashboard (24x24, currentColor).
const base = { fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round' }

const paths = {
  truck: <path d="M2 6h11v10H2zM13 9h4l3 3.5V16h-7M6 19a2 2 0 100-4 2 2 0 000 4zM17 19a2 2 0 100-4 2 2 0 000 4z" />,
  home: <path d="M3 11l9-7 9 7v9a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1z" />,
  calendar: <path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4M8 14h2M12 14h2M16 14h0M8 17h2M12 17h2" />,
  trash: <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5" />,
  pin: <path d="M12 21s-7-6.2-7-11.5A7 7 0 0119 9.5C19 14.8 12 21 12 21zM12 12a2.5 2.5 0 100-5 2.5 2.5 0 000 5z" />,
  trophy: <path d="M7 4h10v5a5 5 0 01-10 0zM7 6H4c0 3 1.5 5 4 5.5M17 6h3c0 3-1.5 5-4 5.5M10 15h4l1 3H9zM7 21h10" />,
  leaf: <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18zM5 21l9-9" />,
  clock: <path d="M12 21a9 9 0 100-18 9 9 0 000 18zM12 7v5l3 2" />,
  bell: <path d="M6 16V11a6 6 0 0112 0v5l2 2H4zM10 21h4" />,
  gear: (
    <>
      <circle cx="12" cy="12" r="3" />
      <path d="M19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 01-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 010-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 014 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 010 4h-.1a1.7 1.7 0 00-1.5 1z" />
    </>
  ),
  search: <path d="M11 18a7 7 0 100-14 7 7 0 000 14zM20 20l-4-4" />,
  chevron: <path d="M6 9l6 6 6-6" />,
  arrowRight: <path d="M4 12h16M14 6l6 6-6 6" />,
  arrowUp: <path d="M12 19V5M6 11l6-6 6 6" />,
  menu: <path d="M4 7h16M4 12h16M4 17h16" />,
  close: <path d="M6 6l12 12M18 6L6 18" />,
  logout: <path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h11" />,
  user: <path d="M12 12a4 4 0 100-8 4 4 0 000 8zM4 21c0-4 4-6 8-6s8 2 8 6" />,
  star: <path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z" />,
  bin: <path d="M6 7h12l-1.2 13H7.2zM4 7h16M9 4h6M10 11v5M14 11v5" />,
  recycle: <path d="M7 19H4.8a1.8 1.8 0 01-1.6-2.7L5.2 13M11 19h8.2a1.8 1.8 0 001.6-2.7l-1.2-2M14 16l-3 3 3 3M8.3 7.8l2.1-3.5a1.8 1.8 0 013.1 0l1.3 2.2M13.7 4.1L18 6.3l-1.2 4M8.6 13.1l-3.4-1.5-1.6 4" />,
  jar: <path d="M8 3h8v3H8zM7 6c-2 2-3 4-3 7v6a2 2 0 002 2h12a2 2 0 002-2v-6c0-3-1-5-3-7M4 12h16" />,
  bag: <path d="M5 8h14l-1 13H6zM9 10V7a3 3 0 016 0v3M12 18c-3-2-3-5 0-7 3 2 3 5 0 7z" />,
  compost: <path d="M12 21a9 9 0 100-18 9 9 0 000 18zM12 17v-6M12 13c-3 0-5-2-5-5 3 0 5 2 5 5zM12 11c0-3 2-5 5-5 0 3-2 5-5 5z" />,
  bulb: <path d="M9 18h6M10 21h4M12 3a6 6 0 00-4 10.5c.8.8 1 1.5 1 2.5h6c0-1 .2-1.7 1-2.5A6 6 0 0012 3z" />,
  table: <path d="M4 5h16v14H4zM4 10h16M4 15h16M10 5v14" />,
  wallet: <path d="M4 7h14a2 2 0 012 2v9a2 2 0 01-2 2H5a1 1 0 01-1-1zM4 7l11-3v3M16 13.5h.01M20 11h-4a2.5 2.5 0 000 5h4" />,
  chart: <path d="M4 4v16h16M8 15l3-4 3 2 5-6" />,
}

export default function DIcon({ name, className = 'h-5 w-5' }) {
  return (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true" {...base}>
      {paths[name]}
    </svg>
  )
}
