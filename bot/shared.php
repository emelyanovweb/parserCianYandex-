<?php
// shared.php
require_once 'CianParser.php';

class SharedPage {
    private $db;
    
    public function __construct() {
        $this->db = new SQLite3('cian_bot.db');
    }
    
    public function showFolder($token) {
        $stmt = $this->db->prepare("
            SELECT f.name, f.filters_json, u.username, u.first_name
            FROM folders f 
            JOIN users u ON f.user_id = u.id
            WHERE f.shared_token = ? AND f.is_shared = 1
        ");
        $stmt->bindValue(1, $token, SQLITE3_TEXT);
        $result = $stmt->execute();
        
        if ($folder = $result->fetchArray(SQLITE3_ASSOC)) {
            $offers = $this->getFolderOffers($token);
            $this->renderPage($folder, $offers);
        } else {
            $this->renderError("Папка не найдена или недоступна");
        }
    }
    
    private function getFolderOffers($token) {
        $stmt = $this->db->prepare("
            SELECT o.* 
            FROM offers o 
            JOIN folder_offers fo ON o.id = fo.offer_id 
            JOIN folders f ON fo.folder_id = f.id 
            WHERE f.shared_token = ? 
            ORDER BY fo.added_at DESC
            LIMIT 50
        ");
        $stmt->bindValue(1, $token, SQLITE3_TEXT);
        $result = $stmt->execute();
        
        $offers = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $offers[] = $row;
        }
        
        return $offers;
    }
    
    private function renderPage($folder, $offers) {
        header('Content-Type: text/html; charset=utf-8');
        
        $owner_name = $folder['username'] ? "@{$folder['username']}" : $folder['first_name'];
        $filters = json_decode($folder['filters_json'], true);
        
        echo '<!DOCTYPE html>
        <html lang="ru">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>' . htmlspecialchars($folder['name']) . ' - CIAN Агрегатор</title>
            <style>
                body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
                .container { max-width: 800px; margin: 0 auto; background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                .header { border-bottom: 2px solid #007bff; padding-bottom: 15px; margin-bottom: 20px; }
                .offer { border: 1px solid #ddd; margin-bottom: 20px; padding: 15px; border-radius: 8px; }
                .offer img { max-width: 100%; height: auto; border-radius: 5px; margin-bottom: 10px; }
                .price { font-size: 24px; font-weight: bold; color: #2ecc71; }
                .location { color: #666; margin: 5px 0; }
                .description { margin: 10px 0; color: #333; }
                .filters { background: #f8f9fa; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
                .empty-state { text-align: center; padding: 40px; color: #666; }
                .btn { display: inline-block; padding: 10px 20px; background: #007bff; color: white; text-decoration: none; border-radius: 5px; margin: 5px; }
            </style>
        </head>
        <body>
            <div class="container">
                <div class="header">
                    <h1>' . htmlspecialchars($folder['name']) . '</h1>
                    <p>👤 Владелец: ' . htmlspecialchars($owner_name) . '</p>
                    <p>📊 Объявлений: ' . count($offers) . '</p>
                </div>';
        
        if (!empty($offers)) {
            foreach ($offers as $offer) {
                $images = json_decode($offer['images_json'], true) ?: [];
                $image = !empty($images) ? $images[0] : 'https://via.placeholder.com/400x300?text=No+Image';
                
                echo '<div class="offer">
                        <img src="' . htmlspecialchars($image) . '" alt="' . htmlspecialchars($offer['title']) . '" style="max-width: 400px;">
                        <h3>' . htmlspecialchars($offer['title']) . '</h3>
                        <div class="price">' . htmlspecialchars($offer['price']) . '</div>
                        <div class="location">' . htmlspecialchars($offer['location']) . ' • ' . htmlspecialchars($offer['metro']) . '</div>
                        <div class="description">' . htmlspecialchars($offer['description']) . '</div>
                        <a href="' . htmlspecialchars($offer['url']) . '" target="_blank" class="btn">🔗 Открыть на CIAN</a>
                      </div>';
            }
        } else {
            echo '<div class="empty-state">
                    <h3>📭 В папке пока нет объявлений</h3>
                    <p>Владелец папки еще не добавил объявления или они временно отсутствуют</p>
                  </div>';
        }
        
        echo '</div></body></html>';
    }
    
    private function renderError($message) {
        header('Content-Type: text/html; charset=utf-8');
        
        echo '<!DOCTYPE html>
        <html lang="ru">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Ошибка - CIAN Агрегатор</title>
            <style>
                body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; display: flex; justify-content: center; align-items: center; min-height: 100vh; }
                .error-container { background: white; padding: 40px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); text-align: center; }
                .error-code { font-size: 48px; color: #dc3545; margin-bottom: 20px; }
            </style>
        </head>
        <body>
            <div class="error-container">
                <div class="error-code">❌</div>
                <h1>Папка не доступна</h1>
                <p>' . htmlspecialchars($message) . '</p>
                <p><small>Возможно, владелец отключил публичный доступ или ссылка устарела</small></p>
            </div>
        </body>
        </html>';
    }
}

// Обработка shared ссылки
if (isset($_GET['token'])) {
    $shared = new SharedPage();
    $shared->showFolder($_GET['token']);
} else {
    header("HTTP/1.0 404 Not Found");
    echo "Страница не найдена";
}