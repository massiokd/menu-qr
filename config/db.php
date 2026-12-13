<?php
date_default_timezone_set('Africa/Algiers');
require_once __DIR__ . '/security.php';
// config/db.php
function getDB() {
    $host = getenv('DB_HOST');
    $port = getenv('DB_PORT') ?: '5432';
    $name = getenv('DB_NAME') ?: 'postgres';
    $user = getenv('DB_USER');
    $pass = getenv('DB_PASSWORD');
    
    // NOUVEAU : On lit le mode SSL depuis l'environnement
    $sslmode = getenv('DB_SSLMODE') ?: 'require'; 

    $dsn = "pgsql:host=$host;port=$port;dbname=$name;sslmode=$sslmode";
    
    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT         => false,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5
        ]);
        return $pdo;
    } catch (PDOException $e) {
        die("Une erreur est survenue lors de la connexion au serveur. Veuillez rafraîchir la page.");
    }
}

// 👇 La clé doit être ICI, en dehors de la fonction 👇
define('IMGBB_API_KEY', 'b8778d75e2c085fbf336a8f1e0c4e7cb'); 