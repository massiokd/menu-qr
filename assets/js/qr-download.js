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

    /* Planche A4 : 9 exemplaires en grille 3x3, traits de découpe alignés.
       Construit la feuille (.qr-a4-sheet, voir qr-print.css), l'exporte en
       PDF A4 une page (canvas pleine page 210x297 mm) puis la retire du DOM. */
    function buildA4Sheet(nom, slug, qrDataUrl) {
        const sheet = document.createElement('div');
        sheet.className = 'qr-a4-sheet';

        const grid = document.createElement('div');
        grid.className = 'qr-a4-grid';
        for (let i = 0; i < 9; i++) {
            const cell = document.createElement('div');
            cell.className = 'qr-a4-cell';
            const card = document.createElement('div');
            card.className = 'qr-a4-card';

            const name = document.createElement('div');
            name.className = 'qr-a4-name';
            name.textContent = nom;

            const banner = document.createElement('div');
            banner.className = 'qr-a4-banner';
            banner.textContent = 'Scannez pour voir le menu';

            card.appendChild(name);
            card.appendChild(banner);
            if (qrDataUrl) {
                const img = document.createElement('img');
                img.src = qrDataUrl;
                img.alt = 'QR Code';
                card.appendChild(img);
            }
            if (slug) {
                const slugEl = document.createElement('div');
                slugEl.className = 'qr-a4-slug';
                slugEl.textContent = '/' + slug;
                card.appendChild(slugEl);
            }
            cell.appendChild(card);
            grid.appendChild(cell);
        }
        sheet.appendChild(grid);

        const cuts = document.createElement('div');
        cuts.className = 'qr-a4-cuts';
        ['qr-a4-cut-v qr-a4-cut-v1', 'qr-a4-cut-v qr-a4-cut-v2', 'qr-a4-cut-h qr-a4-cut-h1', 'qr-a4-cut-h qr-a4-cut-h2']
            .forEach(function (cls) {
                const line = document.createElement('div');
                line.className = cls;
                cuts.appendChild(line);
            });
        [['s-v1'], ['s-v2'], ['s-h1'], ['s-h2']].forEach(function (pair) {
            const s = document.createElement('span');
            s.className = 'qr-a4-scissors ' + pair[0];
            s.textContent = '✂';
            cuts.appendChild(s);
        });
        sheet.appendChild(cuts);
        return sheet;
    }

    function exportA4Pdf(data, onDownload) {
        // data : { nom, slug, qrDataUrl, filename }
        if (html2pdfMissing()) return;
        if (onDownload) { try { onDownload(); } catch (e) {} }

        const sheet = buildA4Sheet(data.nom, data.slug, data.qrDataUrl);
        // Hors écran mais rendu : html2canvas a besoin d'un élément mesurable.
        sheet.style.position = 'absolute';
        sheet.style.left = '-9999px';
        sheet.style.top = '0';
        document.body.appendChild(sheet);

        const cleanup = function () { sheet.remove(); };
        setTimeout(function () {
            const worker = html2pdf().set({
                margin: 0, filename: data.filename,
                image: { type: 'jpeg', quality: 1 },
                html2canvas: { scale: 3, useCORS: true, backgroundColor: '#ffffff' },
                jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
            }).from(sheet);

            // On force une seule page A4 exacte : le canvas de la feuille
            // (210x297 mm) est posé tel quel, sans pagination ni zoom parasite.
            worker.toCanvas().get('canvas').then(function (canvas) {
                if (window.jspdf && window.jspdf.jsPDF) {
                    const doc = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait' });
                    doc.addImage(canvas.toDataURL('image/jpeg', 0.95), 'JPEG', 0, 0, 210, 297);
                    doc.save(data.filename);
                    cleanup();
                } else {
                    return worker.save().then(cleanup);
                }
            }).catch(function () { cleanup(); });
        }, 100);
    }

    window.FennecQR = {
        createQr: createQr,
        saveBlob: saveBlob,
        exportCardPng: exportCardPng,
        exportCardPdf: exportCardPdf,
        exportA4Pdf: exportA4Pdf,
        buildA4Sheet: buildA4Sheet
    };
})();
