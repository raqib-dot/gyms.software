// Renders the membership card to a PNG entirely client-side: the QR SVG is
// rasterised through a blob image, the rest is drawn on a canvas.

const CARD_WIDTH = 660;
const CARD_HEIGHT = 400;
const SCALE = 2;

const INK = '#16233b';
const MUTED = '#64748b';
const LINE = '#e6eaf2';
const GREEN = '#17a05e';
const AMBER = '#b45309';
const TEAL = '#0eb5b0';

const loadQrImage = (svgMarkup) => new Promise((resolve) => {
    if (!svgMarkup) {
        resolve(null);
        return;
    }

    try {
        const doc = new DOMParser().parseFromString(svgMarkup, 'image/svg+xml');
        const svg = doc.querySelector('svg');
        if (!svg) {
            resolve(null);
            return;
        }

        if (!svg.getAttribute('width')) {
            svg.setAttribute('width', '384');
        }
        if (!svg.getAttribute('height')) {
            svg.setAttribute('height', '384');
        }

        const blob = new Blob([new XMLSerializer().serializeToString(svg)], { type: 'image/svg+xml' });
        const url = URL.createObjectURL(blob);
        const image = new Image();
        image.onload = () => {
            URL.revokeObjectURL(url);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(url);
            resolve(null);
        };
        image.src = url;
    } catch {
        resolve(null);
    }
});

const roundRect = (ctx, x, y, width, height, radius) => {
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.arcTo(x + width, y, x + width, y + height, radius);
    ctx.arcTo(x + width, y + height, x, y + height, radius);
    ctx.arcTo(x, y + height, x, y, radius);
    ctx.arcTo(x, y, x + width, y, radius);
    ctx.closePath();
};

export default async function downloadCardPng(card, t) {
    const qrImage = await loadQrImage(card.qr_svg);

    const canvas = document.createElement('canvas');
    canvas.width = CARD_WIDTH * SCALE;
    canvas.height = CARD_HEIGHT * SCALE;
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        return;
    }
    ctx.scale(SCALE, SCALE);

    const font = (size, weight = 400) => `${weight} ${size}px 'Plus Jakarta Sans', 'Segoe UI', sans-serif`;

    // Card body
    roundRect(ctx, 1, 1, CARD_WIDTH - 2, CARD_HEIGHT - 2, 26);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    ctx.lineWidth = 2;
    ctx.strokeStyle = LINE;
    ctx.stroke();

    const padding = 40;
    const textWidth = CARD_WIDTH - padding * 2 - 200;

    // Gym name
    ctx.fillStyle = TEAL;
    ctx.font = font(15, 800);
    ctx.fillText(card.gym_name.toUpperCase(), padding, padding + 14, textWidth);

    // Member name
    ctx.fillStyle = INK;
    ctx.font = font(30, 800);
    ctx.fillText(card.member_name, padding, padding + 70, textWidth);

    // Detail rows
    let y = padding + 118;
    const detail = (label, value, valueColor = INK) => {
        if (!value) {
            return;
        }
        ctx.fillStyle = MUTED;
        ctx.font = font(12, 600);
        ctx.fillText(label, padding, y);
        ctx.fillStyle = valueColor;
        ctx.font = font(17, 700);
        ctx.fillText(value, padding, y + 24, textWidth);
        y += 58;
    };

    detail(t.member_id, card.member_number);
    detail(t.plan, card.plan_name);
    detail(t.status, card.status_label, card.active ? GREEN : AMBER);

    // QR code
    const qrSize = 180;
    const qrX = CARD_WIDTH - padding - qrSize;
    const qrY = 62;
    roundRect(ctx, qrX - 12, qrY - 12, qrSize + 24, qrSize + 24, 18);
    ctx.strokeStyle = LINE;
    ctx.stroke();
    if (qrImage) {
        ctx.drawImage(qrImage, qrX, qrY, qrSize, qrSize);
    }

    // Validity
    if (card.validity) {
        ctx.textAlign = 'right';
        ctx.fillStyle = MUTED;
        ctx.font = font(12, 600);
        ctx.fillText(card.validity.label, CARD_WIDTH - padding, CARD_HEIGHT - padding - 20);
        ctx.fillStyle = INK;
        ctx.font = font(16, 700);
        ctx.fillText(card.validity.value, CARD_WIDTH - padding, CARD_HEIGHT - padding + 2);
        ctx.textAlign = 'left';
    }

    const link = document.createElement('a');
    link.href = canvas.toDataURL('image/png');
    link.download = 'membership-card.png';
    document.body.appendChild(link);
    link.click();
    link.remove();
}
