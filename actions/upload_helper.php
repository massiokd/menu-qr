<?php
function uploadToSupabase($fileArray, $fileNamePrefix = 'img') {
    $supabaseUrl = getenv('SUPABASE_URL');
    $supabaseKey = getenv('SUPABASE_SERVICE_ROLE_KEY');
    
    if (!$supabaseUrl || !$supabaseKey || $fileArray['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    // ==========================================
    // SÉCURITÉ ANTI-VIRUS & ANTI-PLANTAGE
    // ==========================================
    
    // 1. Vérifier la taille (max 5 Mo pour ne pas saturer la RAM du VPS)
    if ($fileArray['size'] > 5 * 1024 * 1024) {
        error_log("Upload bloqué : Fichier trop volumineux.");
        return null;
    }

    // 2. Vérifier le vrai type du fichier (côté serveur, pas côté client)
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $realMime = $finfo->file($fileArray['tmp_name']);
    $allowedMime = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    if (!in_array($realMime, $allowedMime, true)) {
        error_log("Upload bloqué : Type MIME non autorisé (" . $realMime . ").");
        return null;
    }
    // ==========================================

    $tmpName = $fileArray['tmp_name'];
    $cleanUrl = rtrim($supabaseUrl, '/');
    
    // --- 1. TENTATIVE DE COMPRESSION ET CONVERSION EN WEBP ---
    // Le "@" permet d'ignorer les warnings si le format n'est pas supporté
    $image = @imagecreatefromstring(file_get_contents($tmpName));
    
    // SI PHP N'ARRIVE PAS À LIRE L'IMAGE (ex: AVIF, HEIC, SVG)
    if (!$image) { 
        error_log("Info: Format non supporté par GD. Upload du fichier original brut.");
        
        // On récupère l'extension d'origine
        $extension = pathinfo($fileArray['name'], PATHINFO_EXTENSION);
        if (empty($extension)) {
            $extension = 'jpg'; // Par défaut
        }
        
        // On génère un nom de fichier unique
        $fileName = $fileNamePrefix . '_' . time() . '_' . uniqid() . '.' . $extension;
        $url = $cleanUrl . '/storage/v1/object/menu-images/' . $fileName;
        
        // Upload brut sans compression
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents($tmpName)); 
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'apikey: ' . $supabaseKey,
            'Authorization: Bearer ' . $supabaseKey,
            'Content-Type: ' . $fileArray['type'],
            'x-upsert: true'
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode == 200 || $httpCode == 201) {
            return $cleanUrl . '/storage/v1/object/public/menu-images/' . $fileName;
        }
        
        error_log("Supabase Upload Fallback Error ($httpCode): " . $response);
        return null; 
    }

    // --- 2. SI L'IMAGE EST LISIBLE : REDIMENSIONNEMENT ET WEBP ---
    $width = imagesx($image);
    $height = imagesy($image);
    $maxWidth = 800;

    if ($width > $maxWidth) {
        $newWidth = $maxWidth;
        $newHeight = floor($height * ($maxWidth / $width));
        $newImage = imagecreatetruecolor($newWidth, $newHeight);
        
        // Garder la transparence pour le logo (PNG, WebP)
        imagealphablending($newImage, false);
        imagesavealpha($newImage, true);
        
        imagecopyresampled($newImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($image);
        $image = $newImage;
    }

    // Conversion en WebP (Qualité 75)
    ob_start();
    imagewebp($image, null, 75);
    $compressedData = ob_get_clean();
    imagedestroy($image);

    // --- 3. UPLOAD VERS SUPABASE STORAGE ---
    $fileName = $fileNamePrefix . '_' . time() . '_' . uniqid() . '.webp';
    $url = $cleanUrl . '/storage/v1/object/menu-images/' . $fileName;
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $compressedData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'apikey: ' . $supabaseKey,
        'Authorization: Bearer ' . $supabaseKey,
        'Content-Type: image/webp', 
        'x-upsert: true'
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode == 200 || $httpCode == 201) {
        return $cleanUrl . '/storage/v1/object/public/menu-images/' . $fileName;
    }
    
    error_log("Supabase Upload Error ($httpCode): " . $response);
    return null;
}

// La fonction deleteFromSupabase reste inchangée
function deleteFromSupabase($fileUrl) {
    $supabaseUrl = getenv('SUPABASE_URL');
    $supabaseKey = getenv('SUPABASE_SERVICE_ROLE_KEY');
    if (!$supabaseUrl || !$supabaseKey || empty($fileUrl)) return false;
    
    $filename = basename(parse_url($fileUrl, PHP_URL_PATH));
    if (!$filename) return false;
    
    $cleanUrl = rtrim($supabaseUrl, '/');
    $url = $cleanUrl . '/storage/v1/object/menu-images/' . $filename;
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'apikey: ' . $supabaseKey,
        'Authorization: Bearer ' . $supabaseKey
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    return $httpCode == 200 || $httpCode == 204;
}
?>