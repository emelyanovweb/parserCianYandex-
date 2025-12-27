<?php
// setup_webhook.php
require_once 'TelegramBot.php';
require_once 'CianParser.php';

$token = '';
$webhook_url = 'https://site.ru/cian/bot/webhook.php';

function setWebhook($token, $webhook_url) {
    $url = "https://api.telegram.org/bot{$token}/setWebhook";
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, [
        'url' => $webhook_url,
        'max_connections' => 100,
        'allowed_updates' => json_encode(['message', 'callback_query'])
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $result = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code == 200) {
        $response = json_decode($result, true);
        if ($response['ok']) {
            return "✅ Веб-хук успешно установлен!\nURL: {$webhook_url}";
        } else {
            return "❌ Ошибка: " . $response['description'];
        }
    }
    
    return "❌ Ошибка HTTP: {$http_code}";
}

// Устанавливаем веб-хук
echo "Устанавливаю веб-хук...\n";
$result = setWebhook($token, $webhook_url);
echo $result . "\n";

// Проверяем информацию о веб-хуке
function getWebhookInfo($token) {
    $url = "https://api.telegram.org/bot{$token}/getWebhookInfo";
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $result = curl_exec($ch);
    curl_close($ch);
    
    return json_decode($result, true);
}

echo "\nПроверяем информацию о веб-хуке:\n";
$webhook_info = getWebhookInfo($token);
print_r($webhook_info);