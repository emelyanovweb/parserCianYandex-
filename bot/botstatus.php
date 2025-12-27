<?php
// bot_status.php
$token = '';

function getBotInfo($token) {
    $url = "https://api.telegram.org/bot{$token}/getMe";
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $result = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($result, true);
}

function getWebhookInfo($token) {
    $url = "https://api.telegram.org/bot{$token}/getWebhookInfo";
    
    $ch = curl_init();
    curl_setopt($ch, CURLURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $result = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($result, true);
}

echo "=== Информация о боте ===\n";
$bot_info = getBotInfo($token);
print_r($bot_info);

echo "\n=== Информация о веб-хуке ===\n";
$webhook_info = getWebhookInfo($token);
print_r($webhook_info);