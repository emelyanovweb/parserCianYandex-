<?php

class YandexRealtyParser {
    
    private $baseUrl = 'https://realty.yandex.ru';
    
    // Категории недвижимости
    const CATEGORY_APARTMENT = 'kvartira';
    const CATEGORY_COMMERCIAL = 'kommercheskaya-nedvizhimost';
    const CATEGORY_HOUSE = 'dom';
    const CATEGORY_NEW_BUILDING = 'novostrojka';
    
    // Типы коммерческой недвижимости
    const COMMERCIAL_TYPE_TRADE = 'torgovoe-pomeshchenie';
    const COMMERCIAL_TYPE_OFFICE = 'ofis';
    const COMMERCIAL_TYPE_WAREHOUSE = 'sklad';
    const COMMERCIAL_TYPE_FREE = 'pomeshchenie-svobodnogo-naznacheniya';
    
    // Типы операций
    const OPERATION_RENT = 'snyat';
    const OPERATION_BUY = 'kupit';
    
    public function __construct() {
        // Настройки по умолчанию
    }
    
    /**
     * Получить список объявлений по параметрам
     */
    public function getOffers($params = []) {
        $url = $this->buildUrl($params);
        $html = $this->fetchData($url);
        
        if (!$html) {
            return [
                'success' => false,
                'error' => 'Не удалось загрузить данные'
            ];
        }
        
        $offers = $this->parseOffers($html);
        $pagination = $this->parsePagination($html);
        $filters = $this->parseAvailableFilters($html);
        
        return [
            'success' => true,
            'data' => [
                'offers' => $offers,
                'pagination' => $pagination,
                'filters' => $filters,
                'search_params' => $params,
                'total_offers' => count($offers),
                'source_url' => $url
            ]
        ];
    }
    
    /**
     * Построить URL для запроса
     */
    private function buildUrl($params) {
        $urlParts = [$this->baseUrl];
        
        // Регион (по умолчанию Москва)
        $region = $params['region'] ?? 'moskva';
        $urlParts[] = $region;
        
        // Операция (аренда/покупка)
        $operation = $params['operation'] ?? self::OPERATION_RENT;
        $urlParts[] = $operation;
        
        // Категория
        if (isset($params['category'])) {
            $urlParts[] = $params['category'];
            
            // Подкатегория для коммерческой недвижимости
            if ($params['category'] === self::CATEGORY_COMMERCIAL && isset($params['commercial_type'])) {
                $urlParts[] = $params['commercial_type'];
            }
        }
        
        $url = implode('/', $urlParts) . '/';
        
        // Параметры фильтров
        $queryParams = [];
        
        // Цена
        if (isset($params['price_min'])) $queryParams['priceMin'] = $params['price_min'];
        if (isset($params['price_max'])) $queryParams['priceMax'] = $params['price_max'];
        
        // Площадь
        if (isset($params['area_min'])) $queryParams['areaMin'] = $params['area_min'];
        if (isset($params['area_max'])) $queryParams['areaMax'] = $params['area_max'];
        
        // Комнаты
        if (isset($params['rooms'])) {
            if (is_array($params['rooms'])) {
                foreach ($params['rooms'] as $room) {
                    $queryParams['roomsTotal'] = $room;
                }
            } else {
                $queryParams['roomsTotal'] = $params['rooms'];
            }
        }
        
        // Районы
        if (isset($params['subLocality']) && is_array($params['subLocality'])) {
            foreach ($params['subLocality'] as $locality) {
                $queryParams['subLocality'] = $locality;
            }
        }
        
        // Метро
        if (isset($params['metro']) && is_array($params['metro'])) {
            foreach ($params['metro'] as $metro) {
                $queryParams['metroGeoId'] = $metro;
            }
        }
        
        // Время до метро
        if (isset($params['time_to_metro'])) {
            $queryParams['timeToMetro'] = $params['time_to_metro'];
        }
        
        // Тип транспорта до метро
        if (isset($params['metro_transport'])) {
            $queryParams['metroTransport'] = $params['metro_transport'];
        }
        
        // Этаж
        if (isset($params['floor'])) $queryParams['floor'] = $params['floor'];
        
        // Страница пагинации
        if (isset($params['page'])) $queryParams['page'] = $params['page'];
        
        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }
        
        return $url;
    }
    
    /**
     * Парсинг списка объявлений
     */
    private function parseOffers($html) {
        $offers = [];
        
        // Находим все блоки с объявлениями
        $offerPattern = '/<li class="OffersSerpItem[^>]*data-test="OffersSerpItem"[^>]*>.*?<\/li>/s';
        preg_match_all($offerPattern, $html, $offerMatches);
        
        foreach ($offerMatches[0] as $offerHtml) {
            $offer = $this->parseSingleOffer($offerHtml);
            if (!empty($offer)) {
                $offers[] = $offer;
            }
        }
        
        return $offers;
    }
    
    /**
     * Парсинг одного объявления
     */
    private function parseSingleOffer($html) {
        $offer = [
            'id' => null,
            'title' => null,
            'description' => null,
            'price' => null,
            'price_per_m2' => null,
            'area' => null,
            'address' => null,
            'metro' => [],
            'images' => [],
            'floor' => null,
            'floors_total' => null,
            'rooms' => null,
            'badges' => [],
            'publish_date' => null,
            'url' => null,
            'author' => null,
            'author_type' => null
        ];
        
        // ID и URL
        if (preg_match('/href="\/offer\/(\d+)\/"/', $html, $idMatch)) {
            $offer['id'] = $idMatch[1];
            $offer['url'] = $this->baseUrl . '/offer/' . $idMatch[1] . '/';
        }
        
        // Заголовок
        if (preg_match('/OffersSerpItemTitle__title[^>]*><span[^>]*>(.*?)<\/span>/s', $html, $titleMatch)) {
            $offer['title'] = trim(strip_tags($titleMatch[1]));
            
            // Извлекаем комнаты из заголовка
            if (preg_match('/(\d+)-комнатная/', $offer['title'], $roomsMatch)) {
                $offer['rooms'] = (int)$roomsMatch[1];
            } elseif (strpos($offer['title'], 'студия') !== false) {
                $offer['rooms'] = 0; // Студия
            }
        }
        
        // Описание
        if (preg_match('/<p class="OffersSerpItem__description">(.*?)<\/p>/s', $html, $descMatch)) {
            $offer['description'] = trim(strip_tags($descMatch[1]));
        }
        
        // Цена
        if (preg_match('/<span>([\d\s]+)&nbsp;₽<\/span>/', $html, $priceMatch)) {
            $offer['price'] = (int)str_replace(' ', '', $priceMatch[1]);
        }
        
        // Цена за м²
        if (preg_match('/OffersSerpItem__price-detail">([\d\s,]+) ₽ за&nbsp;м²<\/div>/', $html, $priceM2Match)) {
            $offer['price_per_m2'] = (int)str_replace([' ', ','], '', $priceM2Match[1]);
        }
        
        // Площадь
        if (preg_match('/([\d,]+)&nbsp;м²/', $html, $areaMatch)) {
            $offer['area'] = (float)str_replace(',', '.', $areaMatch[1]);
        }
        
        // Адрес
        if (preg_match('/AddressWithGeoLinks__addressContainer[^>]*>(.*?)<\/div>/s', $html, $addressMatch)) {
            $offer['address'] = trim(strip_tags($addressMatch[1]));
        }
        
        // Метро
        $metroPattern = '/MetroStation__title">([^<]+)<\/span>.*?MetroWithTime__distance[^>]*><span>([^<]+)<\/span>/s';
        preg_match_all($metroPattern, $html, $metroMatches, PREG_SET_ORDER);
        
        foreach ($metroMatches as $metroMatch) {
            $offer['metro'][] = [
                'name' => trim($metroMatch[1]),
                'time' => trim($metroMatch[2])
            ];
        }
        
        // Этажи
        if (preg_match('/(\d+)&nbsp;этаж&nbsp;из&nbsp;(\d+)/', $html, $floorMatch)) {
            $offer['floor'] = (int)$floorMatch[1];
            $offer['floors_total'] = (int)$floorMatch[2];
        }
        
        // Изображения
        $imagePattern = '/src="(https:\/\/avatars\.mds\.yandex\.net\/get-realty-offers[^"]*app_snippet_small[^"]*)"/';
        preg_match_all($imagePattern, $html, $imageMatches);
        $offer['images'] = array_slice($imageMatches[1], 0, 5); // Максимум 5 изображений
        
        // Дата публикации
        if (preg_match('/OffersSerpItem__publish-date__hide">([^<]+)<\/div>/', $html, $dateMatch)) {
            $offer['publish_date'] = trim($dateMatch[1]);
        }
        
        // Бейджи
        $badgePattern = '/Badge__badgeText[^>]*>([^<]+)<\/div>/';
        preg_match_all($badgePattern, $html, $badgeMatches);
        $offer['badges'] = $badgeMatches[1] ?? [];
        
        // Автор
        if (preg_match('/OffersSerpAuthor__name">([^<]+)<\/div>/', $html, $authorMatch)) {
            $offer['author'] = trim($authorMatch[1]);
            $offer['author_type'] = 'owner';
        } elseif (preg_match('/OffersSerpAuthor__name">([^<]+)<\/a>/', $html, $agencyMatch)) {
            $offer['author'] = trim($agencyMatch[1]);
            $offer['author_type'] = 'agency';
        }
        
        return $offer;
    }
    
    /**
     * Парсинг пагинации
     */
    private function parsePagination($html) {
        $pagination = [
            'current_page' => 1,
            'total_pages' => 1,
            'has_next' => false,
            'has_prev' => false
        ];
        
        // Текущая страница
        if (preg_match('/Pager__radio.*?checked.*?<a[^>]*>(\d+)<\/a>/s', $html, $currentPageMatch)) {
            $pagination['current_page'] = (int)$currentPageMatch[1];
        }
        
        // Все страницы
        preg_match_all('/Pager__radio.*?<a[^>]*>(\d+)<\/a>/s', $html, $pageMatches);
        if (!empty($pageMatches[1])) {
            $pagination['total_pages'] = max($pageMatches[1]);
        }
        
        $pagination['has_next'] = $pagination['current_page'] < $pagination['total_pages'];
        $pagination['has_prev'] = $pagination['current_page'] > 1;
        
        return $pagination;
    }
    
    /**
     * Парсинг доступных фильтров (для расширения функциональности)
     */
    private function parseAvailableFilters($html) {
        return [
            'note' => 'Фильтры могут быть расширены путем парсинга элементов на странице'
        ];
    }
    
    /**
     * Получить информацию о конкретном объявлении по ID
     */
    public function getOfferDetails($offerId) {
        $url = $this->baseUrl . '/offer/' . $offerId . '/';
        $html = $this->fetchData($url);
        
        if (!$html) {
            return ['success' => false, 'error' => 'Объявление не найдено'];
        }
        
        $details = $this->parseOfferDetails($html);
        $details['id'] = $offerId;
        $details['url'] = $url;
        
        return [
            'success' => true,
            'data' => $details
        ];
    }

    /**
     * Парсинг детальной страницы объявления
     */
    private function parseOfferDetails($html) {
        $details = [
            'id' => null,
            'title' => null,
            'description' => null,
            'price' => null,
            'price_per_m2' => null,
            'area' => null,
            'address' => null,
            'metro' => [],
            'images' => [],
            'floor' => null,
            'floors_total' => null,
            'rooms' => null,
            'badges' => [],
            'publish_date' => null,
            'phone' => null,
            'author' => [
                'name' => null,
                'type' => null,
                'agency' => null,
                'photo' => null
            ],
            'building_type' => null,
            'entrance_type' => null,
            'building_series' => null,
            'recommended_purposes' => [],
            'location_features' => [],
            'coordinates' => [
                'latitude' => null,
                'longitude' => null
            ],
            'views_count' => null,
            'price_history' => []
        ];

        // Заголовок и описание
        if (preg_match('/<h1 class="OfferCardSummaryInfo__description[^>]*>(.*?)<\/h1>/s', $html, $titleMatch)) {
            $details['title'] = trim(strip_tags($titleMatch[1]));
        }

        // Цена
        if (preg_match('/<span class="OfferCardSummaryInfo__price[^>]*>([\d\s]+)&nbsp;₽&nbsp;в&nbsp;месяц<\/span>/', $html, $priceMatch)) {
            $details['price'] = (int)str_replace(' ', '', $priceMatch[1]);
        }

        // Цена за м²
        if (preg_match('/OfferCardSummaryInfo__pricePerMeterExtra[^>]*>([\d\s]+) ₽ за&nbsp;м²<\/div>/', $html, $priceM2Match)) {
            $details['price_per_m2'] = (int)str_replace(' ', '', $priceM2Match[1]);
        }

        // Площадь
        if (preg_match('/OfferCardHighlight__value[^>]*>([\d,]+)&nbsp;м²<\/div>/', $html, $areaMatch)) {
            $details['area'] = (float)str_replace(',', '.', $areaMatch[1]);
        }

        // Адрес
        if (preg_match('/CardLocation__addressItem[^>]*>([^<]+)<\/div>/', $html, $addressMatch)) {
            $details['address'] = trim($addressMatch[1]);
        }

        // Метро
        $metroPattern = '/MetroStation__title">([^<]+)<\/span>.*?MetroWithTime__distance[^>]*><span>([^<]+)<\/span>/s';
        preg_match_all($metroPattern, $html, $metroMatches, PREG_SET_ORDER);
        
        foreach ($metroMatches as $metroMatch) {
            $details['metro'][] = [
                'name' => trim($metroMatch[1]),
                'time' => trim($metroMatch[2])
            ];
        }

        // Этажи
        if (preg_match('/OfferCardHighlight__value[^>]*>(\d+) этаж<\/div>.*?OfferCardHighlight__label[^>]*>из (\d+)<\/div>/s', $html, $floorMatch)) {
            $details['floor'] = (int)$floorMatch[1];
            $details['floors_total'] = (int)$floorMatch[2];
        }

        // Изображения
        $imagePattern = '/data-image-src="([^"]*app_large[^"]*)"/';
        preg_match_all($imagePattern, $html, $imageMatches);
        $details['images'] = array_map(function($url) {
            return str_replace('//', 'https://', $url);
        }, $imageMatches[1]);

        // Описание
        if (preg_match('/OfferCardTextDescription__text[^>]*>(.*?)<\/p>/s', $html, $descMatch)) {
            $details['description'] = trim(strip_tags($descMatch[1]));
        }

        // Телефон
        if (preg_match('/OfferCardAuthorInfoContacts__phone[^>]*>([^<]+)<\/a>/', $html, $phoneMatch)) {
            $details['phone'] = trim($phoneMatch[1]);
        }

        // Автор
        if (preg_match('/AuthorName__name[^>]*>([^<]+)<\/span>/', $html, $authorMatch)) {
            $details['author']['name'] = trim($authorMatch[1]);
        }

        // Агентство
        if (preg_match('/AuthorCategory__category[^>]*>([^<]+)<\/a>/', $html, $agencyMatch)) {
            $details['author']['agency'] = trim(strip_tags($agencyMatch[1]));
            $details['author']['type'] = 'agency';
        } else {
            $details['author']['type'] = 'owner';
        }

        // Фото автора
        if (preg_match('/OfferCardAuthorImage__image[^>]*src="([^"]*)"/', $html, $photoMatch)) {
            $details['author']['photo'] = str_replace('//', 'https://', $photoMatch[1]);
        }

        // Характеристики здания
        if (preg_match('/OfferCardFeature__text[^>]*title="([^"]*)"/', $html, $buildingTypeMatch)) {
            $details['building_type'] = trim($buildingTypeMatch[1]);
        }

        // Рекомендуемые назначения
        if (preg_match('/OfferCardBuildingPurposes__root[^>]*>([^<]+)<\/div>/', $html, $purposesMatch)) {
            $purposes = explode(',', strip_tags($purposesMatch[1]));
            $details['recommended_purposes'] = array_map('trim', $purposes);
        }

        // Координаты
        if (preg_match('/data-latitude="([^"]+)"/', $html, $latMatch) && 
            preg_match('/data-longtitude="([^"]+)"/', $html, $lonMatch)) {
            $details['coordinates']['latitude'] = (float)$latMatch[1];
            $details['coordinates']['longitude'] = (float)$lonMatch[1];
        }

        // Количество просмотров
        if (preg_match('/OfferCardSummaryHeader__text[^>]*>сейчас[^,]*,\s*(\d+)\s*просмотр/s', $html, $viewsMatch)) {
            $details['views_count'] = (int)$viewsMatch[1];
        }

        // Бейджи
        $badgePattern = '/Badge__badgeText[^>]*>([^<]+)<\/div>/';
        preg_match_all($badgePattern, $html, $badgeMatches);
        $details['badges'] = $badgeMatches[1] ?? [];

        // История цены
        $historyPattern = '/data-history-date="([^"]+)"\s+data-history-value="([^"]+)"/';
        preg_match_all($historyPattern, $html, $historyMatches, PREG_SET_ORDER);
        
        foreach ($historyMatches as $historyMatch) {
            $details['price_history'][] = [
                'date' => $historyMatch[1],
                'price' => (int)$historyMatch[2]
            ];
        }

        // Особенности расположения
        $locationPattern = '/CardLocationIcons__name[^>]*>([^<]+)<\/div>.*?CardLocationIcons__descr[^>]*>([^<]+)<\/div>/s';
        preg_match_all($locationPattern, $html, $locationMatches, PREG_SET_ORDER);
        
        foreach ($locationMatches as $locationMatch) {
            $details['location_features'][] = [
                'name' => trim($locationMatch[1]),
                'distance' => trim($locationMatch[2])
            ];
        }

        return $details;
    }

    /**
     * Загрузка данных через cURL
     */
    private function fetchData($url) {
        $ch = curl_init();
        
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_ENCODING => 'gzip, deflate'
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        return ($httpCode === 200 && $response) ? $response : null;
    }
}

// Обработка запросов
if (isset($_GET['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    
    $parser = new YandexRealtyParser();
    
    switch ($_GET['action']) {
        case 'parse':
            // Получаем параметры из GET запроса
            $params = [
                'region' => $_GET['region'] ?? 'moskva',
                'operation' => $_GET['operation'] ?? YandexRealtyParser::OPERATION_RENT,
                'category' => $_GET['category'] ?? YandexRealtyParser::CATEGORY_APARTMENT,
                'commercial_type' => $_GET['commercial_type'] ?? null,
                'price_min' => $_GET['price_min'] ?? null,
                'price_max' => $_GET['price_max'] ?? null,
                'area_min' => $_GET['area_min'] ?? null,
                'area_max' => $_GET['area_max'] ?? null,
                'rooms' => isset($_GET['rooms']) ? explode(',', $_GET['rooms']) : null,
                'page' => $_GET['page'] ?? 1
            ];
            
            // Фильтруем пустые значения
            $params = array_filter($params, function($value) {
                return $value !== null && $value !== '';
            });
            
            $result = $parser->getOffers($params);
            break;
            
        case 'offer_details':
            if (isset($_GET['id'])) {
                $result = $parser->getOfferDetails($_GET['id']);
            } else {
                $result = ['success' => false, 'error' => 'Не указан ID объявления'];
            }
            break;
            
        default:
            $result = ['success' => false, 'error' => 'Неизвестное действие'];
    }
    
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// Документация API
?>
<!DOCTYPE html>
<html>
<head>
    <title>Yandex Realty Parser API</title>
    <meta charset="utf-8">
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .endpoint { background: #f5f5f5; padding: 15px; margin: 10px 0; border-radius: 5px; }
        .param { margin: 5px 0; }
        .example { background: #e9e9e9; padding: 10px; border-radius: 3px; font-family: monospace; }
    </style>
</head>
<body>
    <h1>Yandex Realty Parser API</h1>
    
    <div class="endpoint">
        <h3>Поиск объявлений</h3>
        <p><strong>URL:</strong> ?action=parse</p>
        <div class="params">
            <div class="param"><strong>region</strong> - Регион (moskva, moskva_i_moskovskaya_oblast, etc)</div>
            <div class="param"><strong>operation</strong> - snyat (аренда) или kupit (покупка)</div>
            <div class="param"><strong>category</strong> - kvartira, kommercheskaya-nedvizhimost, dom, novostrojka</div>
            <div class="param"><strong>commercial_type</strong> - Для коммерческой: torgovoe-pomeshchenie, ofis, etc</div>
            <div class="param"><strong>price_min, price_max</strong> - Минимальная и максимальная цена</div>
            <div class="param"><strong>area_min, area_max</strong> - Минимальная и максимальная площадь</div>
            <div class="param"><strong>rooms</strong> - Количество комнат (через запятую: 1,2,3)</div>
            <div class="param"><strong>page</strong> - Номер страницы</div>
        </div>
        <div class="example">
            Пример: ?action=parse&region=moskva&operation=snyat&category=kommercheskaya-nedvizhimost&commercial_type=torgovoe-pomeshchenie&price_max=100000&area_min=40&page=1
        </div>
    </div>
    
    <div class="endpoint">
        <h3>Детальная информация об объявлении</h3>
        <p><strong>URL:</strong> ?action=offer_details&id=OFFER_ID</p>
        <div class="example">
            Пример: ?action=offer_details&id=6251598162252571191
        </div>
    </div>
    
    <div class="endpoint">
        <h3>Доступные категории</h3>
        <ul>
            <li>Квартиры: kvartira</li>
            <li>Коммерческая недвижимость: kommercheskaya-nedvizhimost</li>
            <li>Дома: dom</li>
            <li>Новостройки: novostrojka</li>
        </ul>
        
        <h4>Типы коммерческой недвижимости:</h4>
        <ul>
            <li>Торговые помещения: torgovoe-pomeshchenie</li>
            <li>Офисы: ofis</li>
            <li>Склады: sklad</li>
            <li>Помещения свободного назначения: pomeshchenie-svobodnogo-naznacheniya</li>
        </ul>
    </div>
</body>
</html>