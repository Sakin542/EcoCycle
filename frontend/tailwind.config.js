/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{js,jsx}'],
  theme: {
    extend: {
      colors: {
        cream: '#F4F2EA',
        sage: {
          50: '#F0F2E8',
          100: '#E8ECDD',
          200: '#D7E0C6',
          400: '#8FB07A',
          600: '#5C8A4E',
        },
        forest: {
          DEFAULT: '#1F4A2E',
          700: '#1A3F27',
          800: '#143220',
          900: '#0F2618',
        },
        leaf: '#22A045',
        ink: '#1C2A20',
      },
      fontFamily: {
        serif: ['"DM Serif Display"', 'Georgia', 'serif'],
        sans: ['Inter', 'system-ui', 'sans-serif'],
        hand: ['Caveat', 'cursive'],
      },
      boxShadow: {
        card: '0 1px 2px rgba(28,42,32,.04), 0 8px 24px -12px rgba(28,42,32,.18)',
      },
      keyframes: {
        sway: {
          '0%,100%': { transform: 'rotate(-3deg)' },
          '50%': { transform: 'rotate(3deg)' },
        },
        float: {
          '0%,100%': { transform: 'translateY(0)' },
          '50%': { transform: 'translateY(-8px)' },
        },
        spinSlow: { to: { transform: 'rotate(360deg)' } },
      },
      animation: {
        sway: 'sway 5s ease-in-out infinite',
        float: 'float 6s ease-in-out infinite',
        'spin-slow': 'spinSlow 30s linear infinite',
      },
    },
  },
  plugins: [],
}
