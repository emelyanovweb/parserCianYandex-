<?php
// webhook.php
require_once 'TelegramBot.php';
require_once 'CianParser.php';

$config = [
    'telegram_token' => '',
    'webhook_url' => 'site.ru/cian/bot/webhook.php'
];

$bot = new TelegramBot($config['telegram_token']);

// Получаем входящее обновление
$input = file_get_contents('php://input');
$update = json_decode($input, true);

if ($update) {
    $bot->handleUpdate($update);
}

// Проверяем новые объявления каждые 10 минут (для всех пользователей)
if (rand(1, 10) === 1) {
    $bot->checkNewOffers();
}

http_response_code(200);