/* qr-download.js — génération QR + exports (PNG, PDF, QR seul, PDF A4 x9).
   Partagé entre admin/settings.php (gérant) et super_admin.php.
   Dépendances CDN : qr-code-styling (QRCodeStyling) et html2pdf (html2pdf, window.jspdf). */
(function () {
    'use strict';

    // Enregistre un fichier (sur iPhone : feuille de partage « Enregistrer l'image »).
    function saveBlob(blob, filename, onDownload) {
        if (onDownload) { try { onDownload(); } catch (e) {} }
        const file = new File([blob], filename, { type: blob.type });
        if (/iPhone|iPad|iPod/i.test(navigator.userAgent) && navigator.canShare && navigator.canShare({ files: [file] })) {
            navigator.share({ files: [file] }).catch(function () {});
            return;
        }
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = filename;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
    }

    /* Crée le QR dans `container` avec les options historiques du site.
       opts : { container, menuUrl, logoUrl, canvasSize }.
       Renvoie { ready (Promise), getQrCode(), downloadQrOnly(name), getDataUrl() }. */
    function createQr(opts) {
        const container = opts.container;
        let qrCode = null;

        function styleCanvas() {
            if (opts.canvasSize) {
                const canvas = container.querySelector('canvas');
                if (canvas) {
                    canvas.style.width = opts.canvasSize + 'px';
                    canvas.style.height = opts.canvasSize + 'px';
                }
            }
        }

        function render(image) {
            qrCode = new QRCodeStyling({
                width: 600, height: 600, data: opts.menuUrl, margin: 10,
                qrOptions: { typeNumber: 0, mode: "Byte", errorCorrectionLevel: "H" },
                imageOptions: { hideBackgroundDots: true, imageSize: 0.4, margin: 4, crossOrigin: "anonymous" },
                dotsOptions: { color: "#18181b", type: "rounded" },
                backgroundOptions: { color: "#ffffff" },
                cornersSquareOptions: { color: "#c2410c", type: "extra-rounded" },
                cornersDotOptions: { color: "#c2410c", type: "dot" },
                image: image
            });
            container.innerHTML = '';
            let result;
            try { result = qrCode.append(container); } catch (e) { result = Promise.reject(e); }
            return Promise.resolve(result).catch(function () {
                // Logo illisible (CORS…) : on réessaie sans logo, comme avant.
                if (image) return render('');
            }).then(styleCanvas);
        }

        const ready = render(opts.logoUrl || '');

        return {
            ready: ready,
            getQrCode: function () { return qrCode; },
            downloadQrOnly: function (name, onDownload) {
                if (onDownload) { try { onDownload(); } catch (e) {} }
                return qrCode.download({ name: name, extension: 'png' });
            },
            // Image PNG du QR tel qu'affiché (logo inclus), pour réutilisation (A4).
            getDataUrl: function () {
                return ready.then(function () {
                    const canvas = container.querySelector('canvas');
                    return canvas ? canvas.toDataURL('image/png') : null;
                });
            }
        };
    }

    function html2pdfMissing() {
        if (typeof html2pdf === 'undefined') { alert('Chargement en cours, réessayez dans un instant.'); return true; }
        return false;
    }

    // PNG haute définition d'une carte complète (élément déjà dans le DOM).
    function exportCardPng(element, filename, onDownload) {
        if (html2pdfMissing()) return;
        setTimeout(function () {
            html2pdf().set({
                margin: 0,
                html2canvas: { scale: 4, useCORS: true, backgroundColor: '#ffffff', scrollX: 0, scrollY: 0 },
                jsPDF: { unit: 'px', format: [element.offsetWidth, element.offsetHeight], orientation: 'portrait' }
            }).from(element).toCanvas().get('canvas').then(function (canvas) {
                canvas.toBlob(function (blob) { saveBlob(blob, filename, onDownload); }, 'image/png');
            });
        }, 100);
    }

    // PDF d'une carte complète (format px = taille de l'élément, comme avant).
    function exportCardPdf(element, filename, onDownload) {
        if (html2pdfMissing()) return;
        if (onDownload) { try { onDownload(); } catch (e) {} }
        setTimeout(function () {
            html2pdf().set({
                margin: 0, filename: filename,
                image: { type: 'jpeg', quality: 1 },
                html2canvas: { scale: 3, useCORS: true, letterRendering: true, scrollX: 0, scrollY: 0 },
                jsPDF: { unit: 'px', format: [element.offsetWidth, element.offsetHeight], orientation: 'portrait' }
            }).from(element).save();
        }, 100);
    }

    /* Planche A4 : 9 pièces de 65 x 84 mm en grille 3x3 (195 x 252 mm),
       centrée sur la page (marges 7,5 mm latérales, 22,5 mm haut/bas),
       traits de découpe aux frontières exactes des pièces.
       La feuille est dessinée sur un canvas 300 dpi (composition déterministe :
       pas de capture DOM, qui donnait une page vide quand l'élément est
       hors écran), puis posée en pleine page 210 x 297 mm dans le PDF. */
    function roundedRectPath(ctx, x, y, w, h, r) {
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.lineTo(x + w - r, y);
        ctx.quadraticCurveTo(x + w, y, x + w, y + r);
        ctx.lineTo(x + w, y + h - r);
        ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
        ctx.lineTo(x + r, y + h);
        ctx.quadraticCurveTo(x, y + h, x, y + h - r);
        ctx.lineTo(x, y + r);
        ctx.quadraticCurveTo(x, y, x + r, y);
        ctx.closePath();
    }

    // Nom sur 2 lignes max, ellipsis si trop long pour la pièce.
    function wrapName(ctx, text, maxWidth) {
        const words = String(text || '').split(/\s+/).filter(Boolean);
        if (!words.length) return [''];
        const lines = [];
        let current = '';
        for (const word of words) {
            const trial = current ? current + ' ' + word : word;
            if (current && ctx.measureText(trial).width > maxWidth) {
                lines.push(current);
                current = word;
            } else {
                current = trial;
            }
        }
        if (current) lines.push(current);
        if (lines.length <= 2) return lines;
        let second = lines.slice(1).join(' ');
        while (second.length > 1 && ctx.measureText(second + '…').width > maxWidth) {
            second = second.slice(0, -1);
        }
        return [lines[0], second.trim() + '…'];
    }

    function exportA4Pdf(data, onDownload) {
        // data : { nom, slug, qrDataUrl, filename }
        // jsPDF est chargé explicitement (CDN) par les pages ; si jamais il
        // manque, on retombe sur html2pdf plus bas plutôt que de bloquer.
        if ((!window.jspdf || !window.jspdf.jsPDF) && typeof html2pdf === 'undefined') { alert('Chargement en cours, réessayez dans un instant.'); return; }
        if (!data.qrDataUrl) { alert('Le QR code n’est pas encore prêt, réessayez dans un instant.'); return; }
        if (onDownload) { try { onDownload(); } catch (e) {} }

        const img = new Image();
        img.onload = function () { drawA4AndSave(img); };
        img.onerror = function () { alert('Le QR code n’a pas pu être lu, réessayez dans un instant.'); };
        img.src = data.qrDataUrl;

        function drawA4AndSave(qrImg) {
            const MM = 300 / 25.4; // 300 dpi
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(210 * MM);
            canvas.height = Math.round(297 * MM);
            const ctx = canvas.getContext('2d');

            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);

            const cellW = 65 * MM, cellH = 84 * MM;
            const gridX = 7.5 * MM, gridY = 22.5 * MM;
            const qrSize = 45 * MM;

            for (let row = 0; row < 3; row++) {
                for (let col = 0; col < 3; col++) {
                    const x = gridX + col * cellW;
                    const y = gridY + row * cellH;

                    // La pièce elle-même : fond + bordure pleine cellule.
                    roundedRectPath(ctx, x, y, cellW, cellH, 2 * MM);
                    ctx.fillStyle = '#ffffff';
                    ctx.fill();
                    ctx.strokeStyle = '#18181b';
                    ctx.lineWidth = 0.45 * MM;
                    ctx.stroke();

                    // Nom (2 lignes max, centré, zone fixe pour l'alignement).
                    ctx.fillStyle = '#18181b';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'top';
                    ctx.font = '800 ' + Math.round(11 / 72 * 300) + 'px Arial, sans-serif';
                    const nameLines = wrapName(ctx, data.nom, cellW - 6 * MM);
                    const lineH = (11 / 72 * 300) * 1.2;
                    nameLines.forEach(function (line, i) {
                        ctx.fillText(line, x + cellW / 2, y + 5 * MM + i * lineH);
                    });

                    // Bandeau.
                    const bannerY = y + 17.5 * MM, bannerH = 8 * MM;
                    roundedRectPath(ctx, x + 3 * MM, bannerY, cellW - 6 * MM, bannerH, 1.5 * MM);
                    ctx.fillStyle = '#18181b';
                    ctx.fill();
                    ctx.fillStyle = '#ffffff';
                    ctx.font = '800 ' + Math.round(8 / 72 * 300) + 'px Arial, sans-serif';
                    ctx.textBaseline = 'middle';
                    ctx.fillText('Scannez pour voir le menu', x + cellW / 2, bannerY + bannerH / 2);

                    // QR code.
                    ctx.drawImage(qrImg, x + (cellW - qrSize) / 2, y + 28.5 * MM, qrSize, qrSize);

                    // Slug du menu, sous le QR.
                    if (data.slug) {
                        ctx.fillStyle = '#52525b';
                        ctx.font = '400 ' + Math.round(7 / 72 * 300) + 'px Arial, sans-serif';
                        ctx.textBaseline = 'top';
                        ctx.fillText('/' + data.slug, x + cellW / 2, y + 75 * MM);
                    }
                }
            }

            // Traits de découpe : pointillés sur les frontières des pièces
            // (x = 72,5 / 137,5 mm ; y = 106,5 / 190,5 mm) et pourtour extérieur.
            ctx.save();
            ctx.strokeStyle = '#a1a1aa';
            ctx.lineWidth = 0.25 * MM;
            ctx.setLineDash([2.2 * MM, 1.6 * MM]);
            ctx.strokeRect(gridX, gridY, cellW * 3, cellH * 3);
            ctx.beginPath();
            [1, 2].forEach(function (i) {
                ctx.moveTo(gridX + i * cellW, gridY);
                ctx.lineTo(gridX + i * cellW, gridY + cellH * 3);
                ctx.moveTo(gridX, gridY + i * cellH);
                ctx.lineTo(gridX + cellW * 3, gridY + i * cellH);
            });
            ctx.stroke();
            ctx.restore();

            // Repères ciseaux au départ de chaque trait interne.
            ctx.fillStyle = '#71717a';
            ctx.font = Math.round(3.5 * MM) + 'px Arial, sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            const scissor = function (sx, sy) {
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(sx - 2.5 * MM, sy - 2.5 * MM, 5 * MM, 5 * MM);
                ctx.fillStyle = '#71717a';
                ctx.fillText('✂', sx, sy);
            };
            [1, 2].forEach(function (i) {
                scissor(gridX + i * cellW, gridY - 1 * MM);
                scissor(gridX - 1 * MM, gridY + i * cellH);
            });

            if (window.jspdf && window.jspdf.jsPDF) {
                const doc = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait' });
                doc.addImage(canvas.toDataURL('image/jpeg', 0.95), 'JPEG', 0, 0, 210, 297);
                doc.save(data.filename);
            } else {
                // Repli sans jsPDF global : html2pdf sait paginer un canvas en A4.
                html2pdf().set({
                    margin: 0, filename: data.filename,
                    image: { type: 'jpeg', quality: 0.95 },
                    jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
                }).from(canvas).save();
            }
        }
    }

    window.FennecQR = {
        createQr: createQr,
        saveBlob: saveBlob,
        exportCardPng: exportCardPng,
        exportCardPdf: exportCardPdf,
        exportA4Pdf: exportA4Pdf
    };
})();
