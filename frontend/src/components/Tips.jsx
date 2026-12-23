import { Bag, Compost, Jar, Recycle, Sprig } from './icons'
import { BigLeaf } from './illustrations'
import { Highlight, SplitWords } from './AnimatedText'

const tips = [
  { icon: Jar, text: 'Use reusable containers' },
  { icon: Bag, text: 'Choose products with less packaging' },
  { icon: Compost, text: 'Compost organic waste' },
  { icon: Recycle, text: 'Recycle whenever possible' },
]

export default function Tips() {
  return (
    <section id="tips" className="relative overflow-hidden bg-sage-100/80">
      {/* organic green swoosh */}
      <svg viewBox="0 0 300 140" className="absolute -left-10 bottom-0 h-32 w-72 sm:h-40 sm:w-80" aria-hidden="true">
        <path d="M0 40C60 10 120 30 170 70s90 60 130 70H0z" fill="#5C8A4E" opacity=".9" />
      </svg>
      <BigLeaf className="absolute bottom-6 left-6 hidden h-20 w-20 animate-sway md:block" />

      <div className="container-x relative grid grid-cols-1 items-center gap-8 py-10 lg:grid-cols-[1.15fr_2fr]">
        <div className="reveal md:pl-20">
          <h2 className="font-serif text-3xl text-forest sm:text-[34px]">
            <SplitWords text="Sustainable Living Tips" />
          </h2>
          <p className="para mt-1 text-sm text-ink/70">
            Small changes in your daily life can make a <Highlight>big difference</Highlight>.
          </p>
        </div>
        <ul className="reveal grid grid-cols-2 gap-6 md:grid-cols-4 [transition-delay:120ms]">
          {tips.map(({ icon: Icon, text }) => (
            <li key={text} className="group flex items-center gap-3">
              <span className="grid h-12 w-12 shrink-0 place-items-center transition-transform duration-300 group-hover:-translate-y-1">
                <Icon className="h-10 w-10" />
              </span>
              <span className="text-[13px] leading-snug text-ink/75">{text}</span>
            </li>
          ))}
        </ul>
      </div>
      <Sprig className="absolute bottom-2 right-4 hidden h-14 w-12 rotate-[30deg] lg:block" />
    </section>
  )
}
