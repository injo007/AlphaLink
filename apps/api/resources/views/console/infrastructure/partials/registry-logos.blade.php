<script>
    window.alphaLinkRegistryLogoSvg = window.alphaLinkRegistryLogoSvg || function (type, size = 18) {
        const key = String(type || '').toLowerCase().trim();
        const px = Number(size) || 18;
        const attrs = `width="${px}" height="${px}" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="display:inline-block;vertical-align:middle;flex-shrink:0;"`;

        if (key === 'cloudflare') {
            return `<svg ${attrs}><path d="M16.5 18H7.2C4.88 18 3 16.21 3 14c0-2.05 1.61-3.74 3.68-3.97C7.39 7.2 9.98 5.2 13 5.2c3.28 0 5.99 2.42 6.38 5.54 1.54.34 2.62 1.65 2.62 3.26 0 2.21-1.84 4-4.1 4H16.5Z" fill="#F38020"/><path d="M16.8 18h-5.6c-.45 0-.8-.35-.8-.8 0-.4.3-.75.7-.8l5.7-.7c1.1 0 2 .9 2 2 0 .17-.03.3-.08.3H16.8Z" fill="#FAAE40"/></svg>`;
        }

        if (key === 'godaddy') {
            return `<svg ${attrs}><path d="M12 4.5c-2.2 0-4.1 1.15-5.2 2.9-.55.88-1.45 1.4-2.45 1.4-1.3 0-2.35 1.05-2.35 2.35 0 2.55 2.15 4.85 5.4 4.85 1.9 0 3.55-.85 4.6-2.15 1.05 1.3 2.7 2.15 4.6 2.15 3.25 0 5.4-2.3 5.4-4.85 0-1.3-1.05-2.35-2.35-2.35-1 0-1.9-.52-2.45-1.4C16.1 5.65 14.2 4.5 12 4.5Z" stroke="#00A4A6" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="12" r="1.4" fill="#1BDBDB"/></svg>`;
        }

        if (key === 'namecheap') {
            return `<svg ${attrs}><path d="M4.2 17.5L8.6 6.5h2.9l4.2 7.2L17.4 6.5h2.4l-4.4 11h-2.9l-4.2-7.2-1.7 7.2H4.2Z" fill="#DE3723"/><path d="M15.4 17.5l4.4-11h-2.4l-1.7 7.2 2.9 3.8h-3.2Z" fill="#FF6B2C"/></svg>`;
        }

        if (key === 'dynadot') {
            return `<svg ${attrs}><rect x="2.5" y="2.5" width="19" height="19" rx="5" fill="#1A73E8"/><path d="M8.2 7.2h4.1c3.1 0 5.2 1.95 5.2 4.8s-2.1 4.8-5.2 4.8H8.2V7.2Zm2.4 2.1v5.4h1.65c1.75 0 2.85-1.05 2.85-2.7s-1.1-2.7-2.85-2.7H10.6Z" fill="#FFFFFF"/><circle cx="17.8" cy="6.6" r="1.4" fill="#38BDF8"/></svg>`;
        }

        return `<svg ${attrs}><circle cx="12" cy="12" r="8.5" stroke="#94A3B8" stroke-width="1.8"/><path d="M3.8 12h16.4M12 3.5c2.4 2.3 3.7 5.3 3.7 8.5s-1.3 6.2-3.7 8.5c-2.4-2.3-3.7-5.3-3.7-8.5s1.3-6.2 3.7-8.5Z" stroke="#94A3B8" stroke-width="1.5"/></svg>`;
    };

    window.alphaLinkRegistryBadge = window.alphaLinkRegistryBadge || function (type, label = null, size = 16) {
        const key = String(type || '').toLowerCase().trim();
        const text = label ? String(label) : key.toUpperCase();
        const safeText = $('<div>').text(text).html();
        const svg = window.alphaLinkRegistryLogoSvg(key, size);

        return `<span class="badge-command-pill d-inline-flex align-items-center" style="gap: 6px; font-weight: 700;">${svg}<span>${safeText}</span></span>`;
    };
</script>
