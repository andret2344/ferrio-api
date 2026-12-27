import './styles/app.scss';
import * as bootstrap from 'bootstrap';
import axios from 'axios';
import './csrfProtection';
import './reports';
import './rowNavigation';
import './holidayList';
import './sidebar';
import './holidayDetail';
import './languages';
import './users';
import './charts';
import './holidayImport';
import './agents';
import './corrections';
import './search';
import './localTime';

(window as any).axios = axios;
(window as any).bootstrap = bootstrap;

document.addEventListener('DOMContentLoaded', () => {
    const triggers = document.querySelectorAll<HTMLElement>('[data-bs-toggle="tooltip"]');
    triggers.forEach(el => bootstrap.Tooltip.getOrCreateInstance(el));
});
