import { ArrowRight, Bins, Community, LeafBadge, MapPin, Trophy } from './icons'

const services = [
  {
    icon: Bins,
    title: 'Waste Collection',
    body: (
      <>
        Schedule a <strong className="font-semibold text-ink">pickup</strong> for your recyclable and organic waste.
      </>
    ),
  },
  { icon: MapPin, title: 'Recycling Centers', body: 'Find nearby recycling centers and drop-off points.' },
  { icon: LeafBadge, title: 'Track Your Impact', body: "See how much waste you've reduced and your carbon savings." },
  {
    icon: Trophy,
    title: 'Earn Rewards',
    body: (
      <>
        <strong className="font-semibold text-ink">Get points</strong> for your recycling activities and redeem rewards.
      </>
    ),
  },
  { icon: Community, title: 'Build a Greener Community', body: 'Join the movement for a sustainable future.' },
]

export default function Services() {
  return (
    <section id="services" className="border-y border-ink/5 bg-sage-50/70 py-5">
      <div className="container-x grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
        {services.map(({ icon: Icon, title, body }, i) => (
          <div key={title} className="reveal flex" style={{ transitionDelay: `${i * 70}ms` }}>
          <a
            href="#how-it-works"
            className="group flex w-full flex-col rounded-xl bg-sage-100 p-5 shadow-card ring-1 ring-ink/5 transition-[transform,box-shadow,background-color] duration-300 hover:-translate-y-1 hover:bg-sage-200/70 hover:shadow-lg"
          >
            <Icon className="h-12 w-auto self-start transition-transform duration-300 group-hover:scale-110" />
            <h3 className="mt-4 font-serif text-xl text-forest">{title}</h3>
            <p className="mt-2 flex-1 text-sm leading-relaxed text-ink/75">{body}</p>
            <ArrowRight className="mt-3 h-5 w-5 self-end text-forest transition-transform group-hover:translate-x-1" />
          </a>
          </div>
        ))}
      </div>
    </section>
  )
}
