import QRCode from 'qrcode'

function renderKioskQrCodes() {
  const canvases = document.querySelectorAll('canvas[data-kiosk-qr]')
  if (!canvases.length) return

  canvases.forEach((canvas) => {
    const url = canvas.getAttribute('data-kiosk-qr') || ''
    if (!url) return

    const widthAttr = Number(canvas.getAttribute('width') || 160)
    const width = Number.isFinite(widthAttr) && widthAttr > 0 ? widthAttr : 160

    try {
      QRCode.toCanvas(
        canvas,
        url,
        {
          width,
          margin: 1,
          errorCorrectionLevel: 'M',
        },
        (err) => {
          if (!err) return

          // eslint-disable-next-line no-console
          console.warn('[kiosk] QR render failed for:', url, err)

          // Visible fallback (helps when console access is limited).
          const fallback = document.createElement('div')
          fallback.className =
            'text-xs text-red-600 dark:text-red-400 w-[160px] h-[160px] flex items-center justify-center text-center'
          fallback.textContent = 'QR render failed'
          canvas.replaceWith(fallback)
        },
      )
    } catch (err) {
      // eslint-disable-next-line no-console
      console.warn('[kiosk] QR render threw for:', url, err)

      const fallback = document.createElement('div')
      fallback.className =
        'text-xs text-red-600 dark:text-red-400 w-[160px] h-[160px] flex items-center justify-center text-center'
      fallback.textContent = 'QR render failed'
      canvas.replaceWith(fallback)
    }
  })
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', renderKioskQrCodes)
} else {
  renderKioskQrCodes()
}

// A second attempt after full load helps with pages that hydrate late.
window.addEventListener('load', renderKioskQrCodes)
