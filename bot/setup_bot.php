<?php
// setup_bot.php
$token = '';

// Установка веб-хука
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, "https://api.telegram.org/bot{$token}/setWebhook");
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, [
    'url' => 'https://site.ru/cian/bot/webhook.php',
    'max_connections' => 100,
    'allowed_updates' => json_encode(['message', 'callback_query'])
]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$result = curl_exec($ch);
curl_close($ch);

echo "🤖 Бот настроен и доступен для всех пользователей!\n";
echo "Результат: " . $result . "\n";

// Создаем базу данных
$bot = new TelegramBot($token);
echo "✅ База данных инициализирована\n";
echo "🚀 Бот готов к работе! Пользователи могут начать с команды /start";