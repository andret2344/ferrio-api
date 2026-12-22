import {DetailPage} from './holidayDetail/DetailPage';

document.addEventListener('DOMContentLoaded', () => {
    const root = document.querySelector<HTMLElement>('[data-page="admin-holiday-detail"]');
    if (root) {
        new DetailPage(root);
    }
});
