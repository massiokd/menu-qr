<?php
// receipt.php — affiche un BON (reçu de paiement) ou une FACTURE d'un paiement validé.
// Adresse conservée : les anciens liens e-mail facture continuent de marcher (signature historique acceptée).
require 'config/db.php';
require_once 'config/invoice.php';

$type = (string)($_GET['type'] ?? 'facture');
if (!in_array($type, ['facture', 'bon'], true)) $type = 'facture';
$id         = isset($_GET['id']) ? (int)$_GET['id'] : 0;                    // mode paiement
$facture_id = isset($_GET['facture_id']) ? (int)$_GET['facture_id'] : 0;    // mode facture libre (sans paiement)
$sig = (string)($_GET['sig'] ?? '');
$secretSign = getenv('RECEIPT_SIGN_SECRET');
if (!$secretSign) {
    http_response_code(500);
    exit('Configuration de sécurité manquante.');
}

$pdo = getDB();
$inv = null;
$legacySig = false;
if ($facture_id > 0) {
    // Document libre (facture ou bon sans paiement) : signature sur le type + id du document, lu tel quel (jamais d'émission automatique).
    $expectedSig = hash_hmac('sha256', 'invoice:' . $type . ':' . $facture_id, $secretSign);
    if (!hash_equals($expectedSig, $sig)) {
        http_response_code(403);
        exit('Accès au document refusé.');
    }
    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? AND doc_type = ?");
    $stmt->execute([$facture_id, $type]);
    $inv = $stmt->fetch() ?: null;
} else {
    $expectedSigNew = invoice_link_sig($type, $id, $secretSign);
    $expectedSigLegacy = hash_hmac('sha256', (string)$id, $secretSign); // anciens liens facture
    if ($id <= 0 || (!hash_equals($expectedSigNew, $sig) && !hash_equals($expectedSigLegacy, $sig))) {
        http_response_code(403);
        exit('Accès au document refusé.');
    }
    // La signature historique ne couvrait que les factures : ne pas l'accepter pour un bon.
    if ($type === 'bon' && hash_equals($expectedSigLegacy, $sig) && !hash_equals($expectedSigNew, $sig)) {
        http_response_code(403);
        exit('Accès au document refusé.');
    }
    $legacySig = ($type === 'facture' && hash_equals($expectedSigLegacy, $sig) && !hash_equals($expectedSigNew, $sig));
    $inv = invoice_find_by_payment($pdo, $id, $type);
    if (!$inv && $type === 'bon') {
        // Bon rattrapé à la demande (génération manuelle super-admin ou ancien paiement sans bon).
        $inv = invoice_get_or_issue($pdo, $id, 'bon') ?: null;
    } elseif (!$inv && $legacySig) {
        // Anciens liens e-mail : rattrapage facture historique conservé pour ne rien casser.
        $inv = invoice_get_or_issue($pdo, $id, 'facture') ?: null;
    }
}
if (!$inv) {
    http_response_code(404);
    exit($type === 'bon' ? 'Bon introuvable ou paiement non validé.' : 'Facture introuvable ou pas encore émise.');
}

// Image composite « cachet + signature » : servie uniquement sur un accès déjà authentifié
// par la signature HMAC ci-dessus (aucun fichier image en accès web direct dans config/).
$docImg = (string)($_GET['img'] ?? '');
if ($docImg !== '') {
    $imgFiles = ['stamp' => __DIR__ . '/config/stamp-signature.png'];
    if (!isset($imgFiles[$docImg]) || !is_file($imgFiles[$docImg])) {
        http_response_code(404);
        exit('Image introuvable.');
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($imgFiles[$docImg]);
    exit;
}
$isBon = ((string)$inv['doc_type'] === 'bon');

$seller = json_decode($inv['seller'], true) ?: [];
$buyer  = json_decode($inv['buyer'], true) ?: [];
$lines  = json_decode($inv['lines'], true) ?: [];

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$imgParams = ['type' => $type, 'sig' => $sig, 'img' => 'stamp'];
if ($facture_id > 0) { $imgParams['facture_id'] = $facture_id; } else { $imgParams['id'] = $id; }
$stampImgUrl = 'receipt.php?' . http_build_query($imgParams);
$hasStamp = is_file(__DIR__ . '/config/stamp-signature.png');
$money = function ($v) { return number_format((float)$v, 2, ',', ' ') . ' DZD'; };
$vatShort = ucfirst(preg_replace('/^TVA\s+/iu', '', (string)$inv['vat_mention']));
$dateIssue = date('d/m/Y', strtotime($inv['issued_at']));
$datePaid  = date('d/m/Y', strtotime($inv['paid_at']));
$compact   = (count($lines) >= 4) ? 'compact' : ''; // beaucoup de lignes : on resserre pour rester sur UNE page A4

// Le reçu contient des données personnelles : jamais en cache proxy/navigateur,
// et le lien signé ne doit pas fuiter via le Referer.
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $isBon ? 'Reçu' : 'Facture' ?> <?= $h($inv['number']) ?> — FenneTech</title>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f3; font-family: "Segoe UI", Arial, Helvetica, sans-serif; color: #111827; font-size: 14px; line-height: 1.5; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .page { max-width: 794px; margin: 20px auto; background: #fff; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 24px rgba(0,0,0,0.08); }
        .accent { height: 8px; background: linear-gradient(90deg, #c2410c, #ea580c); }
        .inner { padding: 34px 40px 30px; }
        .top { display: flex; justify-content: space-between; align-items: center; gap: 20px; margin-bottom: 26px; }
        .brand img { height: 62px; width: auto; display: block; }
        .brand-name { display: none; font-size: 24px; font-weight: 800; }
        .doc-title { text-align: right; }
        .doc-title h1 { margin: 0; font-size: 30px; letter-spacing: 3px; color: #9a3412; font-weight: 800; }
        .doc-title .num { margin-top: 2px; font-size: 15px; font-weight: 700; }
        .doc-title .date { color: #1f2937; font-size: 13px; }
        .badge-paid { display: inline-block; margin-top: 6px; padding: 2px 12px; border: 2px solid #15803d; color: #15803d; border-radius: 6px; font-weight: 800; font-size: 12px; letter-spacing: 2px; transform: rotate(-3deg); }
        .two { display: flex; gap: 20px; margin-bottom: 24px; }
        .box { flex: 1; border: 1px solid #e5e7eb; border-top: 3px solid #111827; border-radius: 8px; padding: 14px 16px; }
        .box h3 { margin: 0 0 8px; font-size: 12px; letter-spacing: 1.5px; text-transform: uppercase; color: #1f2937; }
        .box .name { font-size: 15px; font-weight: 700; margin: 0 0 2px; }
        .box p { margin: 2px 0; }
        .muted { color: #1f2937; }
        .kv { display: flex; justify-content: space-between; gap: 12px; margin-top: 3px; font-size: 13px; }
        .kv span:first-child { color: #1f2937; }
        .kv span:last-child { font-weight: 700; text-align: right; word-break: break-all; }
        .ids { margin-top: 8px; padding-top: 8px; border-top: 1px dashed #e5e7eb; }
        table.items { width: 100%; border-collapse: collapse; margin: 4px 0 6px; table-layout: fixed; }
        table.items th { background: #111827; color: #fff; text-align: left; padding: 10px 12px; font-size: 12px; letter-spacing: 0.5px; }
        table.items th:first-child { border-radius: 6px 0 0 6px; }
        table.items th:last-child { border-radius: 0 6px 6px 0; }
        table.items th.r, .r { text-align: right; }
        .nw { white-space: nowrap; }
        table.items td { padding: 12px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .detail { color: #1f2937; font-size: 13px; margin-top: 2px; }
        .totals { width: 52%; margin-left: auto; margin-top: 10px; border-collapse: collapse; }
        .totals td { padding: 5px 12px; }
        .totals td:last-child { text-align: right; white-space: nowrap; }
        .totals .grand td { border-top: 2px solid #111827; font-size: 17px; font-weight: 800; padding-top: 10px; color: #9a3412; }
        .words { margin: 20px 0 18px; padding: 12px 16px; background: #fff7ed; border-left: 4px solid #c2410c; border-radius: 4px; }
        .pay { display: flex; gap: 20px; flex-wrap: wrap; padding: 14px 16px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; }
        .pay > div { flex: 1; min-width: 220px; }
        .label { color: #1f2937; font-size: 12.5px; text-transform: uppercase; letter-spacing: 0.8px; }
        .sign { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 28px; }
        .sign img { height: 78px; width: auto; display: block; margin: 2px auto; }
        .stamp-zone { width: 190px; height: 110px; border: 2px dashed #c4cad4; border-radius: 8px; display: flex; align-items: center; justify-content: center; color: #9aa3b2; font-size: 13px; letter-spacing: 2px; text-transform: uppercase; margin: 2px auto; overflow: hidden; background: #fff; }
        .stamp-zone img { max-height: 104px; max-width: 184px; width: auto; height: auto; }
        .sign img.stamp-sign { width: 170px; height: auto; max-width: 170px; object-fit: contain; }
        .legal { margin-top: 26px; padding-top: 12px; border-top: 1px solid #e5e7eb; font-size: 12.5px; color: #1f2937; text-align: center; line-height: 1.6; }
        .actions { text-align: center; margin: 18px 0 30px; }
        .btn { background: #c2410c; color: #fff; border: 0; border-radius: 10px; padding: 13px 26px; font-weight: 700; font-size: 14px; cursor: pointer; }
        /* ===== BON : reçu A4 épuré, volontairement différent de la facture ===== */
        .bon-wrap { max-width: 794px; margin: 20px auto; }
        .bon-card { background: #fff; border: 1.5px solid #374151; border-radius: 12px; box-shadow: 0 4px 24px rgba(0,0,0,0.08); padding: 34px 40px 30px; color: #111827; }
        .bon-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
        .bon-logo img { height: 54px; width: auto; display: block; }
        .bon-logo-name { display: none; font-size: 22px; font-weight: 800; }
        .bon-head-title { text-align: right; }
        .bon-title { color: #9a3412; font-size: 26px; font-weight: 800; letter-spacing: 3px; }
        .bon-num { font-size: 15px; font-weight: 700; margin-top: 4px; }
        .bon-sep { border: 0; border-top: 1px solid #6b7280; margin: 18px 0; }
        .bon-row { display: flex; gap: 14px; margin: 9px 0; font-size: 14.5px; line-height: 1.5; }
        .bon-row .k { flex: 0 0 108px; color: #374151; }
        .bon-row .v { flex: 1; font-weight: 600; overflow-wrap: break-word; }
        .bon-detail { display: block; font-weight: 400; color: #1f2937; font-size: 13.5px; }
        .bon-amount { display: flex; justify-content: space-between; align-items: baseline; gap: 14px; margin-top: 18px; padding-top: 14px; border-top: 2px solid #111827; }
        .bon-amount .k { color: #374151; font-size: 13px; text-transform: uppercase; letter-spacing: 1px; }
        .bon-amount .v { font-size: 24px; font-weight: 800; white-space: nowrap; }
        .bon-letters { text-align: right; color: #1f2937; font-size: 13px; font-style: italic; margin-top: 4px; }
        .bon-bottom { display: flex; justify-content: flex-end; margin-top: 34px; }
        .bon-stamp-block { width: 200px; text-align: center; }
        .bon-stamp-label { color: #111827; font-size: 12px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; }
        .bon-stamp-space { height: auto; margin-top: 4px; }
        .bon-stamp-space img { width: 100%; max-width: 200px; height: auto; display: block; margin: 2px auto; object-fit: contain; }
        @media screen and (max-width: 640px) { .inner { padding: 22px 16px; } .page { margin: 8px; } .two, .top { flex-direction: column; align-items: stretch; } .doc-title { text-align: left; } .totals { width: 100%; } table.items { table-layout: auto; } .bon-wrap { margin: 8px; } .bon-card { padding: 22px 16px; } .bon-logo img { height: 44px; } .bon-title { font-size: 21px; } .bon-row .k { flex-basis: 92px; } .bon-amount .v { font-size: 20px; } }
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
        @media print {
            body.bon-page { background: #fff; }
            .bon-wrap { width: auto; max-width: 100%; margin: 0; }
            .bon-card { box-shadow: none; border-radius: 0; border: 2px solid #111827; padding: 7mm 8mm; break-inside: avoid; page-break-inside: avoid; }
            .bon-logo img { height: 48px; }
            .bon-title { font-size: 24px; }
            .bon-amount .v { font-size: 22px; }
            .bon-stamp-space { height: auto; }
        }
    </style>
</head>
<body class="<?= $isBon ? 'bon-page' : $h($compact) ?>">
<?php if ($isBon): ?>
<!-- BON : reçu A4 épuré (rendu volontairement distinct de la facture) -->
<div class="bon-wrap">
    <div class="bon-card">
        <div class="bon-head">
            <div class="bon-logo">
                <img src="/assets/images/FenneTechLogo.png" alt="<?= $h($seller['trade_name'] ?? 'FenneTech') ?>" onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
                <div class="bon-logo-name"><?= $h($seller['trade_name'] ?? 'FenneTech') ?></div>
            </div>
            <div class="bon-head-title">
                <div class="bon-title">BON DE PAIEMENT</div>
                <div class="bon-num">N° <?= $h($inv['number']) ?></div>
            </div>
        </div>
        <hr class="bon-sep">
        <div class="bon-row"><span class="k">Date :</span><span class="v"><?= $h($datePaid) ?></span></div>
        <div class="bon-row"><span class="k">Reçu de :</span><span class="v"><?= $h(!empty($buyer['shop']) ? $buyer['shop'] : ($buyer['name'] ?? '')) ?></span></div>
        <div class="bon-row"><span class="k">Pour :</span><span class="v"><?php if (!empty($lines)): ?><?= $h($lines[0]['designation'] ?? '') ?><?php if (!empty($lines[0]['detail'])): ?><span class="bon-detail"><?= $h($lines[0]['detail']) ?></span><?php endif; ?><?php endif; ?></span></div>
        <div class="bon-amount"><span class="k">Montant reçu</span><span class="v"><?= $h($money($inv['total_ttc'])) ?></span></div>
        <div class="bon-letters"><?= $h($inv['total_letters']) ?></div>
        <div class="bon-bottom">
            <div class="bon-stamp-block">
                <div class="bon-stamp-label">Cachet et signature</div>
                <div class="bon-stamp-space">
                    <?php if ($hasStamp): ?>
                    <img src="<?= $h($stampImgUrl) ?>" alt="Cachet et signature FenneTech" onerror="this.style.display='none'">
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php else: ?>
<div class="page">
    <div class="accent"></div>
    <div class="inner">
        <div class="top">
            <div class="brand">
                <img src="/assets/images/FenneTechLogo.png" alt="<?= $h($seller['trade_name'] ?? 'FenneTech') ?>" onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
                <div class="brand-name"><?= $h($seller['trade_name'] ?? 'FenneTech') ?></div>
            </div>
            <div class="doc-title">
                <h1><?= $isBon ? 'REÇU' : 'FACTURE' ?></h1>
                <div class="num">N° <?= $h($inv['number']) ?></div>
                <div class="date">Émis<?= $isBon ? '' : 'e' ?> le <?= $h($dateIssue) ?></div>
                <?php if (!$isBon): ?><span class="badge-paid">PAYÉE</span><?php endif; ?>
            </div>
        </div>

        <div class="two">
            <div class="box">
                <h3>Émetteur</h3>
                <p class="name"><?= $h($seller['name'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['trade_name'] ?? '') ?><?= $isBon ? '' : ' — ' . $h($seller['status'] ?? '') ?></p>
                <?php if (!$isBon): ?>
                <p><?= $h($seller['activity'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['address'] ?? '') ?></p>
                <p class="muted"><?= $h($seller['phone'] ?? '') ?> · <?= $h($seller['email'] ?? '') ?></p>
                <div class="ids">
                    <?php if (!empty($seller['ae_number'])): ?><div class="kv"><span>Immatriculation AE</span><span><?= $h($seller['ae_number']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['nif'])): ?><div class="kv"><span>NIF</span><span><?= $h($seller['nif']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['nis'])): ?><div class="kv"><span>NIS</span><span><?= $h($seller['nis']) ?></span></div><?php endif; ?>
                    <?php if (!empty($seller['ai'])): ?><div class="kv"><span>Article d'imposition</span><span><?= $h($seller['ai']) ?></span></div><?php endif; ?>
                </div>
                <?php else: ?>
                <p class="muted"><?= $h($seller['city'] ?? '') ?></p>
                <?php endif; ?>
            </div>
            <div class="box">
                <h3><?= $isBon ? 'Reçu pour' : 'Facturé à' ?></h3>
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

        <?php if ($isBon): ?>
        <table class="totals">
            <tr class="grand"><td>Montant reçu</td><td><?= $h($money($inv['total_ttc'])) ?></td></tr>
        </table>

        <div class="words">Reçu la somme de : <strong><?= $h($inv['total_letters']) ?></strong>.</div>

        <div class="pay">
            <div><div class="label">Date du paiement</div><strong><?= $h($datePaid) ?></strong> <span class="muted">— reçu acquitté</span></div>
        </div>
        <?php else: ?>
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
        <?php endif; ?>

        <div class="sign">
            <div>Fait à <?= $h($seller['city'] ?? '') ?>, le <?= $h($dateIssue) ?></div>
            <div style="text-align:center;">
                <div class="label">Le vendeur — cachet et signature</div>
                <?php if ($hasStamp): ?>
                <img class="stamp-sign" src="<?= $h($stampImgUrl) ?>" alt="Cachet et signature" onerror="this.style.display='none'">
                <?php endif; ?>
                <div><strong><?= $h($seller['name'] ?? '') ?></strong></div>
            </div>
        </div>

        <?php if ($isBon): ?>
        <div class="legal">
            <?= $h($seller['trade_name'] ?? 'FenneTech') ?> · Reçu de paiement — document simple de confirmation.
            <br>Une facture peut vous être transmise séparément par FenneTech sur demande. Document émis par le logiciel FenneTech, non modifiable.
        </div>
        <?php else: ?>
        <div class="legal">
            <?= $h($inv['vat_mention']) ?> · <?= $h($seller['name'] ?? '') ?> — <?= $h($seller['status'] ?? '') ?>
            <?php if (!empty($seller['ae_number'])): ?> · Immatriculation <?= $h($seller['ae_number']) ?><?php endif; ?>
            <?php if (!empty($seller['nif'])): ?> · NIF <?= $h($seller['nif']) ?><?php endif; ?>
            <br>Document émis par le logiciel FenneTech. Une facture émise ne peut pas être modifiée : toute correction fait l'objet d'un avoir.
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<div class="actions"><button class="btn" onclick="window.print()">Imprimer / Enregistrer en PDF</button></div>
</body>
</html>
