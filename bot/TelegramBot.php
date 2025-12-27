<?php
// TelegramBot.php
class TelegramBot {
    private $token;
    private $api_url;
    private $db;
    private $parser;
    
    public function __construct($token) {
        $this->token = $token;
        $this->api_url = "https://api.telegram.org/bot{$token}/";
        $this->parser = new CianParser();
        $this->initDatabase();
    }
    
    private function initDatabase() {
        $this->db = new SQLite3('cian_bot.db');
        $this->createTables();
    }
    
    private function createTables() {
        $tables = [
            "CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                telegram_id INTEGER UNIQUE NOT NULL,
                username TEXT,
                first_name TEXT,
                last_name TEXT,
                current_city TEXT DEFAULT 'Москва',
                current_state TEXT DEFAULT 'main',
                temp_data TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
            
            "CREATE TABLE IF NOT EXISTS folders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                filters_json TEXT NOT NULL,
                is_shared BOOLEAN DEFAULT 1,
                shared_token TEXT UNIQUE,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users (id)
            )",
            
            "CREATE TABLE IF NOT EXISTS offers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                unique_id TEXT UNIQUE NOT NULL,
                title TEXT NOT NULL,
                price TEXT NOT NULL,
                price_value INTEGER NOT NULL,
                price_per_meter TEXT,
                url TEXT NOT NULL,
                location TEXT,
                metro TEXT,
                description TEXT,
                area REAL,
                commercial_type TEXT,
                images_json TEXT,
                parsed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
            
            "CREATE TABLE IF NOT EXISTS folder_offers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                folder_id INTEGER NOT NULL,
                offer_id INTEGER NOT NULL,
                added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (folder_id) REFERENCES folders (id),
                FOREIGN KEY (offer_id) REFERENCES offers (id),
                UNIQUE(folder_id, offer_id)
            )",
            
            "CREATE TABLE IF NOT EXISTS favorites (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                offer_id INTEGER NOT NULL,
                added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users (id),
                FOREIGN KEY (offer_id) REFERENCES offers (id),
                UNIQUE(user_id, offer_id)
            )",
            
            "CREATE TABLE IF NOT EXISTS notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                folder_id INTEGER NOT NULL,
                last_check DATETIME DEFAULT CURRENT_TIMESTAMP,
                is_active BOOLEAN DEFAULT 1,
                FOREIGN KEY (user_id) REFERENCES users (id),
                FOREIGN KEY (folder_id) REFERENCES folders (id)
            )"
        ];
        
        foreach ($tables as $table) {
            $this->db->exec($table);
        }
    }
    
    private function apiRequest($method, $params = []) {
        $url = $this->api_url . $method;
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: multipart/form-data'
        ]);
        
        $result = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($http_code == 200) {
            return json_decode($result, true);
        }
        
        return false;
    }
    
    public function sendMessage($chat_id, $text, $reply_markup = null) {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($reply_markup) {
            $params['reply_markup'] = json_encode($reply_markup);
        }
        
        return $this->apiRequest('sendMessage', $params);
    }
    
    public function sendPhoto($chat_id, $photo, $caption = '', $reply_markup = null) {
        $params = [
            'chat_id' => $chat_id,
            'photo' => $photo,
            'caption' => $caption,
            'parse_mode' => 'HTML'
        ];
        
        if ($reply_markup) {
            $params['reply_markup'] = json_encode($reply_markup);
        }
        
        return $this->apiRequest('sendPhoto', $params);
    }
    
    public function editMessageReplyMarkup($chat_id, $message_id, $reply_markup) {
        $params = [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'reply_markup' => json_encode($reply_markup)
        ];
        
        return $this->apiRequest('editMessageReplyMarkup', $params);
    }
    
    public function answerCallbackQuery($callback_query_id, $text = '') {
        $params = [
            'callback_query_id' => $callback_query_id,
            'text' => $text
        ];
        
        return $this->apiRequest('answerCallbackQuery', $params);
    }
    
    private function ensureUserExists($telegram_id, $user_data) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE telegram_id = ?");
        $stmt->bindValue(1, $telegram_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        if ($result->fetchArray()) {
            return;
        }
        
        $stmt = $this->db->prepare("
            INSERT INTO users (telegram_id, username, first_name, last_name) 
            VALUES (?, ?, ?, ?)
        ");
        $stmt->bindValue(1, $telegram_id, SQLITE3_INTEGER);
        $stmt->bindValue(2, $user_data['username'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(3, $user_data['first_name'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(4, $user_data['last_name'] ?? '', SQLITE3_TEXT);
        $stmt->execute();
    }
    
    private function getUserState($telegram_id) {
        $stmt = $this->db->prepare("SELECT current_state, temp_data FROM users WHERE telegram_id = ?");
        $stmt->bindValue(1, $telegram_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            return [
                'state' => $row['current_state'],
                'temp_data' => $row['temp_data'] ? json_decode($row['temp_data'], true) : []
            ];
        }
        
        return ['state' => 'main', 'temp_data' => []];
    }
    
    private function setUserState($telegram_id, $state, $temp_data = null) {
        $temp_json = $temp_data ? json_encode($temp_data) : null;
        
        $stmt = $this->db->prepare("
            UPDATE users SET current_state = ?, temp_data = ? WHERE telegram_id = ?
        ");
        $stmt->bindValue(1, $state, SQLITE3_TEXT);
        $stmt->bindValue(2, $temp_json, SQLITE3_TEXT);
        $stmt->bindValue(3, $telegram_id, SQLITE3_INTEGER);
        $stmt->execute();
    }
    
    // Клавиатуры
    private function getMainKeyboard() {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '📁 Мои папки', 'callback_data' => 'folders_list'],
                    ['text' => '⭐ Избранное', 'callback_data' => 'favorites_list']
                ],
                [
                    ['text' => '➕ Создать папку', 'callback_data' => 'create_folder'],
                    ['text' => '🔍 Быстрый поиск', 'callback_data' => 'quick_search']
                ],
                [
                    ['text' => '🏙️ Сменить город', 'callback_data' => 'change_city'],
                    ['text' => '🌐 Общие папки', 'callback_data' => 'public_folders']
                ]
            ]
        ];
    }
    
    private function getFolderKeyboard($folder_id, $is_owner = true) {
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '📋 Объявления', 'callback_data' => "folder_offers_{$folder_id}"],
                    ['text' => '🔔 Уведомления', 'callback_data' => "notifications_{$folder_id}"]
                ],
                [
                    ['text' => '🔗 Поделиться', 'callback_data' => "share_folder_{$folder_id}"],
                    ['text' => '📊 Статистика', 'callback_data' => "stats_folder_{$folder_id}"]
                ]
            ]
        ];
        
        if ($is_owner) {
            $keyboard['inline_keyboard'][] = [
                ['text' => '✏️ Редактировать', 'callback_data' => "edit_folder_{$folder_id}"],
                ['text' => '🗑️ Удалить', 'callback_data' => "delete_folder_{$folder_id}"]
            ];
        }
        
        $keyboard['inline_keyboard'][] = [
            ['text' => '⬅️ Назад к папкам', 'callback_data' => 'folders_list']
        ];
        
        return $keyboard;
    }
    
    public function handleUpdate($update) {
        if (isset($update['message'])) {
            $this->handleMessage($update['message']);
        } elseif (isset($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);
        }
    }
    
    private function handleMessage($message) {
        $chat_id = $message['chat']['id'];
        $user_id = $message['from']['id'];
        $text = $message['text'] ?? '';
        
        $this->ensureUserExists($user_id, $message['from']);
        $user_state = $this->getUserState($user_id);
        
        switch ($user_state['state']) {
            case 'awaiting_folder_name':
                $this->createFolder($chat_id, $user_id, $text);
                break;
                
            case 'awaiting_city':
                $this->changeCity($chat_id, $user_id, $text);
                break;
                
            case 'awaiting_filter_min_price':
                $this->handleFilterInput($chat_id, $user_id, 'min_price', $text);
                break;
                
            case 'awaiting_filter_max_price':
                $this->handleFilterInput($chat_id, $user_id, 'max_price', $text);
                break;
                
            case 'awaiting_quick_search':
                $this->handleQuickSearch($chat_id, $user_id, $text);
                break;
                
            default:
                if ($text === '/start') {
                    $this->showWelcomeMenu($chat_id);
                } elseif ($text === '/help') {
                    $this->showHelp($chat_id);
                } else {
                    $this->showMainMenu($chat_id);
                }
                break;
        }
    }
    
    private function showWelcomeMenu($chat_id) {
        $text = "🏠 <b>Добро пожаловать в CIAN Агрегатор!</b>\n\n"
              . "🤖 <b>Что умеет этот бот:</b>\n"
              . "• Создавайте персональные подборки недвижимости\n"
              . "• Настраивайте фильтры под ваши требования\n"
              . "• Получайте уведомления о новых объявлениях\n"
              . "• Сохраняйте понравившиеся предложения\n"
              . "• Делитесь подборками с друзьями\n"
              . "• Ищите недвижимость в любом городе\n\n"
              . "🚀 <b>Начните с создания первой папки!</b>";
              
        $keyboard = [
            'inline_keyboard' => [
                [['text' => '🚀 Начать работу', 'callback_data' => 'main_menu']],
                [['text' => '❓ Как пользоваться', 'callback_data' => 'help']]
            ]
        ];
        
        $this->sendMessage($chat_id, $text, $keyboard);
    }
    
    private function showHelp($chat_id) {
        $text = "📖 <b>Инструкция по использованию</b>\n\n"
              . "📁 <b>Папки</b> - создавайте тематические подборки:\n"
              . "1. Нажмите 'Создать папку'\n"
              . "2. Введите название\n"
              . "3. Настройте фильтры\n"
              . "4. Получайте уведомления!\n\n"
              . "⭐ <b>Избранное</b> - сохраняйте понравившиеся объявления\n\n"
              . "🔔 <b>Уведомления</b> - бот автоматически проверяет новые объявления каждые 10 минут\n\n"
              . "🔗 <b>Шаринг</b> - каждая папка автоматически получает публичную ссылку\n\n"
              . "🏙️ <b>Города</b> - поддерживаются все города из ЦИАН\n\n"
              . "💡 <b>Совет</b>: Создавайте разные папки под разные цели (квартира для семьи, офис, коммерция)";
              
        $keyboard = [
            'inline_keyboard' => [
                [['text' => '🚀 Начать работу', 'callback_data' => 'main_menu']],
                [['text' => '📁 Создать первую папку', 'callback_data' => 'create_folder']]
            ]
        ];
        
        $this->sendMessage($chat_id, $text, $keyboard);
    }
    
    private function showMainMenu($chat_id) {
        $text = "🏠 <b>Главное меню</b>\n\n"
              . "Выберите действие:\n"
              . "📁 <b>Мои папки</b> - ваши подборки\n"
              . "⭐ <b>Избранное</b> - сохраненные объявления\n"
              . "➕ <b>Создать папку</b> - новая подборка\n"
              . "🔍 <b>Быстрый поиск</b> - найти без сохранения\n"
              . "🏙️ <b>Сменить город</b> - изменить локацию\n"
              . "🌐 <b>Общие папки</b> - папки других пользователей";
              
        $this->sendMessage($chat_id, $text, $this->getMainKeyboard());
    }
    
    private function handleCallbackQuery($callback_query) {
        $chat_id = $callback_query['message']['chat']['id'];
        $user_id = $callback_query['from']['id'];
        $data = $callback_query['data'];
        $message_id = $callback_query['message']['message_id'];
        
        $this->answerCallbackQuery($callback_query['id']);
        
        if (strpos($data, 'folder_') === 0) {
            $this->handleFolderCallback($chat_id, $user_id, $data, $message_id);
        } elseif (strpos($data, 'offer_') === 0) {
            $this->handleOfferCallback($chat_id, $user_id, $data, $message_id);
        } elseif (strpos($data, 'public_') === 0) {
            $this->handlePublicCallback($chat_id, $user_id, $data, $message_id);
        } else {
            switch ($data) {
                case 'main_menu':
                    $this->showMainMenu($chat_id);
                    break;
                    
                case 'folders_list':
                    $this->showFoldersList($chat_id, $user_id);
                    break;
                    
                case 'create_folder':
                    $this->askFolderName($chat_id, $user_id);
                    break;
                    
                case 'favorites_list':
                    $this->showFavorites($chat_id, $user_id);
                    break;
                    
                case 'change_city':
                    $this->askCity($chat_id, $user_id);
                    break;
                    
                case 'quick_search':
                    $this->startQuickSearch($chat_id, $user_id);
                    break;
                    
                case 'public_folders':
                    $this->showPublicFolders($chat_id, $user_id);
                    break;
                    
                case 'help':
                    $this->showHelp($chat_id);
                    break;
                    
                default:
                    $this->sendMessage($chat_id, "Выберите действие из меню ⬇️");
                    break;
            }
        }
    }
    
    private function showFoldersList($chat_id, $user_id) {
        $stmt = $this->db->prepare("
            SELECT f.id, f.name, COUNT(fo.id) as offers_count 
            FROM folders f 
            LEFT JOIN folder_offers fo ON f.id = fo.folder_id 
            WHERE f.user_id = (SELECT id FROM users WHERE telegram_id = ?)
            GROUP BY f.id
            ORDER BY f.created_at DESC
        ");
        $stmt->bindValue(1, $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        $folders = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $folders[] = $row;
        }
        
        if (empty($folders)) {
            $text = "📁 У вас пока нет папок\n\n"
                  . "Создайте первую папку для организации ваших подборок недвижимости!\n\n"
                  . "💡 <b>Примеры папок:</b>\n"
                  . "• «Квартира в центре»\n"
                  . "• «Офис до 100к»\n"
                  . "• «Загородный дом»";
            $keyboard = [
                'inline_keyboard' => [
                    [['text' => '➕ Создать первую папку', 'callback_data' => 'create_folder']],
                    [['text' => '🔍 Быстрый поиск', 'callback_data' => 'quick_search']],
                    [['text' => '⬅️ Главное меню', 'callback_data' => 'main_menu']]
                ]
            ];
        } else {
            $text = "📁 <b>Ваши папки</b>\n\n";
            $keyboard = ['inline_keyboard' => []];
            
            foreach ($folders as $folder) {
                $text .= "📂 <b>{$folder['name']}</b> ({$folder['offers_count']} объявлений)\n";
                $keyboard['inline_keyboard'][] = [
                    ['text' => "📂 {$folder['name']}", 'callback_data' => "folder_main_{$folder['id']}"]
                ];
            }
            
            $keyboard['inline_keyboard'][] = [
                ['text' => '➕ Создать папку', 'callback_data' => 'create_folder'],
                ['text' => '🌐 Общие папки', 'callback_data' => 'public_folders']
            ];
            $keyboard['inline_keyboard'][] = [
                ['text' => '⬅️ Главное меню', 'callback_data' => 'main_menu']
            ];
        }
        
        $this->sendMessage($chat_id, $text, $keyboard);
    }
    
    private function askFolderName($chat_id, $user_id) {
        $this->setUserState($user_id, 'awaiting_folder_name');
        $text = "📝 <b>Создание новой папки</b>\n\n"
              . "Введите название для вашей подборки:\n\n"
              . "💡 <b>Примеры:</b>\n"
              . "• Квартира в центре\n"
              . "• Офис до 100к рублей\n"
              . "• Студия для инвестиций\n"
              . "• Коммерческая недвижимость";
        $this->sendMessage($chat_id, $text);
    }
    
    private function createFolder($chat_id, $user_id, $name) {
        if (empty(trim($name))) {
            $this->sendMessage($chat_id, "❌ Название не может быть пустым");
            return;
        }
        
        // Получаем user_id из telegram_id
        $stmt = $this->db->prepare("SELECT id FROM users WHERE telegram_id = ?");
        $stmt->bindValue(1, $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $user_row = $result->fetchArray(SQLITE3_ASSOC);
        
        if (!$user_row) {
            $this->sendMessage($chat_id, "❌ Ошибка пользователя");
            return;
        }
        
        $default_filters = [
            'deal_type' => 'sale',
            'offer_type' => 'flat',
            'min_price' => 0,
            'max_price' => 0,
            'min_area' => 0,
            'max_area' => 0,
            'room1' => 1,
            'room2' => 1,
            'room3' => 1
        ];
        
        // Генерируем уникальный токен для shared ссылки
        $shared_token = uniqid('folder_', true);
        
        $stmt = $this->db->prepare("
            INSERT INTO folders (user_id, name, filters_json, shared_token) 
            VALUES (?, ?, ?, ?)
        ");
        $stmt->bindValue(1, $user_row['id'], SQLITE3_INTEGER);
        $stmt->bindValue(2, $name, SQLITE3_TEXT);
        $stmt->bindValue(3, json_encode($default_filters), SQLITE3_TEXT);
        $stmt->bindValue(4, $shared_token, SQLITE3_TEXT);
        
        if ($stmt->execute()) {
            $this->setUserState($user_id, 'main');
            $folder_id = $this->db->lastInsertRowID();
            
            // Создаем запись уведомлений
            $stmt = $this->db->prepare("
                INSERT INTO notifications (user_id, folder_id) 
                VALUES (?, ?)
            ");
            $stmt->bindValue(1, $user_row['id'], SQLITE3_INTEGER);
            $stmt->bindValue(2, $folder_id, SQLITE3_INTEGER);
            $stmt->execute();
            
            $shared_url = "https://apiwa.ru/cian/bot/shared.php?token={$shared_token}";
            
            $text = "✅ Папка <b>{$name}</b> успешно создана!\n\n"
                  . "🌐 <b>Публичная ссылка:</b>\n"
                  . "<code>{$shared_url}</code>\n\n"
                  . "Теперь настройте фильтры для автоматического сбора объявлений.";
            $this->sendMessage($chat_id, $text, $this->getFolderKeyboard($folder_id));
        } else {
            $this->sendMessage($chat_id, "❌ Ошибка при создании папки");
        }
    }
    
    private function handleFolderCallback($chat_id, $user_id, $data, $message_id) {
        $parts = explode('_', $data);
        $action = $parts[1];
        $folder_id = $parts[2];
        
        // Проверяем владельца папки
        $is_owner = $this->isFolderOwner($user_id, $folder_id);
        
        switch ($action) {
            case 'main':
                $this->showFolderMain($chat_id, $user_id, $folder_id, $is_owner);
                break;
                
            case 'offers':
                $this->showFolderOffers($chat_id, $user_id, $folder_id, $is_owner);
                break;
                
            case 'edit':
                if ($is_owner) {
                    $this->editFolderFilters($chat_id, $user_id, $folder_id);
                } else {
                    $this->sendMessage($chat_id, "❌ Вы не можете редактировать чужую папку");
                }
                break;
                
            case 'share':
                $this->shareFolder($chat_id, $folder_id);
                break;
                
            case 'delete':
                if ($is_owner) {
                    $this->confirmDeleteFolder($chat_id, $user_id, $folder_id, $message_id);
                } else {
                    $this->sendMessage($chat_id, "❌ Вы не можете удалить чужую папку");
                }
                break;
                
            case 'stats':
                $this->showFolderStats($chat_id, $folder_id);
                break;
        }
    }
    
    private function isFolderOwner($user_id, $folder_id) {
        $stmt = $this->db->prepare("
            SELECT f.id 
            FROM folders f 
            JOIN users u ON f.user_id = u.id 
            WHERE f.id = ? AND u.telegram_id = ?
        ");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $stmt->bindValue(2, $user_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        return (bool)$result->fetchArray();
    }
    
    private function showFolderMain($chat_id, $user_id, $folder_id, $is_owner = true) {
        $stmt = $this->db->prepare("
            SELECT f.name, f.filters_json, f.shared_token, 
                   COUNT(fo.id) as offers_count,
                   u.username, u.first_name
            FROM folders f 
            LEFT JOIN folder_offers fo ON f.id = fo.folder_id 
            JOIN users u ON f.user_id = u.id
            WHERE f.id = ?
        ");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        if ($folder = $result->fetchArray(SQLITE3_ASSOC)) {
            $filters = json_decode($folder['filters_json'], true);
            $shared_url = "https://apiwa.ru/cian/bot/shared.php?token={$folder['shared_token']}";
            $owner_name = $folder['username'] ? "@{$folder['username']}" : $folder['first_name'];
            
            $text = "📂 <b>{$folder['name']}</b>\n\n"
                  . "👤 Владелец: {$owner_name}\n"
                  . "📊 Объявлений: {$folder['offers_count']}\n"
                  . "🌐 Публичная: " . ($folder['is_shared'] ? "✅ Да" : "❌ Нет") . "\n\n"
                  . "⚙️ <b>Текущие фильтры:</b>\n"
                  . "• Тип: " . $this->getDealTypeText($filters['deal_type']) . "\n"
                  . "• Недвижимость: " . $this->getOfferTypeText($filters['offer_type']) . "\n";
                  
            if ($filters['min_price'] > 0) {
                $text .= "• Мин. цена: " . number_format($filters['min_price']) . " ₽\n";
            }
            if ($filters['max_price'] > 0) {
                $text .= "• Макс. цена: " . number_format($filters['max_price']) . " ₽\n";
            }
            
            if ($is_owner) {
                $text .= "\n💡 <b>Доступные действия:</b>\n"
                      . "• 📋 Просмотр объявлений\n"
                      . "• ✏️ Изменить фильтры\n"
                      . "• 🔔 Управление уведомлениями\n"
                      . "• 🔗 Поделиться папкой";
            }
            
            $this->sendMessage($chat_id, $text, $this->getFolderKeyboard($folder_id, $is_owner));
        } else {
            $this->sendMessage($chat_id, "❌ Папка не найдена");
        }
    }
    
    private function showFolderOffers($chat_id, $user_id, $folder_id, $is_owner = true, $offset = 0) {
        $limit = 5;
        
        $stmt = $this->db->prepare("
            SELECT o.* 
            FROM offers o 
            JOIN folder_offers fo ON o.id = fo.offer_id 
            WHERE fo.folder_id = ? 
            ORDER BY fo.added_at DESC 
            LIMIT ? OFFSET ?
        ");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $stmt->bindValue(2, $limit, SQLITE3_INTEGER);
        $stmt->bindValue(3, $offset, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        $offers = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $offers[] = $row;
        }
        
        if (empty($offers)) {
            $text = "📭 В этой папке пока нет объявлений";
            if ($is_owner) {
                $text .= "\n\nНастройте фильтры и включите уведомления для автоматического сбора объявлений!";
            }
            $this->sendMessage($chat_id, $text);
            return;
        }
        
        // Получаем информацию о папке для заголовка
        $stmt = $this->db->prepare("SELECT name FROM folders WHERE id = ?");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $folder = $result->fetchArray(SQLITE3_ASSOC);
        $folder_name = $folder['name'] ?? 'Папка';
        
        $this->sendMessage($chat_id, "📂 <b>{$folder_name}</b>\n📄 Показаны объявления " . (($offset/$limit) + 1));
        
        foreach ($offers as $offer) {
            $this->sendOffer($chat_id, $offer, $folder_id, $is_owner);
        }
        
        // Кнопки навигации
        $keyboard = ['inline_keyboard' => []];
        
        // Проверяем есть ли еще объявления
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as total FROM folder_offers WHERE folder_id = ?
        ");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        $total = $result->fetchArray(SQLITE3_ASSOC)['total'];
        
        if ($offset + $limit < $total) {
            $keyboard['inline_keyboard'][] = [
                ['text' => '➡️ Еще объявления', 'callback_data' => "folder_offers_{$folder_id}_" . ($offset + $limit)]
            ];
        }
        
        $keyboard['inline_keyboard'][] = [
            ['text' => '📂 К папке', 'callback_data' => "folder_main_{$folder_id}"],
            ['text' => '📁 К списку папок', 'callback_data' => 'folders_list']
        ];
        
        $this->sendMessage($chat_id, "🔍 Найдено {$total} объявлений", $keyboard);
    }
    
    private function sendOffer($chat_id, $offer, $folder_id = null, $is_owner = true) {
        $images = json_decode($offer['images_json'], true) ?: [];
        $photo = !empty($images) ? $images[0] : 'https://via.placeholder.com/400x300?text=No+Image';
        
        $caption = "<b>{$offer['title']}</b>\n"
                 . "💵 <b>{$offer['price']}</b>\n"
                 . "📏 {$offer['price_per_meter']}\n"
                 . "📍 {$offer['location']}\n"
                 . "🚇 {$offer['metro']}\n\n"
                 . substr($offer['description'], 0, 500) . (strlen($offer['description']) > 500 ? '...' : '');
        
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔗 Открыть на CIAN', 'url' => $offer['url']],
                    ['text' => '⭐ В избранное', 'callback_data' => "offer_favorite_{$offer['id']}"]
                ]
            ]
        ];
        
        if ($folder_id && $is_owner) {
            $keyboard['inline_keyboard'][0][] = ['text' => '🗑️ Удалить', 'callback_data' => "offer_remove_{$offer['id']}_{$folder_id}"];
        }
        
        $this->sendPhoto($chat_id, $photo, $caption, $keyboard);
    }
    
    private function shareFolder($chat_id, $folder_id) {
        $stmt = $this->db->prepare("
            SELECT name, shared_token FROM folders WHERE id = ?
        ");
        $stmt->bindValue(1, $folder_id, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        if ($folder = $result->fetchArray(SQLITE3_ASSOC)) {
            $shared_url = "https://apiwa.ru/cian/bot/shared.php?token={$folder['shared_token']}";
            
            $text = "🔗 <b>Поделиться папкой \"{$folder['name']}\"</b>\n\n"
                  . "Ссылка для просмотра:\n"
                  . "<code>{$shared_url}</code>\n\n"
                  . "Эту ссылку можно отправить любому пользователю - он сможет просмотреть все объявления в папке через веб-интерфейс.";
                  
            $keyboard = [
                'inline_keyboard' => [
                    [['text' => '🌐 Открыть в браузере', 'url' => $shared_url]],
                    [['text' => '📂 К папке', 'callback_data' => "folder_main_{$folder_id}"]]
                ]
            ];
            
            $this->sendMessage($chat_id, $text, $keyboard);
        }
    }
    
    // Публичные папки
    private function showPublicFolders($chat_id, $user_id, $offset = 0) {
        $limit = 10;
        
        $stmt = $this->db->prepare("
            SELECT f.id, f.name, f.shared_token, 
                   COUNT(fo.id) as offers_count,
                   u.username, u.first_name
            FROM folders f 
            LEFT JOIN folder_offers fo ON f.id = fo.folder_id 
            JOIN users u ON f.user_id = u.id
            WHERE f.is_shared = 1
            GROUP BY f.id
            ORDER BY f.created_at DESC
            LIMIT ? OFFSET ?
        ");
        $stmt->bindValue(1, $limit, SQLITE3_INTEGER);
        $stmt->bindValue(2, $offset, SQLITE3_INTEGER);
        $result = $stmt->execute();
        
        $folders = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $folders[] = $row;
        }
        
        if (empty($folders)) {
            $text = "🌐 <b>Публичные папки</b>\n\n"
                  . "Пока нет общедоступных папок.\n\n"
                  . "💡 <b>Совет:</b> Сделайте свои папки публичными, чтобы другие пользователи могли просматривать ваши подборки!";
            $keyboard = [
                'inline_keyboard' => [
                    [['text' => '📁 Мои папки', 'callback_data' => 'folders_list']],
                    [['text' => '⬅️ Главное меню', 'callback_data' => 'main_menu']]
                ]
            ];
        } else {
            $text = "🌐 <b>Публичные папки</b>\n\n";
            $keyboard = ['inline_keyboard' => []];
            
            foreach ($folders as $folder) {
                $owner_name = $folder['username'] ? "@{$folder['username']}" : $folder['first_name'];
                $text .= "📂 <b>{$folder['name']}</b>\n"
                      . "👤 {$owner_name} • {$folder['offers_count']} объявлений\n\n";
                $keyboard['inline_keyboard'][] = [
                    ['text' => "📂 {$folder['name']}", 'callback_data' => "public_view_{$folder['id']}"]
                ];
            }
            
            $keyboard['inline_keyboard'][] = [
                ['text' => '⬅️ Назад', 'callback_data' => 'main_menu'],
                ['text' => '📁 Мои папки', 'callback_data' => 'folders_list']
            ];
        }
        
        $this->sendMessage($chat_id, $text, $keyboard);
    }
    
    private function handlePublicCallback($chat_id, $user_id, $data, $message_id) {
        $parts = explode('_', $data);
        $action = $parts[1];
        $folder_id = $parts[2];
        
        switch ($action) {
            case 'view':
                $this->showFolderMain($chat_id, $user_id, $folder_id, false);
                break;
        }
    }
    
    // Быстрый поиск
    private function startQuickSearch($chat_id, $user_id) {
        $this->setUserState($user_id, 'awaiting_quick_search');
        $text = "🔍 <b>Быстрый поиск</b>\n\n"
              . "Введите поисковый запрос для немедленного поиска на ЦИАН:\n\n"
              . "💡 <b>Примеры запросов:</b>\n"
              . "• квартира москва центр\n"
              . "• офис 50 м² до 100000\n"
              . "• студия аренда\n"
              . "• коммерческая недвижимость\n\n"
              . "Поиск выполняется в реальном времени без сохранения в папки.";
        $this->sendMessage($chat_id, $text);
    }
    
    private function handleQuickSearch($chat_id, $user_id, $query) {
        $this->setUserState($user_id, 'main');
        
        // Показываем сообщение о начале поиска
        $this->sendMessage($chat_id, "🔍 <b>Ищем:</b> {$query}\n\n⏳ Поиск может занять несколько секунд...");
        
        // Здесь можно реализовать быстрый поиск по ЦИАН
        // Для примера используем базовые настройки
        $settings = [
            'start_page' => 1,
            'end_page' => 1,
            'region' => 1,
            'deal_type' => 'sale',
            'offer_type' => 'flat'
        ];
        
        $result = $this->parser->parseMultiplePages($settings);
        
        if (isset($result['offers']) && !empty($result['offers'])) {
            $text = "✅ <b>Найдено {$result['total_offers']} объявлений</b>\n\n"
                  . "💡 <b>Совет:</b> Создайте папку чтобы сохранять такие объявления и получать уведомления о новых!";
            $this->sendMessage($chat_id, $text);
            
            // Показываем первые 3 объявления
            $offers = array_slice($result['offers'], 0, 3);
            foreach ($offers as $offer) {
                $this->sendOffer($chat_id, (object)$offer);
            }
            
            if (count($result['offers']) > 3) {
                $keyboard = [
                    'inline_keyboard' => [
                        [['text' => '📁 Создать папку для поиска', 'callback_data' => 'create_folder']],
                        [['text' => '🔍 Новый поиск', 'callback_data' => 'quick_search']]
                    ]
                ];
                $this->sendMessage($chat_id, "🔍 Показано 3 из {$result['total_offers']} объявлений", $keyboard);
            }
        } else {
            $text = "❌ <b>По запросу ничего не найдено</b>\n\n"
                  . "Попробуйте:\n"
                  . "• Изменить поисковый запрос\n"
                  . "• Проверить правильность написания\n"
                  . "• Использовать более общие слова";
            $keyboard = [
                'inline_keyboard' => [
                    [['text' => '🔍 Новый поиск', 'callback_data' => 'quick_search']],
                    [['text' => '📁 Создать папку', 'callback_data' => 'create_folder']]
                ]
            ];
            $this->sendMessage($chat_id, $text, $keyboard);
        }
    }
    
    private function getDealTypeText($type) {
        $types = [
            'sale' => 'Продажа',
            'rent' => 'Аренда'
        ];
        return $types[$type] ?? $type;
    }
    
    private function getOfferTypeText($type) {
        $types = [
            'flat' => 'Квартира',
            'room' => 'Комната',
            'house' => 'Дом',
            'commercial' => 'Коммерческая'
        ];
        return $types[$type] ?? $type;
    }
    
    // Методы для уведомлений
    public function checkNewOffers() {
        // Получаем все активные уведомления
        $stmt = $this->db->prepare("
            SELECT n.*, f.filters_json, u.telegram_id, f.name as folder_name 
            FROM notifications n 
            JOIN folders f ON n.folder_id = f.id 
            JOIN users u ON n.user_id = u.id 
            WHERE n.is_active = 1
        ");
        $result = $stmt->execute();
        
        while ($notification = $result->fetchArray(SQLITE3_ASSOC)) {
            $this->checkFolderNewOffers($notification);
            
            // Обновляем время последней проверки
            $stmt = $this->db->prepare("
                UPDATE notifications SET last_check = CURRENT_TIMESTAMP 
                WHERE id = ?
            ");
            $stmt->bindValue(1, $notification['id'], SQLITE3_INTEGER);
            $stmt->execute();
        }
    }
    
    private function checkFolderNewOffers($notification) {
        $filters = json_decode($notification['filters_json'], true);
        $filters['start_page'] = 1;
        $filters['end_page'] = 1;
        
        $result = $this->parser->parseMultiplePages($filters);
        
        if (isset($result['offers'])) {
            foreach ($result['offers'] as $offer_data) {
                // Сохраняем объявление в БД
                $offer_id = $this->saveOffer($offer_data);
                
                if ($offer_id) {
                    // Проверяем, нет ли уже этого объявления в папке
                    $stmt = $this->db->prepare("
                        SELECT id FROM folder_offers 
                        WHERE folder_id = ? AND offer_id = ?
                    ");
                    $stmt->bindValue(1, $notification['folder_id'], SQLITE3_INTEGER);
                    $stmt->bindValue(2, $offer_id, SQLITE3_INTEGER);
                    $result_check = $stmt->execute();
                    
                    if (!$result_check->fetchArray()) {
                        // Добавляем в папку
                        $stmt = $this->db->prepare("
                            INSERT INTO folder_offers (folder_id, offer_id) 
                            VALUES (?, ?)
                        ");
                        $stmt->bindValue(1, $notification['folder_id'], SQLITE3_INTEGER);
                        $stmt->bindValue(2, $offer_id, SQLITE3_INTEGER);
                        $stmt->execute();
                        
                        // Отправляем уведомление
                        $this->sendNewOfferNotification(
                            $notification['telegram_id'], 
                            $offer_data, 
                            $notification['folder_name'],
                            $notification['folder_id']
                        );
                    }
                }
            }
        }
    }
    
    private function saveOffer($offer_data) {
        $stmt = $this->db->prepare("
            INSERT OR IGNORE INTO offers 
            (unique_id, title, price, price_value, price_per_meter, url, location, metro, description, area, commercial_type, images_json) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bindValue(1, $offer_data['unique_id'], SQLITE3_TEXT);
        $stmt->bindValue(2, $offer_data['title'], SQLITE3_TEXT);
        $stmt->bindValue(3, $offer_data['price'], SQLITE3_TEXT);
        $stmt->bindValue(4, $offer_data['price_value'], SQLITE3_INTEGER);
        $stmt->bindValue(5, $offer_data['price_per_meter'], SQLITE3_TEXT);
        $stmt->bindValue(6, $offer_data['url'], SQLITE3_TEXT);
        $stmt->bindValue(7, implode(', ', $offer_data['location']), SQLITE3_TEXT);
        $stmt->bindValue(8, $offer_data['metro']['station'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(9, $offer_data['description'], SQLITE3_TEXT);
        $stmt->bindValue(10, $offer_data['area'], SQLITE3_FLOAT);
        $stmt->bindValue(11, $offer_data['commercial_type'], SQLITE3_TEXT);
        $stmt->bindValue(12, json_encode($offer_data['images']), SQLITE3_TEXT);
        
        if ($stmt->execute()) {
            if ($this->db->changes() > 0) {
                return $this->db->lastInsertRowID();
            } else {
                // Объявление уже существует, получаем его ID
                $stmt = $this->db->prepare("SELECT id FROM offers WHERE unique_id = ?");
                $stmt->bindValue(1, $offer_data['unique_id'], SQLITE3_TEXT);
                $result = $stmt->execute();
                if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                    return $row['id'];
                }
            }
        }
        
        return false;
    }
    
    private function sendNewOfferNotification($telegram_id, $offer, $folder_name, $folder_id) {
        $images = $offer['images'] ?? [];
        $photo = !empty($images) ? $images[0] : 'https://via.placeholder.com/400x300?text=No+Image';
        
        $caption = "🆕 <b>Новое объявление для папки \"{$folder_name}\"</b>\n\n"
                 . "<b>{$offer['title']}</b>\n"
                 . "💵 <b>{$offer['price']}</b>\n"
                 . "📏 {$offer['price_per_meter']}\n"
                 . "📍 " . implode(', ', $offer['location']) . "\n"
                 . "🚇 " . ($offer['metro']['station'] ?? '') . "\n\n"
                 . substr($offer['description'], 0, 300) . (strlen($offer['description']) > 300 ? '...' : '');
        
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔗 Открыть на CIAN', 'url' => $offer['url']],
                    ['text' => '⭐ В избранное', 'callback_data' => "offer_favorite_new_{$offer['unique_id']}"]
                ],
                [
                    ['text' => '📂 Перейти к папке', 'callback_data' => "folder_main_{$folder_id}"]
                ]
            ]
        ];
        
        $this->sendPhoto($telegram_id, $photo, $caption, $keyboard);
    }
}