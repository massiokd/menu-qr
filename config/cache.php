<?php
// config/cache.php

function getCache($key, $ttl = 3600) {
    $file = __DIR__ . '/../cache/' . md5($key) . '.json';
    if (file_exists($file) && (time() - filemtime($file)) < $ttl) {
        return json_decode(file_get_contents($file), true);
    }
    return false;
}

function setCache($key, $data) {
    $dir = __DIR__ . '/../cache/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($dir . md5($key) . '.json', json_encode($data));
}

function clearCache($key) {
    $file = __DIR__ . '/../cache/' . md5($key) . '.json';
    if (file_exists($file)) {
        unlink($file);
    }
}
