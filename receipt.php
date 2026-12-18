<?php
// receipt.php — affiche la FACTURE d'un paiement validé (adresse conservée : les anciens liens e-mail continuent de marcher).
require 'config/db.php';
require_once 'config/invoice.php';

$id  = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$sig = (string)($_GET['sig'] ?? '');
$secretSign = getenv('RECEIPT_SIGN_SECRET');
if (!$secretSign) {
    http_response_code(500);
    exit('Configuration de sécurité manquante.');
}
$expectedSig = hash_hmac('sha256', (string)$id, $secretSign);
if ($id <= 0 || !hash_equals($expectedSig, $sig)) {
    http_response_code(403);
    exit('Accès à la facture refusé.');
}

$pdo = getDB();
$inv = invoice_get_or_issue($pdo, $id);
if (!$inv) {
    http_response_code(404);
    exit('Facture introuvable ou paiement non validé.');
}

$seller = json_decode($inv['seller'], true) ?: [];
$buyer  = json_decode($inv['buyer'], true) ?: [];
$lines  = json_decode($inv['lines'], true) ?: [];

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$money = function ($v) { return number_format((float)$v, 2, ',', ' ') . ' DZD'; };
$vatShort = ucfirst(preg_replace('/^TVA\s+/iu', '', (string)$inv['vat_mention']));
$dateIssue = date('d/m/Y', strtotime($inv['issued_at']));
$datePaid  = date('d/m/Y', strtotime($inv['paid_at']));
$compact   = (count($lines) >= 4) ? 'compact' : ''; // beaucoup de lignes : on resserre pour rester sur UNE page A4
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Facture <?= $h($inv['number']) ?> — FenneTech</title>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f3; font-family: "Segoe UI", Arial, Helvetica, sans-serif; color: #1f2937; font-size: 14px; line-height: 1.5; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .page { max-width: 794px; margin: 20px auto; background: #fff; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 24px rgba(0,0,0,0.08); }
        .accent { height: 8px; background: linear-gradient(90deg, #c2410c, #ea580c); }
        .inner { padding: 34px 40px 30px; }
        .top { display: flex; justify-content: space-between; align-items: center; gap: 20px; margin-bottom: 26px; }
        .brand img { height: 62px; width: auto; display: block; }
        .brand-name { display: none; font-size: 24px; font-weight: 800; }
        .doc-title { text-align: right; }
        .doc-title h1 { margin: 0; font-size: 30px; letter-spacing: 3px; color: #c2410c; font-weight: 800; }
        .doc-title .num { margin-top: 2px; font-size: 15px; font-weight: 700; }
        .doc-title .date { color: #374151; font-size: 13px; }
        .badge-paid { display: inline-block; margin-top: 6px; padding: 2px 12px; border: 2px solid #16a34a; color: #16a34a; border-radius: 6px; font-weight: 800; font-size: 12px; letter-spacing: 2px; transform: rotate(-3deg); }
        .two { display: flex; gap: 20px; margin-bottom: 24px; }
        .box { flex: 1; border: 1px solid #e5e7eb; border-top: 3px solid #1f2937; border-radius: 8px; padding: 14px 16px; }
        .box h3 { margin: 0 0 8px; font-size: 12px; letter-spacing: 1.5px; text-transform: uppercase; color: #374151; }
        .box .name { font-size: 15px; font-weight: 700; margin: 0 0 2px; }
        .box p { margin: 2px 0; }
        .muted { color: #374151; }
        .kv { display: flex; justify-content: space-between; gap: 12px; margin-top: 3px; font-size: 13px; }
        .kv span:first-child { color: #374151; }
        .kv span:last-child { font-weight: 700; text-align: right; word-break: break-all; }
        .ids { margin-top: 8px; padding-top: 8px; border-top: 1px dashed #e5e7eb; }
        table.items { width: 100%; border-collapse: collapse; margin: 4px 0 6px; table-layout: fixed; }
        table.items th { background: #1f2937; color: #fff; text-align: left; padding: 10px 12px; font-size: 12px; letter-spacing: 0.5px; }
        table.items th:first-child { border-radius: 6px 0 0 6px; }
        table.items th:last-child { border-radius: 0 6px 6px 0; }
        table.items th.r, .r { text-align: right; }
        .nw { white-space: nowrap; }
        table.items td { padding: 12px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .detail { color: #374151; font-size: 13px; margin-top: 2px; }
        .totals { width: 52%; margin-left: auto; margin-top: 10px; border-collapse: collapse; }
        .totals td { padding: 5px 12px; }
        .totals td:last-child { text-align: right; white-space: nowrap; }
        .totals .grand td { border-top: 2px solid #1f2937; font-size: 17px; font-weight: 800; padding-top: 10px; color: #c2410c; }
        .words { margin: 20px 0 18px; padding: 12px 16px; background: #fff7ed; border-left: 4px solid #c2410c; border-radius: 4px; }
        .pay { display: flex; gap: 20px; flex-wrap: wrap; padding: 14px 16px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; }
        .pay > div { flex: 1; min-width: 220px; }
        .label { color: #374151; font-size: 12.5px; text-transform: uppercase; letter-spacing: 0.8px; }
        .sign { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 28px; }
        .sign img { height: 78px; width: auto; display: block; margin: 2px auto; }
        .legal { margin-top: 26px; padding-top: 12px; border-top: 1px solid #e5e7eb; font-size: 12.5px; color: #374151; text-align: center; line-height: 1.6; }
        .actions { text-align: center; margin: 18px 0 30px; }
        .btn { background: #c2410c; color: #fff; border: 0; border-radius: 10px; padding: 13px 26px; font-weight: 700; font-size: 14px; cursor: pointer; }
        @media screen and (max-width: 640px) { .inner { padding: 22px 16px; } .page { margin: 8px; } .two, .top { flex-direction: column; align-items: stretch; } .doc-title { text-align: left; } .totals { width: 100%; } table.items { table-layout: auto; } }
        @media print {
            @page { size: A4 portrait; margin: 10mm; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            html, body { background: #fff; width: auto; height: auto; margin: 0; padding: 0; }
            body { font-size: 13px; line-height: 1.4; max-width: 100%; }
            .page { box-shadow: none; margin: 0; width: auto; max-width: 100%; border-radius: 0; overflow: visible; }
            .accent { height: 5px; }
            .inner { padding: 14px 10px 0; }
            .top { margin-bottom: 10px; }
            .brand img { height: 56px; }
            .doc-title h1 { font-size: 24px; }
            .two { gap: 12px; margin-bottom: 14px; }
            .box { padding: 9px 12px; min-width: 0; }
            table.items { width: 100%; max-width: 100%; table-layout: fixed; }
            table.items th, table.items td { padding: 7px 6px; overflow-wrap: break-word; }
            table.items th { font-size: 12.5px; }
            .nw { white-space: nowrap; overflow-wrap: normal; word-break: normal; }
            .words { margin: 12px 0; padding: 9px 12px; }
            .pay { padding: 10px 12px; }
            .sign { margin-top: 8px; }
            .sign img { height: 72px; }
            .legal { margin-top: 14px; padding-top: 8px; font-size: 11.5px; }
            .actions { display: none; }
            .two, table.items, .totals, .words, .pay, .sign, .legal { break-inside: avoid; page-break-inside: avoid; }
            body.compact { font-size: 12px; line-height: 1.3; }
            body.compact .sign img { height: 58px; }
            body.compact table.items td { padding: 5px 6px; }
            body.compact .box { padding: 7px 10px; }
            body.compact .legal { font-size: 11px; }
        }
    </style>
</head>
<body class="<?= $compact ?>">
<div class="page">
    <div class="accent"></div>
    <div class="inner">
        <div class="top">
            <div class="brand">
                <img src="/assets/images/FenneTechLogo.png" alt="<?= $h($seller['trade_name'] ?? 'FenneTech') ?>" onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
                <div class="brand-name"><?= $h($seller['trade_name'] ?? 'FenneTech') ?></div>
            </div>
            <div class="doc-title">
                <h1>FACTURE</h1>
                <div class="num">N° <?= $h($inv['number']) ?></div>
                <div class="date">Émise le <?= $h($dateIssue) ?></div>
                <span class="badge-paid">PAYÉE</span>
            </div>
        </div>

        <div class="two">
            <div class="box">
                <h3>Émetteur</h3>
                <p class="name"><?= $h($seller['name'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['trade_name'] ?? '') ?> — <?= $h($seller['status'] ?? '') ?></p>
                <p><?= $h($seller['activity'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['address'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['phone'] ?? '') ?> · <?= $h($seller['email'] ?? '') ?></p>
                <div class="ids">
                    <?php if (!empty($seller['ae_number'])): ?><div class="kv"><span>Immatriculation AE</span><span><?= $h($seller['ae_number']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['nif'])): ?><div class="kv"><span>NIF</span><span><?= $h($seller['nif']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['nis'])): ?><div class="kv"><span>NIS</span><span><?= $h($seller['nis']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['ai'])): ?><div class="kv"><span>Article d'imposition</span><span><?= $h($seller['ai']) ?></span></div><?php endif; ?>
                </div>
            </div>
            <div class="box">
                <h3>Facturé à</h3>
                <p class="name"><?= $h($buyer['name'] ?? '') ?></p>
                <?php if (!empty($buyer['shop']) && ($buyer['shop'] !== ($buyer['name'] ?? ''))): ?><p class="muted">Établissement : <?= $h($buyer['shop']) ?></p><?php endif; ?>
                <?php if (!empty($buyer['activity'])): ?><p><?= $h($buyer['activity']) ?></p><?php endif; ?>
                <?php if (!empty($buyer['address'])): ?><p class="muted"><?= $h($buyer['address']) ?></p><?php endif; ?>
                <?php if (!empty($buyer['phone']) || !empty($buyer['email'])): ?><p class="muted"><?= $h($buyer['phone'] ?? '') ?><?= (!empty($buyer['phone']) && !empty($buyer['email'])) ? ' · ' : '' ?><?= $h($buyer['email'] ?? '') ?></p><?php endif; ?>
                <?php if (!empty($buyer['nif']) || !empty($buyer['rc']) || !empty($buyer['nis'])): ?>
                <div class="ids">
                    <?php if (!empty($buyer['nif'])): ?><div class="kv"><span>NIF</span><span><?= $h($buyer['nif']) ?></span></div><?php endif; ?>
                    <?php if (!empty($buyer['rc'])): ?><div class="kv"><span>RC / carte AE</span><span><?= $h($buyer['rc']) ?></span></div><?php endif; ?>
                    <?php if (!empty($buyer['nis'])): ?><div class="kv"><span>NIS</span><span><?= $h($buyer['nis']) ?></span></div><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <table class="items">
            <colgroup><col style="width:52%"><col style="width:8%"><col style="width:20%"><col style="width:20%"></colgroup>
            <thead>
                <tr><th>Désignation</th><th class="r">Qté</th><th class="r">Prix unitaire</th><th class="r">Montant</th></tr>
            </thead>
            <tbody>
            <?php foreach ($lines as $l): ?>
                <tr>
                    <td><?= $h($l['designation'] ?? '') ?><?php if (!empty($l['detail'])): ?><div class="detail">Période : <?= $h($l['detail']) ?></div><?php endif; ?></td>
                    <td class="r"><?= $h($l['qty'] ?? 1) ?></td>
                    <td class="r nw"><?= $h($money($l['unit_price'] ?? 0)) ?></td>
                    <td class="r nw"><?= $h($money($l['amount'] ?? 0)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <table class="totals">
            <tr><td>Total hors taxes</td><td><?= $h($money($inv['total_ttc'])) ?></td></tr>
            <tr><td>TVA</td><td><?= $h($vatShort) ?></td></tr>
            <tr class="grand"><td>Total à payer</td><td><?= $h($money($inv['total_ttc'])) ?></td></tr>
        </table>

        <div class="words">Arrêtée la présente facture à la somme de : <strong><?= $h($inv['total_letters']) ?></strong>.</div>

        <div class="pay">
            <div><div class="label">Mode de règlement</div><strong><?= $h($inv['payment_label']) ?></strong></div>
            <div><div class="label">Date de règlement</div><strong><?= $h($datePaid) ?></strong> <span class="muted">— facture acquittée</span></div>
        </div>

        <div class="sign">
            <div>Fait à <?= $h($seller['city'] ?? '') ?>, le <?= $h($dateIssue) ?></div>
            <div style="text-align:center;">
                <div class="label">Le vendeur</div>
                <img src="/assets/images/signature-print.png" alt="Signature" onerror="this.style.display='none'">
                <div><strong><?= $h($seller['name'] ?? '') ?></strong></div>
            </div>
        </div>

        <div class="legal">
            <?= $h($inv['vat_mention']) ?> · <?= $h($seller['name'] ?? '') ?> — <?= $h($seller['status'] ?? '') ?>
            <?php if (!empty($seller['ae_number'])): ?> · Immatriculation <?= $h($seller['ae_number']) ?><?php endif; ?>
            <?php if (!empty($seller['nif'])): ?> · NIF <?= $h($seller['nif']) ?><?php endif; ?>
            <br>Document émis par le logiciel FenneTech. Une facture émise ne peut pas être modifiée : toute correction fait l'objet d'un avoir.
        </div>
    </div>
</div>
<div class="actions"><button class="btn" onclick="window.print()">Imprimer / Enregistrer en PDF</button></div>
</body>
</html>
