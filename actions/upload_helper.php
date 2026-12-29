<?php
function uploadToSupabase($fileArray, $fileNamePrefix = 'img') {
    // 1. Vérifications de base
    if ($fileArray['error'] !== UPLOAD_ERR_OK) return null;
    if ($fileArray['size'] > 5 * 1024 * 1024) return null; // 5MB max
    if (!is_uploaded_file($fileArray['tmp_name'] ?? '')) return null;

    // Plafond de dimensions AVANT GD : un petit fichier peut déclarer des
    // dimensions énormes et saturer la mémoire du worker (décompression).
    $dims = @getimagesize($fileArray['tmp_name']);
    if ($dims === false || ($dims[0] ?? 0) <= 0 || ($dims[1] ?? 0) <= 0
        || $dims[0] > 8000 || $dims[1] > 8000
        || ((float)$dims[0] * (float)$dims[1]) > 40000000) {
        error_log('upload_helper : image rejetée (dimensions ' . (int)($dims[0] ?? 0) . 'x' . (int)($dims[1] ?? 0) . ')');
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $realMime = $finfo->file($fileArray['tmp_name']);
    $allowedMime = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($realMime, $allowedMime, true)) return null;

    $tmpName = $fileArray['tmp_name'];
    $storageMode = getenv('STORAGE_MODE') ?: 'supabase';

    // 2. Compression et conversion WebP (Ta logique d'origine)
    $image = @imagecreatefromstring(file_get_contents($tmpName));
    $compressedData = null;
    // L'extension est déduite du vrai type du fichier (jamais du nom fourni par l'utilisateur)
    $originalExtension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$realMime];

    if ($image) {
        $width = imagesx($image);
        $height = imagesy($image);
        $maxWidth = 800;

        if ($width > $maxWidth) {
            $newWidth = $maxWidth;
            $newHeight = floor($height * ($maxWidth / $width));
            $newImage = imagecreatetruecolor($newWidth, $newHeight);
            imagealphablending($newImage, false);
            imagesavealpha($newImage, true);
            imagecopyresampled($newImage, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
            imagedestroy($image);
            $image = $newImage;
        }
        ob_start();
        imagewebp($image, null, 75);
        $compressedData = ob_get_clean();
        if ($compressedData === false || $compressedData === '') {
            error_log('upload_helper : échec du ré-encodage WebP');
            imagedestroy($image);
            return null;
        }
        // Vignette 400px (cartes du menu public) generee depuis la meme image
        $thumbData = null;
        if (imagesx($image) > 400) {
            $thumbH = floor(imagesy($image) * (400 / imagesx($image)));
            $thumbImg = imagecreatetruecolor(400, $thumbH);
            imagealphablending($thumbImg, false);
            imagesavealpha($thumbImg, true);
            imagecopyresampled($thumbImg, $image, 0, 0, 0, 0, 400, $thumbH, imagesx($image), imagesy($image));
            ob_start();
            imagewebp($thumbImg, null, 75);
            $thumbData = ob_get_clean();
            if ($thumbData === false || $thumbData === '') $thumbData = null;
            imagedestroy($thumbImg);
        }
        imagedestroy($image);
        $originalExtension = 'webp';
    } else {
        // GD n'a pas pu décoder : on rejette plutôt que de stocker le fichier
        // d'origine tel quel (métadonnées/payloads éventuels).
        error_log('upload_helper : décodage GD impossible, upload rejeté');
        return null;
    }

    if (!preg_match('/^[a-z0-9_-]{1,20}$/', $fileNamePrefix)) $fileNamePrefix = 'img';
    $fileName = $fileNamePrefix . '_' . time() . '_' . bin2hex(random_bytes(16)) . '.' . $originalExtension;

    // 3. MODE VPS : Sauvegarde locale
    if ($storageMode === 'local') {
        $uploadDir = __DIR__ . '/../uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        
        $targetFile = $uploadDir . $fileName;
        if (file_put_contents($targetFile, $compressedData)) {
            @chmod($targetFile, 0644);
            if (!empty($thumbData)) {
                $thumbFile = $uploadDir . preg_replace('/\.[^.]+$/', '_400.' . $originalExtension, $fileName);
                if (@file_put_contents($thumbFile, $thumbData)) @chmod($thumbFile, 0644);
            }
            // On renvoie un chemin relatif (l'URL sera construite par le navigateur)
            return '/uploads/' . $fileName; 
        }
        return null;
    }

    // 4. MODE SUPABASE (Ton mode actuel)
    $supabaseUrl = getenv('SUPABASE_URL');
    $supabaseKey = getenv('SUPABASE_SERVICE_ROLE_KEY');
    if (!$supabaseUrl || !$supabaseKey) return null;

    $cleanUrl = rtrim($supabaseUrl, '/');
    $url = $cleanUrl . '/storage/v1/object/menu-images/' . $fileName;
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $compressedData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'apikey: ' . $supabaseKey,
        'Authorization: Bearer ' . $supabaseKey,
        'Content-Type: ' . ($originalExtension === 'webp' ? 'image/webp' : $realMime),
        'x-upsert: true'
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode == 200 || $httpCode == 201) {
        return $cleanUrl . '/storage/v1/object/public/menu-images/' . $fileName;
    }
    error_log('upload_helper : envoi Supabase échoué (HTTP ' . (int)$httpCode . ')');
    return null;
}

function deleteFromSupabase($fileUrl) {
    $storageMode = getenv('STORAGE_MODE') ?: 'supabase';
    
    // Si on est en mode local
    if ($storageMode === 'local') {
        if (empty($fileUrl) || strpos($fileUrl, '/uploads/') === false) return false;
        $fileName = basename(parse_url($fileUrl, PHP_URL_PATH));
        $filePath = __DIR__ . '/../uploads/' . $fileName;
        $thumbPath = __DIR__ . '/../uploads/' . preg_replace('/\.[^.]+$/', '_400.' . strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), $fileName);
        if (is_file($thumbPath)) @unlink($thumbPath);
        if (file_exists($filePath)) return unlink($filePath);
        return false;
    }

    // Mode Supabase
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
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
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