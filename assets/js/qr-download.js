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
            // Modèle d'origine (carte gérant : 300 px de large, ~395 px de haut
            // avec un nom sur 1 ligne, ~420 px sur 2 lignes — voir
            // admin/settings.php + admin.css), mis à l'échelle uniforme u pour
            // remplir la pièce (inset 1 mm : cible 63 x 82 mm), selon le nombre
            // de lignes RÉEL du nom : aucune distorsion, et un nom sur 1 ligne
            // donne une carte aussi grande que l'originale à cette taille.
            // Toutes les mesures ci-dessous sont en px du modèle, multipliées par u.
            let u = (63 * MM) / 300;
            let finalNameLines = [''];
            for (let iter = 0; iter < 3; iter++) {
                ctx.font = '800 ' + Math.round(20 * u) + 'px Arial, sans-serif';
                finalNameLines = wrapName(ctx, data.nom, 252 * u);
                const designH = 395 + (finalNameLines.length - 1) * 25;
                const nextU = Math.min((63 * MM) / 300, (82 * MM) / designH);
                if (Math.abs(nextU - u) < 0.01) { u = nextU; break; }
                u = nextU;
            }
            ctx.font = '800 ' + Math.round(20 * u) + 'px Arial, sans-serif';
            finalNameLines = wrapName(ctx, data.nom, 252 * u);
            const designH = 395 + (finalNameLines.length - 1) * 25;
            u = Math.min((63 * MM) / 300, (82 * MM) / designH);
            const cardW = 300 * u, cardH = designH * u;
            const utensilsPath = (typeof Path2D !== 'undefined')
                ? new Path2D('M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2M7 2v20M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7')
                : null;
            const scanPath = (typeof Path2D !== 'undefined')
                ? new Path2D('M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2M7 12h10')
                : null;

            for (let row = 0; row < 3; row++) {
                for (let col = 0; col < 3; col++) {
                    const x = gridX + col * cellW;
                    const y = gridY + row * cellH;
                    const cx = x + (cellW - cardW) / 2;
                    const cy = y + (cellH - cardH) / 2;
                    const centerX = cx + cardW / 2;
                    const contentX = cx + 25 * u, contentW = 252 * u;

                    // Fond de la carte + pois (motif d'origine), clippés au cadre extérieur.
                    roundedRectPath(ctx, cx, cy, cardW, cardH, 22 * u);
                    ctx.fillStyle = '#fafafa';
                    ctx.fill();
                    ctx.save();
                    roundedRectPath(ctx, cx, cy, cardW, cardH, 22 * u);
                    ctx.clip();
                    ctx.fillStyle = '#cfcfd4';
                    for (let dx = 7 * u; dx < cardW; dx += 14 * u) {
                        for (let dy = 7 * u; dy < cardH; dy += 14 * u) {
                            ctx.beginPath();
                            ctx.arc(cx + dx, cy + dy, 1.2 * u, 0, Math.PI * 2);
                            ctx.fill();
                        }
                    }
                    ctx.restore();

                    // Bordure extérieure puis cadre intérieur en pointillés.
                    roundedRectPath(ctx, cx, cy, cardW, cardH, 22 * u);
                    ctx.strokeStyle = '#18181b';
                    ctx.lineWidth = 2 * u;
                    ctx.stroke();
                    roundedRectPath(ctx, cx + 8 * u, cy + 8 * u, cardW - 16 * u, cardH - 16 * u, 17 * u);
                    ctx.strokeStyle = '#a1a1aa';
                    ctx.lineWidth = 1 * u;
                    ctx.setLineDash([4 * u, 4 * u]);
                    ctx.stroke();
                    ctx.setLineDash([]);

                    // Ornement : ligne — couverts — ligne.
                    const contentY = cy + 23 * u;
                    const ornCenterY = contentY + 10 * u;
                    ctx.strokeStyle = '#d4d4d8';
                    ctx.lineWidth = 1 * u;
                    ctx.beginPath();
                    ctx.moveTo(contentX, ornCenterY);
                    ctx.lineTo(centerX - 18 * u, ornCenterY);
                    ctx.moveTo(centerX + 18 * u, ornCenterY);
                    ctx.lineTo(contentX + contentW, ornCenterY);
                    ctx.stroke();
                    if (utensilsPath) {
                        ctx.save();
                        ctx.translate(centerX - 10 * u, contentY);
                        ctx.scale(20 * u / 24, 20 * u / 24);
                        ctx.strokeStyle = '#18181b';
                        ctx.lineWidth = 2;
                        ctx.lineCap = 'round';
                        ctx.lineJoin = 'round';
                        ctx.stroke(utensilsPath);
                        ctx.restore();
                    }

                    // Nom (lignes réelles, telles que dans le modèle).
                    const nameTop = contentY + 24 * u;
                    ctx.fillStyle = '#18181b';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'top';
                    ctx.font = '800 ' + Math.round(20 * u) + 'px Arial, sans-serif';
                    finalNameLines.forEach(function (line, i) {
                        ctx.fillText(line, centerX, nameTop + i * 25 * u);
                    });

                    // Bandeau noir : icône scan + texte, centrés ensemble.
                    const bannerY = nameTop + finalNameLines.length * 25 * u + 8 * u;
                    const bannerH = 34 * u;
                    roundedRectPath(ctx, contentX, bannerY, contentW, bannerH, 10 * u);
                    ctx.fillStyle = '#18181b';
                    ctx.fill();
                    ctx.font = '800 ' + Math.round(14 * u) + 'px Arial, sans-serif';
                    const bannerText = 'Scannez pour voir le menu';
                    const bannerTextW = ctx.measureText(bannerText).width;
                    const bannerStartX = centerX - (18 * u + 8 * u + bannerTextW) / 2;
                    if (scanPath) {
                        ctx.save();
                        ctx.translate(bannerStartX, bannerY + (bannerH - 18 * u) / 2);
                        ctx.scale(18 * u / 24, 18 * u / 24);
                        ctx.strokeStyle = '#ffffff';
                        ctx.lineWidth = 2.2;
                        ctx.lineCap = 'round';
                        ctx.lineJoin = 'round';
                        ctx.stroke(scanPath);
                        ctx.restore();
                    }
                    ctx.fillStyle = '#ffffff';
                    ctx.textAlign = 'left';
                    ctx.textBaseline = 'middle';
                    ctx.fillText(bannerText, bannerStartX + 26 * u, bannerY + bannerH / 2);
                    ctx.textAlign = 'center';

                    // QR code (240 px du modèle) et ses coins en équerre.
                    const frameX = centerX - 120 * u;
                    const frameY = bannerY + bannerH + 16 * u;
                    ctx.drawImage(qrImg, frameX, frameY, 240 * u, 240 * u);
                    const o = 9 * u, a = 24 * u, r = 10 * u;
                    const fx2 = frameX + 240 * u, fy2 = frameY + 240 * u;
                    ctx.strokeStyle = '#18181b';
                    ctx.lineWidth = 3 * u;
                    ctx.beginPath();
                    ctx.moveTo(frameX - o, frameY - o + a);
                    ctx.lineTo(frameX - o, frameY - o + r);
                    ctx.quadraticCurveTo(frameX - o, frameY - o, frameX - o + r, frameY - o);
                    ctx.lineTo(frameX - o + a, frameY - o);
                    ctx.moveTo(fx2 + o - a, frameY - o);
                    ctx.lineTo(fx2 + o - r, frameY - o);
                    ctx.quadraticCurveTo(fx2 + o, frameY - o, fx2 + o, frameY - o + r);
                    ctx.lineTo(fx2 + o, frameY - o + a);
                    ctx.moveTo(fx2 + o, fy2 + o - a);
                    ctx.lineTo(fx2 + o, fy2 + o - r);
                    ctx.quadraticCurveTo(fx2 + o, fy2 + o, fx2 + o - r, fy2 + o);
                    ctx.lineTo(fx2 + o - a, fy2 + o);
                    ctx.moveTo(frameX - o + a, fy2 + o);
                    ctx.lineTo(frameX - o + r, fy2 + o);
                    ctx.quadraticCurveTo(frameX - o, fy2 + o, frameX - o, fy2 + o - r);
                    ctx.lineTo(frameX - o, fy2 + o - a);
                    ctx.stroke();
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
                scissor(gridX + i * cellW, gridY - 3.5 * MM);
                scissor(gridX - 3.5 * MM, gridY + i * cellH);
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
