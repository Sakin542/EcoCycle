// Icons for waste categories. The keys match backend App\Enums\CategoryIcon:
// an admin can only pick one of these, so every category has a drawing.
const paths = {
  leaf: <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18zM5 21l9-9" />,
  bottle: <path d="M10 2h4v3l1.5 2.5A4 4 0 0116 9.6V20a2 2 0 01-2 2h-4a2 2 0 01-2-2V9.6a4 4 0 01.5-2.1L10 5zM8 12h8M8 17h8" />,
  newspaper: <path d="M4 5h13v14a1 1 0 001 1H5a1 1 0 01-1-1zM17 9h3v10a1 1 0 01-2 0M7 8h7M7 11h7M7 14h4M7 17h4" />,
  'glass-water': <path d="M6 3h12l-1.6 17.1a1 1 0 01-1 .9H8.6a1 1 0 01-1-.9zM6.6 9.5c2-1 3.6-1 5.4 0s3.4 1 5.4 0" />,
  can: <path d="M7 4.5C7 3.7 9.2 3 12 3s5 .7 5 1.5v15c0 .8-2.2 1.5-5 1.5s-5-.7-5-1.5zM7 4.5C7 5.3 9.2 6 12 6s5-.7 5-1.5M7 9h10M7 15h10" />,
  cpu: <path d="M7 7h10v10H7zM10 10h4v4h-4zM10 3v4M14 3v4M10 17v4M14 17v4M3 10h4M3 14h4M17 10h4M17 14h4" />,
  'triangle-alert': <path d="M12 3.5L2.5 20h19zM12 10v4.5M12 17.2v.3" />,
  brick: <path d="M3 6h18v12H3zM3 10h18M3 14h18M9 6v4M15 6v4M6 10v4M12 10v4M18 10v4M9 14v4M15 14v4" />,
  trash: <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5" />,
  shirt: <path d="M8 3l-5 3 2 4 2-1v12h10V9l2 1 2-4-5-3c-.5 1.5-2 2.5-4 2.5S8.5 4.5 8 3z" />,
  recycle: (
    <path d="M7 19H4.8a1.8 1.8 0 01-1.6-2.7L5.2 13M11 19h8.2a1.8 1.8 0 001.6-2.7l-1.2-2M14 16l-3 3 3 3M8.3 7.8l2.1-3.5a1.8 1.8 0 013.1 0l1.3 2.2M13.7 4.1L18 6.3l-1.2 4M8.6 13.1l-3.4-1.5-1.6 4" />
  ),
  package: <path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5zM3 7.5l9 4.5 9-4.5M12 12v9M7.5 5.2l9 4.6" />,
}

export const CATEGORY_ICONS = [
  ['leaf', 'Leaf'],
  ['bottle', 'Bottle'],
  ['newspaper', 'Newspaper'],
  ['glass-water', 'Glass'],
  ['can', 'Can'],
  ['cpu', 'Circuit'],
  ['triangle-alert', 'Warning'],
  ['brick', 'Brick'],
  ['trash', 'Bin'],
  ['shirt', 'Shirt'],
  ['recycle', 'Recycle'],
  ['package', 'Package'],
]

// Soft tints per icon so the grid is easy to scan; text colours keep AA contrast on the tint.
const tones = {
  leaf: 'bg-[#E3EED8] text-[#2F6B2A]',
  bottle: 'bg-[#DCEBF0] text-[#1E5B6E]',
  newspaper: 'bg-[#EFE8D8] text-[#6B5426]',
  'glass-water': 'bg-[#DDEEEA] text-[#1F6356]',
  can: 'bg-[#E6E8EA] text-[#44505A]',
  cpu: 'bg-[#E4E3F1] text-[#433E7A]',
  'triangle-alert': 'bg-[#F8E5CF] text-[#8A4B0F]',
  brick: 'bg-[#F1E0D8] text-[#7A3B23]',
  trash: 'bg-[#E8E6E1] text-[#4D4A43]',
  shirt: 'bg-[#F1E1EA] text-[#7A3159]',
  recycle: 'bg-sage-100 text-forest',
  package: 'bg-[#EEE6DA] text-[#6B4E2A]',
}

export const iconTone = (name) => tones[name] ?? tones.recycle

export default function CategoryIcon({ name, className = 'h-6 w-6' }) {
  return (
    <svg
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      className={className}
      aria-hidden="true"
    >
      {paths[name] ?? paths.recycle}
    </svg>
  )
}

/** Image if the category has one, otherwise its icon on a tinted tile. */
export function CategoryBadge({ category, size = 'h-14 w-14', iconSize = 'h-7 w-7', rounded = 'rounded-2xl' }) {
  if (category.image_url) {
    return <img src={category.image_url} alt="" className={`${size} ${rounded} shrink-0 object-cover ring-1 ring-ink/10`} loading="lazy" />
  }
  return (
    <span className={`grid ${size} ${rounded} shrink-0 place-items-center ${iconTone(category.icon)}`}>
      <CategoryIcon name={category.icon} className={iconSize} />
    </span>
  )
}
