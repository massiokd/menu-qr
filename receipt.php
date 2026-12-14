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
$dateIssue = date('d/m/Y', strtotime($inv['issued_at']));
$datePaid  = date('d/m/Y', strtotime($inv['paid_at']));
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
        body { margin: 0; background: #f3f4f6; font-family: Arial, Helvetica, sans-serif; color: #1c1917; font-size: 13.5px; line-height: 1.5; }
        .page { max-width: 820px; margin: 18px auto; background: #fff; padding: 36px 40px; border: 1px solid #e5e7eb; border-radius: 10px; }
        .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; border-bottom: 3px solid #c2410c; padding-bottom: 16px; margin-bottom: 20px; }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand img { height: 54px; width: auto; }
        .brand-name { font-size: 22px; font-weight: 800; }
        .doc-title { text-align: right; }
        .doc-title h1 { margin: 0; font-size: 26px; letter-spacing: 1px; color: #c2410c; }
        .doc-title div { margin-top: 3px; }
        .two { display: flex; gap: 18px; margin-bottom: 18px; }
        .box { flex: 1; border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px 14px; background: #fafafa; }
        .box h3 { margin: 0 0 6px; font-size: 11.5px; letter-spacing: 1px; text-transform: uppercase; color: #78716c; }
        .box p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0 4px; }
        th { background: #1c1917; color: #fff; text-align: left; padding: 8px 10px; font-size: 12px; }
        th.r, td.r { text-align: right; }
        td { padding: 9px 10px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .detail { color: #78716c; font-size: 12px; }
        .totals { width: 55%; margin-left: auto; margin-top: 8px; }
        .totals td { border: 0; padding: 4px 10px; }
        .totals .grand td { border-top: 2px solid #1c1917; font-size: 16px; font-weight: 800; padding-top: 8px; }
        .words { margin: 14px 0; padding: 10px 14px; background: #fff7ed; border-left: 4px solid #c2410c; border-radius: 4px; }
        .pay { display: flex; gap: 18px; flex-wrap: wrap; margin: 6px 0 18px; }
        .pay div { flex: 1; min-width: 220px; }
        .label { color: #78716c; font-size: 12px; }
        .sign { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 24px; }
        .sign img { height: 74px; width: auto; display: block; }
        .legal { margin-top: 22px; padding-top: 10px; border-top: 1px solid #e5e7eb; font-size: 11.5px; color: #57534e; text-align: center; }
        .actions { text-align: center; margin: 16px 0 28px; }
        .btn { background: #c2410c; color: #fff; border: 0; border-radius: 10px; padding: 12px 22px; font-weight: 700; font-size: 14px; cursor: pointer; }
        @media (max-width: 640px) { .page { padding: 20px 16px; margin: 8px; } .two, .top { flex-direction: column; } .doc-title { text-align: left; } .totals { width: 100%; } }
        @media print { body { background: #fff; } .page { border: 0; margin: 0; padding: 0; max-width: none; } .actions { display: none; } @page { size: A4; margin: 14mm; } }
    </style>
</head>
<body>
<div class="page">
    <div class="top">
        <div class="brand">
            <img src="/assets/images/FenneTechLogo.png" alt="" onerror="this.style.display='none'">
            <div class="brand-name"><?= $h($seller['trade_name'] ?? 'FenneTech') ?></div>
        </div>
        <div class="doc-title">
            <h1>FACTURE</h1>
            <div><strong>N° <?= $h($inv['number']) ?></strong></div>
            <div>Date d'émission : <?= $h($dateIssue) ?></div>
        </div>
    </div>

    <div class="two">
        <div class="box">
            <h3>Émetteur</h3>
            <p><strong><?= $h($seller['name'] ?? '') ?></strong> (<?= $h($seller['trade_name'] ?? '') ?>)</p>
            <p><?= $h($seller['status'] ?? '') ?> — <?= $h($seller['activity'] ?? '') ?></p>
            <p><?= $h($seller['address'] ?? '') ?></p>
            <p>Tél. : <?= $h($seller['phone'] ?? '') ?> — <?= $h($seller['email'] ?? '') ?></p>
            <?php if (!empty($seller['ae_number'])): ?><p>N° d'immatriculation (auto-entrepreneur) : <strong><?= $h($seller['ae_number']) ?></strong></p><?php endif; ?>
            <?php if (!empty($seller['nif'])): ?><p>NIF : <strong><?= $h($seller['nif']) ?></strong></p><?php endif; ?>
            <?php if (!empty($seller['nis'])): ?><p>NIS : <strong><?= $h($seller['nis']) ?></strong></p><?php endif; ?>
            <?php if (!empty($seller['ai'])): ?><p>Article d'imposition : <strong><?= $h($seller['ai']) ?></strong></p><?php endif; ?>
        </div>
        <div class="box">
            <h3>Client</h3>
            <p><strong><?= $h($buyer['name'] ?? '') ?></strong></p>
            <?php if (!empty($buyer['shop']) && ($buyer['shop'] !== ($buyer['name'] ?? ''))): ?><p>Établissement : <?= $h($buyer['shop']) ?></p><?php endif; ?>
            <?php if (!empty($buyer['activity'])): ?><p>Activité : <?= $h($buyer['activity']) ?></p><?php endif; ?>
            <?php if (!empty($buyer['address'])): ?><p><?= $h($buyer['address']) ?></p><?php endif; ?>
            <?php if (!empty($buyer['phone']) || !empty($buyer['email'])): ?><p><?= $h($buyer['phone'] ?? '') ?><?= (!empty($buyer['phone']) && !empty($buyer['email'])) ? ' — ' : '' ?><?= $h($buyer['email'] ?? '') ?></p><?php endif; ?>
            <?php if (!empty($buyer['nif'])): ?><p>NIF : <?= $h($buyer['nif']) ?></p><?php endif; ?>
            <?php if (!empty($buyer['rc'])): ?><p>Registre du commerce / carte auto-entrepreneur : <?= $h($buyer['rc']) ?></p><?php endif; ?>
            <?php if (!empty($buyer['nis'])): ?><p>NIS : <?= $h($buyer['nis']) ?></p><?php endif; ?>
        </div>
    </div>

    <table>
        <thead>
            <tr><th>Désignation</th><th class="r">Qté</th><th class="r">Prix unitaire</th><th class="r">Montant</th></tr>
        </thead>
        <tbody>
        <?php foreach ($lines as $l): ?>
            <tr>
                <td><?= $h($l['designation'] ?? '') ?><?php if (!empty($l['detail'])): ?><div class="detail">Période : <?= $h($l['detail']) ?></div><?php endif; ?></td>
                <td class="r"><?= $h($l['qty'] ?? 1) ?></td>
                <td class="r"><?= $h($money($l['unit_price'] ?? 0)) ?></td>
                <td class="r"><?= $h($money($l['amount'] ?? 0)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Total hors taxes</td><td class="r"><?= $h($money($inv['total_ttc'])) ?></td></tr>
        <tr><td>TVA</td><td class="r"><?= $h($inv['vat_mention']) ?></td></tr>
        <tr class="grand"><td>Total à payer (TTC)</td><td class="r"><?= $h($money($inv['total_ttc'])) ?></td></tr>
    </table>

    <div class="words">Arrêtée la présente facture à la somme de : <strong><?= $h($inv['total_letters']) ?></strong>.</div>

    <div class="pay">
        <div><span class="label">Mode de règlement</span><br><strong><?= $h($inv['payment_label']) ?></strong></div>
        <div><span class="label">Date de règlement</span><br><strong><?= $h($datePaid) ?></strong> — facture acquittée</div>
    </div>

    <div class="sign">
        <div>Fait à <?= $h($seller['city'] ?? '') ?>, le <?= $h($dateIssue) ?></div>
        <div style="text-align:center;">
            <div class="label">Le vendeur — signature</div>
            <img src="/assets/images/signature.png" alt="Signature" onerror="this.style.display='none'">
            <div><strong><?= $h($seller['name'] ?? '') ?></strong></div>
        </div>
    </div>

    <div class="legal">
        <?= $h($inv['vat_mention']) ?>. <?= $h($seller['name'] ?? '') ?> — <?= $h($seller['status'] ?? '') ?>
        <?php if (!empty($seller['ae_number'])): ?> — N° d'immatriculation <?= $h($seller['ae_number']) ?><?php endif; ?>
        <?php if (!empty($seller['nif'])): ?> — NIF <?= $h($seller['nif']) ?><?php endif; ?>
        <br>Document émis par le logiciel FenneTech. Une facture émise ne peut pas être modifiée : toute correction fait l'objet d'un avoir.
    </div>
</div>
<div class="actions"><button class="btn" onclick="window.print()">Imprimer / Enregistrer en PDF</button></div>
</body>
</html>
