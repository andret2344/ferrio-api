/** What works on its own inside a row, so using it must not open the row. */
const INTERACTIVE = 'a, button, input, select, textarea, .dropdown-menu';

function initRowNavigation(): void {
    document.querySelectorAll<HTMLElement>('.tr-holiday-clickable[data-href]').forEach(row => {
        const href = row.dataset.href!;
        row.addEventListener('click', event => {
            if ((event.target as HTMLElement).closest(INTERACTIVE)) {
                return;
            }
            window.location.assign(href);
        });
        row.addEventListener('keydown', event => {
            if ((event.target as HTMLElement).closest(INTERACTIVE)) {
                return;
            }
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                window.location.assign(href);
            }
        });
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initRowNavigation();
});
