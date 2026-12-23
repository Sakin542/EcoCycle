import { Highlight, SplitWords } from './AnimatedText'

const features = [
  {
    tag: 'AI',
    title: 'AI Waste Classification',
    body: 'Snap a photo and EcoCycle identifies the waste type, from plastic and paper to e-waste and organics, with a confidence score and disposal advice.',
  },
  {
    tag: 'Bins',
    title: 'Smart Bins',
    body: 'Collectors and staff record each bin\'s fill level from their phones. EcoCycle flags bins that are almost full or overflowing, so trucks only go where they are needed.',
  },
  {
    tag: 'GIS',
    title: 'Live Waste Maps',
    body: 'Heatmaps, hotspots, collection zones and routes on one interactive map help municipalities plan and respond faster.',
  },
  {
    tag: 'Bank',
    title: 'Waste Bank',
    body: 'Deposit recyclables into a digital account. Every verified kilogram is weighed, valued and added to your balance as Eco Points.',
  },
  {
    tag: 'Market',
    title: 'Recycling Marketplace',
    body: 'List recyclable and reusable materials, receive offers from verified recyclers and keep resources circulating in the local economy.',
  },
  {
    tag: 'Data',
    title: 'Impact Analytics',
    body: 'Personal, business and city dashboards show recycling rates, diversion metrics and carbon savings, turning effort into visible progress.',
  },
]

export default function Features() {
  return (
    <section id="features" className="border-y border-ink/5 bg-sage-50/70 py-16 sm:py-20">
      <div className="container-x">
        <div className="reveal mx-auto max-w-2xl text-center">
          <p className="eyebrow">One platform · Every step</p>
          <h2 className="mt-3 font-serif text-4xl text-forest sm:text-[44px]">
            <SplitWords text="Smart tools for a circular future" />
          </h2>
          <p className="para mt-4 leading-relaxed text-ink/75">
            EcoCycle brings together <Highlight>artificial intelligence, field updates and spatial data</Highlight> so that every
            person and organization in the waste lifecycle can make <Highlight delay={0.8}>better decisions, faster</Highlight>.
          </p>
        </div>

        <div className="mt-12 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
          {features.map(({ tag, title, body }, i) => (
            <div key={title} id={`feature-${tag.toLowerCase()}`} className="reveal flex" style={{ transitionDelay: `${(i % 3) * 80}ms` }}>
              <article className="group w-full rounded-xl bg-cream p-6 shadow-card ring-1 ring-ink/5 transition-[transform,box-shadow] duration-300 hover:-translate-y-1 hover:shadow-lg">
                <span className="inline-block rounded-md bg-forest px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-white transition-colors group-hover:bg-leaf">
                  {tag}
                </span>
                <h3 className="mt-4 font-serif text-2xl text-forest">{title}</h3>
                <p className="mt-2 text-sm leading-relaxed text-ink/75">{body}</p>
              </article>
            </div>
          ))}
        </div>
      </div>
    </section>
  )
}
