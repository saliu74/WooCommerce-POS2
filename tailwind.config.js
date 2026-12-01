/**
 * Tailwind config for the POS terminal. Mirrors the inline config the
 * terminal used with the Tailwind Play CDN. Rebuild the CSS after changing
 * classes in templates/pos-terminal.php:  npm run build:css
 *
 * @type {import('tailwindcss').Config}
 */
module.exports = {
  content: ['./templates/**/*.php'],
  darkMode: 'class',
  theme: {
    extend: {
      colors: {
        brand: { 500: '#6366f1', 600: '#4f46e5' },
      },
    },
  },
};
