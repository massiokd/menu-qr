<?php
require 'config/db.php';

$id  = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$sig = $_GET['sig'] ?? '';

$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: (getenv('CHARGILY_SECRET_KEY') ?: 'change_me');
$expectedSig = hash_hmac('sha256', (string)$id, $secretSign);

if ($id <= 0 || !hash_equals($expectedSig, $sig)) {
    http_response_code(403);
    exit('Accès au reçu refusé.');
}

$pdo = getDB();
$stmt = $pdo->prepare("
    SELECT p.*, r.nom AS resto_nom, r.expires_at
    FROM payments p
    JOIN restaurants r ON r.id = p.restaurant_id
    WHERE p.id = ? AND p.statut = 'valide'
    LIMIT 1
");
$stmt->execute([$id]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(404);
    exit('Reçu introuvable ou paiement non validé.');
}

$nif = "10515010079718301580";
$plans_fr = [
    'trial'    => 'Essai gratuit',
    'monthly'  => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly'   => 'Annuel',
    'lifetime' => 'À vie'
];
$planLabel = $plans_fr[$payment['plan']] ?? $payment['plan'];
$datePay = !empty($payment['created_at']) ? date('d/m/Y', strtotime($payment['created_at'])) : date('d/m/Y');
$dateExp = !empty($payment['expires_at']) ? date('d/m/Y', strtotime($payment['expires_at'])) : 'À vie';
$montantFmt = number_format((float)$payment['montant'], 0, ',', ' ') . ' DZD';
$ref = $payment['reference'] ?: ('PAY-' . $payment['id']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Reçu #<?= (int)$payment['id'] ?> — FenneTech</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f3f4f6; margin: 0; padding: 30px 15px; color: #1c1917; }
        .receipt { max-width: 650px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 6px 20px rgba(0,0,0,0.06); }
        .top { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #f3f4f6; padding-bottom: 20px; margin-bottom: 24px; }
        .brand { font-size: 22px; font-weight: 800; color: #c2410c; }
        .meta-small { font-size: 13px; color: #4b5563; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th, td { text-align: left; padding: 12px; border-bottom: 1px solid #e5e7eb; font-size: 14px; }
        th { background: #f9fafb; color: #374151; }
        .total-row td { font-weight: bold; font-size: 16px; border-top: 2px solid #1c1917; }
        .actions { margin-top: 24px; display: flex; gap: 12px; }
        .btn { background: #c2410c; color: #fff; border: none; padding: 12px 20px; border-radius: 8px; font-weight: bold; cursor: pointer; text-decoration: none; font-size: 14px; }
        .btn-secondary { background: #e5e7eb; color: #1c1917; }
        @media print {
            body { background: #fff; padding: 0; }
            .receipt { box-shadow: none; border-radius: 0; padding: 10px; }
            .actions { display: none; }
        }
        .brand-logo { height: 48px; width: auto; max-width: 180px; display: block; margin-bottom: 6px; }
    </style>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
</head>
<body>
    <div class="receipt">
        <div class="top">
            <div>
                <div class="brand-wrap">
    <img src="https://menu.fennetech.com/assets/images/FenneTechLogo.png" alt="FenneTech" class="brand-logo" onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
    <div class="brand" style="display:none;">FenneTech</div>
</div>
                <div class="meta-small">
                    <strong>NIF :</strong> <?= htmlspecialchars($nif, ENT_QUOTES, 'UTF-8') ?><br>
                    Reçu de paiement d'abonnement
                </div>
            </div>
            <div class="meta-small" style="text-align:right;">
                <strong>Reçu N° :</strong> #<?= (int)$payment['id'] ?><br>
                <strong>Date :</strong> <?= htmlspecialchars($datePay, ENT_QUOTES, 'UTF-8') ?><br>
                <strong>Réf :</strong> <?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?>
            </div>
        </div>

        <p class="meta-small">
            <strong>Établissement client :</strong> <?= htmlspecialchars($payment['resto_nom'], ENT_QUOTES, 'UTF-8') ?><br>
            <strong>Statut :</strong> Payé / Validé
        </p>

        <table>
            <thead>
                <tr>
                    <th>Désignation</th>
                    <th>Validité</th>
                    <th>Montant</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Abonnement FenneTech — <?= htmlspecialchars($planLabel, ENT_QUOTES, 'UTF-8') ?></td>
                    <td>Jusqu'au <?= htmlspecialchars($dateExp, ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($montantFmt, ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
                <tr class="total-row">
                    <td colspan="2">Total payé</td>
                    <td><?= htmlspecialchars($montantFmt, ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
            </tbody>
        </table>

        <p class="meta-small">Document généré automatiquement par FenneTech (NIF : <?= htmlspecialchars($nif, ENT_QUOTES, 'UTF-8') ?>).</p>

        <div class="actions">
            <button type="button" class="btn" onclick="window.print()">Télécharger / Imprimer (PDF)</button>
            <a href="https://menu.fennetech.com/admin/subscription.php" class="btn btn-secondary">Retour à l'abonnement</a>
        </div>
    </div>
</body>
</html>