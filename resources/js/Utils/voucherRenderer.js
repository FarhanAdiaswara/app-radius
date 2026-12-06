import QRCode from 'qrcode';

export const TEMPLATE_VARIABLES = [
    { token: '{{username}}', desc: 'Kode Voucher / Username' },
    { token: '{{password}}', desc: 'Password user' },
    { token: '{{price}}', desc: 'Harga lengkap (Rp 5.000)' },
    { token: '{{currency}}', desc: 'Mata uang (Rp)' },
    { token: '{{price_number}}', desc: 'Angka harga (5.000)' },
    { token: '{{price_color}}', desc: 'Warna otomatis per nominal' },
    { token: '{{validity}}', desc: 'Masa aktif singkat (1d / 6h)' },
    { token: '{{validity_label}}', desc: 'Label masa aktif (MASA AKTIF : 1 HARI)' },
    { token: '{{timelimit}}', desc: 'Batas durasi pakai' },
    { token: '{{datalimit}}', desc: 'Batas kuota data' },
    { token: '{{rate_limit}}', desc: 'Kecepatan (5M/5M)' },
    { token: '{{profile}}', desc: 'Nama profil / group' },
    { token: '{{hotspot_name}}', desc: 'Nama Hotspot / WiFi' },
    { token: '{{dns_name}}', desc: 'Domain login (hansnetwork.net)' },
    { token: '{{logo}}', desc: 'URL gambar logo aktif' },
    { token: '{{qrcode}}', desc: 'SVG QR Code auto-login' },
    { token: '{{num}}', desc: 'Nomor urut voucher' },
    { token: '{{date}}', desc: 'Tanggal cetak' },
    { token: '{{comment}}', desc: 'Komentar / batch' },
];

export function getPriceColor(price) {
    const val = Math.round(Number(price || 0));
    const map = {
        1000: '#FF1493',
        2000: '#16A34A',
        3000: '#64748B',
        5000: '#EA580C',
        10000: '#D97706',
        15000: '#15803D',
        20000: '#047857',
        25000: '#0284C7',
        30000: '#C026D3',
        50000: '#DC2626',
        70000: '#B91C1C',
        100000: '#4F46E5',
    };
    return map[val] || '#6366F1';
}

export function formatValidityLabel(validity) {
    if (!validity) return '';
    const v = String(validity).trim().toLowerCase();
    if (v.endsWith('d')) return `MASA AKTIF : ${v.slice(0, -1)} HARI`;
    if (v.endsWith('h')) return `MASA AKTIF : ${v.slice(0, -1)} JAM`;
    if (v.endsWith('m')) return `MASA AKTIF : ${v.slice(0, -1)} MENIT`;
    if (v.endsWith('w')) return `MASA AKTIF : ${Number(v.slice(0, -1)) * 7} HARI`;
    return `MASA AKTIF : ${validity.toUpperCase()}`;
}

export function buildHotspotLoginUrl(dnsName, username, password) {
    const cleanHost = String(dnsName || 'hotspot.local')
        .replace(/^https?:\/\//i, '')
        .replace(/\/+$/, '');
    const u = encodeURIComponent(username || '');
    const p = encodeURIComponent(password || username || '');
    return `http://${cleanHost}/login?username=${u}&password=${p}`;
}

export async function generateQrSvg(text) {
    if (!text) return '';
    try {
        return await QRCode.toString(text, {
            type: 'svg',
            margin: 1,
            color: {
                dark: '#000000',
                light: '#ffffff',
            },
        });
    } catch {
        return '';
    }
}

export async function generateQrDataUrl(text, width = 320) {
    if (!text) return '';
    try {
        return await QRCode.toDataURL(text, {
            width,
            margin: 2,
            color: {
                dark: '#000000',
                light: '#ffffff',
            },
        });
    } catch {
        return '';
    }
}

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function applyBlock(html, tag, condition) {
    const regex = new RegExp(`\\{\\{#${tag}\\}\\}([\\s\\S]*?)\\{\\{\\/${tag}\\}\\}`, 'g');
    return html.replace(regex, (_, inner) => (condition ? inner : ''));
}

function sanitizeTemplateHtml(html) {
    return String(html || '')
        .replace(/<\s*(script|iframe|object|embed|applet|svg|math|form|textarea|title|noscript)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/gi, '')
        .replace(/<\s*\/?\s*(script|iframe|object|embed|applet|svg|math|base|meta|link|form)\b[^>]*>/gi, '')
        .replace(/\s+on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '')
        .replace(/(\b(?:href|src|action|formaction|xlink:href)\s*=\s*["']?\s*)(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/gi, '$1#blocked:')
        .replace(/expression\s*\(/gi, 'blocked(')
        .replace(/url\s*\(\s*["']?\s*(?:javascript|vbscript)\s*:/gi, 'url(#blocked:');
}

export async function renderVoucherHtml(templateHtml, voucher, options = {}) {
    const {
        branding = {},
        logoUrl = '',
        showQr = true,
        num = 1,
    } = options;

    const currency = branding.currency || 'Rp';
    const hotspotName = branding.hotspot_name || 'HANS NETWORK';
    const dnsName = branding.dns_name || 'hansnetwork.net';
    const priceNum = Number(voucher.price || 0);
    const formattedPriceNumber = priceNum.toLocaleString('id-ID');
    const formattedPrice = priceNum > 0 ? `${currency} ${formattedPriceNumber}` : 'GRATIS';
    const userMode = voucher.user_mode || (voucher.username === voucher.password ? 'vc' : 'up');
    const loginUrl = buildHotspotLoginUrl(dnsName, voucher.username, voucher.password);
    const qrSvg = showQr ? await generateQrSvg(loginUrl) : '';

    let output = sanitizeTemplateHtml(templateHtml);

    // Evaluate conditional sections
    output = applyBlock(output, 'if_qr', Boolean(showQr && qrSvg));
    output = applyBlock(output, 'if_vc', userMode === 'vc');
    output = applyBlock(output, 'if_up', userMode === 'up');
    output = applyBlock(output, 'if_logo', Boolean(logoUrl));
    output = applyBlock(output, 'if_no_logo', !logoUrl);

    const replacements = {
        '{{username}}': escapeHtml(voucher.username || ''),
        '{{password}}': escapeHtml(voucher.password || voucher.username || ''),
        '{{price}}': escapeHtml(formattedPrice),
        '{{currency}}': escapeHtml(currency),
        '{{price_number}}': escapeHtml(formattedPriceNumber),
        '{{price_color}}': getPriceColor(priceNum),
        '{{validity}}': escapeHtml(voucher.validity || ''),
        '{{validity_label}}': escapeHtml(formatValidityLabel(voucher.validity || '')),
        '{{timelimit}}': escapeHtml(voucher.time_limit || ''),
        '{{datalimit}}': escapeHtml(voucher.data_limit || ''),
        '{{rate_limit}}': escapeHtml(voucher.rate_limit || ''),
        '{{profile}}': escapeHtml(voucher.profile || ''),
        '{{hotspot_name}}': escapeHtml(hotspotName),
        '{{dns_name}}': escapeHtml(dnsName),
        '{{logo}}': escapeHtml(logoUrl || ''),
        '{{login_url}}': escapeHtml(loginUrl),
        '{{num}}': escapeHtml(String(num)),
        '{{date}}': escapeHtml(new Date().toLocaleDateString('id-ID')),
        '{{comment}}': escapeHtml(voucher.comment || ''),
        '{{qrcode}}': qrSvg, // raw SVG generated locally by qrcode library
    };

    for (const [token, value] of Object.entries(replacements)) {
        output = output.split(token).join(value);
    }

    return output;
}
