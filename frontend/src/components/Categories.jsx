import { SplitWords } from './AnimatedText'

// "What we collect" strip: the waste categories EcoCycle sorts and recycles.
const glyph = { fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round' }

const categories = [
  {
    name: 'Plastic',
    hint: 'Bottles, tubs & wraps',
    color: 'bg-sky-100 text-sky-700',
    icon: <path d="M10 2h4v3l2 3v12a2 2 0 01-2 2h-4a2 2 0 01-2-2V8l2-3zM8 12h8" />,
  },
  {
    name: 'Paper',
    hint: 'Cardboard & newspaper',
    color: 'bg-amber-100 text-amber-700',
    icon: <path d="M6 2h9l4 4v16H6zM15 2v4h4M9 11h7M9 15h7M9 19h4" />,
  },
  {
    name: 'Glass',
    hint: 'Jars & bottles',
    color: 'bg-teal-100 text-teal-700',
    icon: <path d="M8 2h8l-1 7a3 3 0 01-6 0zM12 12v8M8 22h8" />,
  },
  {
    name: 'Metal',
    hint: 'Cans & foil',
    color: 'bg-slate-200 text-slate-700',
    icon: (
      <>
        <ellipse cx="12" cy="5" rx="6" ry="2.5" />
        <path d="M6 5v14c0 1.4 2.7 2.5 6 2.5s6-1.1 6-2.5V5M6 12c0 1.4 2.7 2.5 6 2.5s6-1.1 6-2.5" />
      </>
    ),
  },
  {
    name: 'E-Waste',
    hint: 'Phones & batteries',
    color: 'bg-violet-100 text-violet-700',
    icon: <path d="M7 2h10v20H7zM11 18h2M13 7l-3 4h4l-3 4" />,
  },
  {
    name: 'Organic',
    hint: 'Food & garden waste',
    color: 'bg-lime-100 text-lime-700',
    icon: <path d="M12 7c-3-3-8-1-8 4 0 6 4 11 8 9 4 2 8-3 8-9 0-5-5-7-8-4zM12 7c0-2 1-4 3-5" />,
  },
  {
    name: 'Textile',
    hint: 'Clothes & fabric',
    color: 'bg-rose-100 text-rose-700',
    icon: <path d="M8 3l4 2 4-2 5 4-3 4-2-1v11H8V10l-2 1-3-4z" />,
  },
  {
    name: 'Construction',
    hint: 'Rubble, wood & tiles',
    color: 'bg-orange-100 text-orange-700',
    icon: <path d="M3 20h18M5 20v-5h6v5M13 20v-9h6v9M5 15l3-3 3 3M13 11l3-3 3 3M8 7V4M16 4V2" />,
  },
]

export default function Categories() {
  return (
    <section id="collect" aria-labelledby="collect-heading" className="border-y border-ink/5 bg-white/40">
      <div className="container-x flex flex-col gap-5 py-6">
        <div className="reveal shrink-0">
          <p className="eyebrow">What we collect</p>
          <h2 id="collect-heading" className="mt-1 font-serif text-2xl text-forest">
            <SplitWords text="8 waste streams, one pickup" />
          </h2>
        </div>

        {/* heading above, cards in even rows with room for their text (no sideways scrolling):
            2 per row on phones, 4 on tablets and small laptops, all 8 from 1280 px */}
        <ul className="grid auto-rows-fr grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-8">
          {categories.map(({ name, hint, color, icon }, i) => (
            <li
              key={name}
              className="reveal group min-w-0 rounded-xl bg-cream p-3 ring-1 ring-ink/5 transition duration-300 hover:-translate-y-1 hover:shadow-card hover:ring-forest/20"
              style={{ transitionDelay: `${i * 50}ms` }}
            >
              <span className={`grid h-10 w-10 place-items-center rounded-lg transition-transform duration-300 group-hover:rotate-[-8deg] group-hover:scale-110 ${color}`}>
                <svg viewBox="0 0 24 24" className="h-5 w-5" aria-hidden="true" {...glyph}>
                  {icon}
                </svg>
              </span>
              <p className="mt-2 text-sm font-semibold text-forest">{name}</p>
              <p className="text-xs leading-snug text-ink/60">{hint}</p>
            </li>
          ))}
        </ul>
      </div>
    </section>
  )
}
