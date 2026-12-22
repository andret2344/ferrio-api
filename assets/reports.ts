import {ReportsPage} from './reports/ReportsPage';

document.addEventListener('DOMContentLoaded', () => {
    const pane = document.querySelector<HTMLElement>('.reports-pane');
    if (pane) {
        new ReportsPage(pane);
    }
});
