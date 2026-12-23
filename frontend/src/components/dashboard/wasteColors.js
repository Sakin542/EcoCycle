// Colours for waste categories in charts. Known categories keep fixed colours (validated
// for contrast); any other category gets the next colour from the spare palette.
const FIXED = {
  plastic: '#2F8A45',
  paper: '#C9970F',
  glass: '#2E9BD6',
  metal: '#7A3FB0',
  organic: '#A0452A',
  'e-waste': '#D64545',
  'general-waste': '#6B7280',
  textile: '#D9739B',
  hazardous: '#E07B1F',
}
const SPARE = ['#14808C', '#8C6D14', '#5B6BD6', '#9A3B6E', '#4E7A2A']
const assigned = {}

export function categoryColor(slug) {
  if (FIXED[slug]) return FIXED[slug]
  if (!assigned[slug]) assigned[slug] = SPARE[Object.keys(assigned).length % SPARE.length]
  return assigned[slug]
}
