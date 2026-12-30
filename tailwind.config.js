/** @type {import('tailwindcss').Config} */
module.exports = {
    content: ['./resources/views/**/*.blade.php'],
    // Built from a variable in database/show.blade.php, so the scan can't see them.
    safelist: ['sky', 'violet', 'emerald', 'slate'].flatMap((color) => [
        `hover:border-${color}-400`,
        `bg-${color}-50`,
        `group-hover:bg-${color}-100`,
        `group-hover:text-${color}-700`,
    ]),
};
