/**
 * Pure formatting of a report for the moderation modal: the device pills and the text lines. No DOM;
 * every value that comes from a report is escaped before it becomes markup.
 */

interface PlatformMeta {
    readonly label: string;
    readonly icon: string;
}

const PLATFORM_META: Record<string, PlatformMeta> = {
    android: {label: 'Android', icon: 'bi-android2'},
    ios: {label: 'iOS', icon: 'bi-apple'},
    web: {label: 'Web', icon: 'bi-globe'},
    api: {label: 'API', icon: 'bi-braces'},
    unknown: {label: 'Unknown', icon: 'bi-question-circle'},
};

const REGIONAL_INDICATOR_A = 0x1F1E6;
const REGIONAL_INDICATOR_Z = 0x1F1FF;

export interface DeviceInfo {
    readonly platform: string;
    readonly realDevice: string;
    readonly deviceCountry: string;
    readonly osVersion: string;
    readonly appVersion: string;
    readonly appBuild: string;
}

export function escapeHtml(value: string): string {
    return value
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/** "WRONG_DATE" -> "Wrong date". */
export function formatReportType(raw: string): string {
    if (!raw) {
        return '';
    }
    const spaced = raw.toLowerCase().replace(/_/g, ' ');
    return spaced.charAt(0).toUpperCase() + spaced.slice(1);
}

export function formatUserLine(name: string, email: string): string {
    if (name && email) {
        return `${name} (${email})`;
    }
    return name || email || '';
}

/** The flag emoji of a two-letter country code, or '' when it is not one. */
export function flagEmoji(iso: string): string {
    if (!iso || iso.length !== 2) {
        return '';
    }
    const codes = iso.toUpperCase().split('').map(c => REGIONAL_INDICATOR_A + c.charCodeAt(0) - 'A'.charCodeAt(0));
    if (codes.some(code => code < REGIONAL_INDICATOR_A || code > REGIONAL_INDICATOR_Z)) {
        return '';
    }
    return String.fromCodePoint(...codes);
}

export function appLabel(version: string, build: string): string {
    if (!version && !build) {
        return '';
    }
    let label = version ? `v${version}` : '';
    if (build) {
        label = label ? `${label} (${build})` : `build ${build}`;
    }
    return label;
}

/**
 * One metadata pill. An empty `text` shows a muted dash, so a missing datum reads differently from a
 * value that is literally "unknown".
 */
function metaPill(icon: string, text: string, title: string, extraClass = ''): string {
    const empty = !text;
    const cls = `device-pill ${empty ? 'device-pill-empty ' : ''}${extraClass}`.trim();
    const body = empty ? '—' : escapeHtml(text);
    return `<span class='${cls}' title='${escapeHtml(title)}'><i class='bi ${icon}'></i><span>${body}</span></span>`;
}

function platformPill(raw: string): string {
    const meta = PLATFORM_META[raw];
    if (meta) {
        return metaPill(meta.icon, meta.label, 'Platform', `platform-icon-${raw}`);
    }
    return metaPill('bi-question-circle', raw, 'Platform', 'platform-icon-unknown');
}

function countryPill(iso: string): string {
    if (!iso) {
        return metaPill('bi-geo-alt', '', 'Device country');
    }
    const flag = flagEmoji(iso);
    const label = escapeHtml(iso.toUpperCase());
    if (flag) {
        return `<span class='device-pill' title='Device country'><span class='device-country-flag' aria-hidden='true'>${flag}</span><span>${label}</span></span>`;
    }
    return `<span class='device-pill' title='Device country'><i class='bi bi-geo-alt'></i><span>${label}</span></span>`;
}

/** The fixed set of device slots, every one always rendered. */
export function devicePillsHtml(device: DeviceInfo): string {
    return [
        platformPill(device.platform),
        metaPill('bi-phone', device.realDevice, 'Device'),
        countryPill(device.deviceCountry),
        metaPill('bi-cpu', device.osVersion ? `OS ${device.osVersion}` : '', 'OS version'),
        metaPill('bi-box-seam', appLabel(device.appVersion, device.appBuild), 'App version'),
    ].join('');
}
