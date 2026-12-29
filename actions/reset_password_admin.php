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
    
    // 1. On génère un mot de passe aléatoire de 12 caractères
    $new_password = bin2hex(random_bytes(6)); // Exemple : a1b2c3d4e5f6
    
    // 2. On le hash pour la base de données
    $hash = password_hash($new_password, PASSWORD_DEFAULT);
    
    // 3. On met à jour le mot de passe du gérant
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE restaurant_id = ? AND role = 'gerant'");
    $stmt->execute([$hash, $resto_id]);
    
    // 4. On affiche le nouveau mot de passe à l'admin pour qu'il puisse le transmettre
    // (Dans le futur, tu pourras envoyer ça par email automatiquement)
    die("✅ Le mot de passe du restaurant a été réinitialisé avec succès.<br><br>
         <strong>Nouveau mot de passe : " . htmlspecialchars($new_password) . "</strong><br><br>
         <a href='../super_admin.php'>Retour au panel</a>");
}

header('Location: ../super_admin.php');
exit;