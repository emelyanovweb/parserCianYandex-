<?php
// cron_check_offers.php
require_once 'TelegramBot.php';
require_once 'CianParser.php';

$token = '7944596761:AAEgDMH7uoW2k3TXdJAtYSBSnocoNmwxoDw';

// Логируем запуск
file_put_contents('cron_log.txt', date('Y-m-d H:i:s') . " - Запуск проверки новых объявлений\n", FILE_APPEND);

try {
    // Создаем экземпляр бота
    $bot = new TelegramBot($token);
    
    // Проверяем новые объявления
    $result = $bot->checkNewOffers();
    
    // Логируем результат
    file_put_contents('cron_log.txt', date('Y-m-d H:i:s') . " - Проверка завершена\n", FILE_APPEND);
    
    echo "✅ Проверка новых объявлений завершена: " . date('Y-m-d H:i:s') . "\n";
    
} catch (Exception $e) {
    // Логируем ошибку
    file_put_contents('cron_log.txt', date('Y-m-d H:i:s') . " - Ошибка: " . $e->getMessage() . "\n", FILE_APPEND);
    
    echo "❌ Ошибка: " . $e->getMessage() . "\n";
}