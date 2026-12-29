<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

// On vérifie que c'est bien un super admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) { 
    die("Non autorisé"); 
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    $pdo = getDB();
    
    // 1. On génère un mot de passe aléatoire de 18 caractères hexadécimaux
    $new_password = bin2hex(random_bytes(9));

    // 2. On le hash pour la base de données
    $hash = password_hash($new_password, PASSWORD_DEFAULT);

    // 3. On met à jour le mot de passe du ou des gérants du restaurant
    $stmtIds = $pdo->prepare("SELECT id FROM users WHERE restaurant_id = ? AND role = 'gerant'");
    $stmtIds->execute([$resto_id]);
    $gerant_ids = $stmtIds->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, failed_attempts = 0, lockout_until = NULL WHERE restaurant_id = ? AND role = 'gerant'");
    $stmt->execute([$hash, $resto_id]);

    if ($stmt->rowCount() === 0) {
        die("Aucun compte gérant trouvé pour ce restaurant.");
    }

    // 4. Toutes les sessions des gérants concernés sont révoquées
    foreach ($gerant_ids as $gid) {
        invalidate_user_sessions((int)$gid, session_id());
    }
    
    // 4. On affiche le nouveau mot de passe à l'admin pour qu'il puisse le transmettre
    // (Dans le futur, tu pourras envoyer ça par email automatiquement)
    die("✅ Le mot de passe du restaurant a été réinitialisé avec succès.<br><br>
         <strong>Nouveau mot de passe : " . htmlspecialchars($new_password) . "</strong><br><br>
         <a href='../super_admin.php'>Retour au panel</a>");
}

header('Location: ../super_admin.php');
exit;