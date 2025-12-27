<?php

class UnifiedRealtyParser {
    private $base_url_cian = "https://www.cian.ru/cat.php";
    private $base_url_yandex = "https://realty.yandex.ru";
    private $user_agent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36";
    private $xlsx_filename = "";
    
    // Константы для Yandex
    const CATEGORY_APARTMENT = 'kvartira';
    const CATEGORY_COMMERCIAL = 'kommercheskaya-nedvizhimost';
    const CATEGORY_HOUSE = 'dom';
    const CATEGORY_NEW_BUILDING = 'novostrojka';
    const COMMERCIAL_TYPE_TRADE = 'torgovoe-pomeshchenie';
    const COMMERCIAL_TYPE_OFFICE = 'ofis';
    const COMMERCIAL_TYPE_WAREHOUSE = 'sklad';
    const COMMERCIAL_TYPE_FREE = 'pomeshchenie-svobodnogo-naznacheniya';
    const OPERATION_RENT = 'snyat';
    const OPERATION_BUY = 'kupit';
    
    public function __construct() {
        $this->xlsx_filename = "realty_parser_" . date('Y-m-d_H-i-s') . ".xlsx";
    }
    
    // ========== ОБЩИЕ МЕТОДЫ ==========
    
    private function makeRequest($url) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->user_agent);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
            'Accept-Language: ru-RU,ru;q=0.8,en-US;q=0.5,en;q=0.3',
            'Connection: keep-alive',
        ]);
        
        $result = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        return ($http_code === 200 && $result) ? $result : false;
    }
    
    private function removeDuplicateOffers($offers) {
        $unique_offers = [];
        $seen_ids = [];
        
        foreach ($offers as $offer) {
            $offer_id = $offer['unique_id'] ?? md5($offer['url'] ?? '');
            if (!in_array($offer_id, $seen_ids)) {
                $seen_ids[] = $offer_id;
                $unique_offers[] = $offer;
            }
        }
        
        return $unique_offers;
    }
    
    private function generateImageFormula($image_urls) {
        if (empty($image_urls)) {
            return "Нет фото";
        }
        
        $first_image = $image_urls[0];
        return '=IMAGE("' . $first_image . '")';
    }
    
    // ========== CIAN PARSER ==========
    
    private function parseCianOfferCard($html) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        
        $offer = [
            "source" => "cian",
            "title" => "",
            "subtitle" => "",
            "price" => "",
            "price_per_meter" => "",
            "url" => "",
            "location" => [],
            "metro" => [],
            "description" => "",
            "author" => [],
            "images" => [],
            "details" => [],
            "labels" => [],
            "contacts" => "",
            "area" => "",
            "commercial_type" => "",
            "price_value" => 0,
            "unique_id" => ""
        ];
        
        // Заголовок
        $titleNodes = $xpath->query('//span[@data-mark="OfferTitle"] | //h2 | //div[contains(@class, "title")]//a');
        if ($titleNodes->length > 0) {
            $offer["title"] = trim($titleNodes->item(0)->textContent);
        }
        
        // Подзаголовок
        $subtitleNodes = $xpath->query('//span[@data-mark="OfferSubtitle"] | //div[contains(@class, "subtitle")]');
        if ($subtitleNodes->length > 0) {
            $offer["subtitle"] = trim($subtitleNodes->item(0)->textContent);
            
            if (preg_match('/([\d,]+)\s*м²/ui', $offer["subtitle"], $matches)) {
                $offer["area"] = (float)str_replace(',', '.', $matches[1]);
            }
            
            $subtitle_lower = mb_strtolower($offer["subtitle"]);
            $title_lower = mb_strtolower($offer["title"]);
            
            if (strpos($subtitle_lower, 'офис') !== false || strpos($title_lower, 'офис') !== false) {
                $offer["commercial_type"] = "office";
            } elseif (strpos($subtitle_lower, 'торг') !== false || strpos($title_lower, 'торг') !== false) {
                $offer["commercial_type"] = "retail";
            } elseif (strpos($subtitle_lower, 'склад') !== false || strpos($title_lower, 'склад') !== false) {
                $offer["commercial_type"] = "warehouse";
            } elseif (strpos($subtitle_lower, 'производ') !== false || strpos($title_lower, 'производ') !== false) {
                $offer["commercial_type"] = "industrial";
            } elseif (strpos($subtitle_lower, 'помещен') !== false || strpos($title_lower, 'помещен') !== false) {
                $offer["commercial_type"] = "commercial";
            } else {
                $offer["commercial_type"] = "residential";
            }
        }
        
        // Цена
        $priceNodes = $xpath->query('//span[@data-mark="MainPrice"] | //div[contains(@class, "price")] | //span[contains(@class, "price")]');
        if ($priceNodes->length > 0) {
            $offer["price"] = trim($priceNodes->item(0)->textContent);
            if (preg_match('/([\d\s]+)/', $offer["price"], $matches)) {
                $offer["price_value"] = (int)str_replace([' ', ' '], '', $matches[1]);
            }
        }
        
        // Цена за м²
        $pricePerMeterNodes = $xpath->query('//p[@data-mark="PriceInfo"] | //div[contains(@class, "price-per-meter")]');
        if ($pricePerMeterNodes->length > 0) {
            $offer["price_per_meter"] = trim($pricePerMeterNodes->item(0)->textContent);
        }
        
        // Ссылка на объявление
        $linkNodes = $xpath->query('//a[contains(@href, "cian.ru/")]');
        if ($linkNodes->length > 0) {
            foreach ($linkNodes as $link) {
                $href = $link->getAttribute('href');
                if (strpos($href, 'cian.ru/sale/') !== false || 
                    strpos($href, 'cian.ru/rent/') !== false ||
                    strpos($href, 'cian.ru/commercial/') !== false) {
                    $offer["url"] = $href;
                    if (strpos($offer["url"], 'http') === false) {
                        $offer["url"] = 'https://www.cian.ru' . $offer["url"];
                    }
                    $offer["unique_id"] = md5($offer["url"]);
                    break;
                }
            }
        }
        
        // Метро
        $metroNodes = $xpath->query('//div[contains(@class, "geo")]//a | //div[contains(@class, "SpecialGeo")]//a | //span[contains(@class, "metro")]');
        if ($metroNodes->length > 0) {
            $metroText = trim($metroNodes->item(0)->textContent);
            $remotenessNodes = $xpath->query('//span[contains(@class, "remoteness")] | //div[contains(@class, "remoteness")]');
            $remoteness = $remotenessNodes->length > 0 ? trim($remotenessNodes->item(0)->textContent) : '';
            
            $offer["metro"] = [
                "station" => $metroText,
                "remoteness" => $remoteness
            ];
        }
        
        // Локация
        $geoLabels = $xpath->query('//a[@data-name="GeoLabel"] | //div[contains(@class, "address")]//a | //div[contains(@class, "location")]');
        $locations = [];
        foreach ($geoLabels as $label) {
            $locationText = trim($label->textContent);
            if ($locationText && !in_array($locationText, $locations)) {
                $locations[] = $locationText;
            }
        }
        $offer["location"] = $locations;
        
        // Описание
        $descNodes = $xpath->query('//div[@data-name="Description"]//p | //div[contains(@class, "description")]');
        if ($descNodes->length > 0) {
            $offer["description"] = trim($descNodes->item(0)->textContent);
        }
        
        // Контакты и автор
        $authorNodes = $xpath->query('//div[contains(@class, "contact")]//a | //div[contains(@class, "agent")]//a | //div[contains(@class, "seller")]');
        if ($authorNodes->length > 0) {
            $offer["author"] = [
                "name" => trim($authorNodes->item(0)->textContent),
                "type" => "agent"
            ];
            $offer["contacts"] = trim($authorNodes->item(0)->textContent);
        }
        
        // Дополнительные контакты
        $phoneNodes = $xpath->query('//span[contains(@class, "phone")] | //a[contains(@href, "tel:")]');
        if ($phoneNodes->length > 0) {
            $phone = trim($phoneNodes->item(0)->textContent);
            if ($phone && !empty($phone)) {
                $offer["contacts"] .= ($offer["contacts"] ? ", " : "") . $phone;
            }
        }
        
        // Изображения
        $imgNodes = $xpath->query('//img[contains(@src, "cian.ru") or contains(@src, "images.cdn-cian.ru")]');
        $images = [];
        foreach ($imgNodes as $img) {
            $src = $img->getAttribute('src');
            if ($src && strpos($src, 'data:image') === false) {
                $images[] = $src;
            }
        }
        $offer["images"] = array_slice(array_unique($images), 0, 5);
        
        // Лейблы
        $labelNodes = $xpath->query('//span[contains(@class, "label")] | //div[contains(@class, "label")]');
        $labels = [];
        foreach ($labelNodes as $label) {
            $labelText = trim($label->textContent);
            if ($labelText && !in_array($labelText, $labels)) {
                $labels[] = $labelText;
            }
        }
        $offer["labels"] = $labels;
        
        return $offer;
    }
    
    public function parseCianPage($url) {
        $html = $this->makeRequest($url);
        if (!$html) {
            return ["error" => "Failed to fetch page"];
        }
        
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        
        $offerCards = $xpath->query('//article[contains(@class, "container")] | //div[contains(@data-name, "Offer")] | //div[contains(@class, "offer-container")] | //div[contains(@class, "card")]');
        
        $offers = [];
        
        foreach ($offerCards as $card) {
            $cardHtml = $dom->saveHTML($card);
            $offer = $this->parseCianOfferCard($cardHtml);
            if (!empty($offer["title"]) || !empty($offer["price"])) {
                $offers[] = $offer;
            }
        }
        
        return [
            "stats" => [
                "total_offers" => count($offers),
                "page_url" => $url
            ],
            "offers" => $offers
        ];
    }
    
    private function buildCianUrl($page, $settings) {
        $params = [
            'engine_version' => 2,
            'p' => $page,
            'region' => $settings['region'],
            'deal_type' => $settings['deal_type']
        ];
        
        if ($settings['commercial']) {
            $params['offer_type'] = 'commercial';
            if ($settings['commercial_type'] != 'all') {
                $params['commercial_type'] = $settings['commercial_type'];
            }
        } else {
            $params['offer_type'] = $settings['offer_type'];
            if ($settings['offer_type'] == 'flat' || $settings['offer_type'] == 'room') {
                if ($settings['room1']) $params['room1'] = 1;
                if ($settings['room2']) $params['room2'] = 1;
                if ($settings['room3']) $params['room3'] = 1;
            }
        }
        
        if ($settings['min_price'] > 0) {
            $params['minprice'] = $settings['min_price'];
        }
        if ($settings['max_price'] > 0) {
            $params['maxprice'] = $settings['max_price'];
        }
        
        return $this->base_url_cian . '?' . http_build_query($params);
    }
    
    // ========== YANDEX PARSER (ОРИГИНАЛЬНАЯ СТРУКТУРА) ==========
    
    /**
     * Построить URL для запроса Яндекс
     */
    private function buildYandexUrl($params) {
        $urlParts = [$this->base_url_yandex];
        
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
     * Парсинг списка объявлений Яндекс
     */
    private function parseYandexOffers($html) {
        $offers = [];
        
        // Находим все блоки с объявлениями
        $offerPattern = '/<li class="OffersSerpItem[^>]*data-test="OffersSerpItem"[^>]*>.*?<\/li>/s';
        preg_match_all($offerPattern, $html, $offerMatches);
        
        foreach ($offerMatches[0] as $offerHtml) {
            $offer = $this->parseSingleYandexOffer($offerHtml);
            if (!empty($offer)) {
                $offers[] = $offer;
            }
        }
        
        return $offers;
    }
    
    /**
     * Парсинг одного объявления Яндекс
     */
    private function parseSingleYandexOffer($html) {
        $offer = [
            'source' => 'yandex',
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
            'author_type' => null,
            'unique_id' => null,
            'commercial_type' => 'residential'
        ];
        
        // ID и URL
        if (preg_match('/href="\/offer\/(\d+)\/"/', $html, $idMatch)) {
            $offer['id'] = $idMatch[1];
            $offer['url'] = $this->base_url_yandex . '/offer/' . $idMatch[1] . '/';
            $offer['unique_id'] = 'yandex_' . $idMatch[1];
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
            
            // Определяем тип коммерческой недвижимости
            $title_lower = mb_strtolower($offer['title']);
            if (strpos($title_lower, 'офис') !== false) {
                $offer['commercial_type'] = "office";
            } elseif (strpos($title_lower, 'торг') !== false) {
                $offer['commercial_type'] = "retail";
            } elseif (strpos($title_lower, 'склад') !== false) {
                $offer['commercial_type'] = "warehouse";
            } elseif (strpos($title_lower, 'производ') !== false) {
                $offer['commercial_type'] = "industrial";
            } elseif (strpos($title_lower, 'коммерч') !== false) {
                $offer['commercial_type'] = "commercial";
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
     * Парсинг пагинации Яндекс
     */
    private function parseYandexPagination($html) {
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
    
    public function parseYandexPage($settings) {
        $url = $this->buildYandexUrl($settings);
        $html = $this->makeRequest($url);
        
        if (!$html) {
            return [
                'success' => false,
                'error' => 'Не удалось загрузить данные Yandex'
            ];
        }
        
        $offers = $this->parseYandexOffers($html);
        $pagination = $this->parseYandexPagination($html);
        
        return [
            "success" => true,
            "data" => [
                "offers" => $offers,
                "pagination" => $pagination,
                "total_offers" => count($offers),
                "source_url" => $url
            ]
        ];
    }
    
    // ========== XLSX GENERATION (ОДИН ЛИСТ) ==========
    
    public function createXLSX($cian_offers, $yandex_offers) {
        $filename = $this->xlsx_filename;
        $filepath = __DIR__ . '/' . $filename;
        
        $unique_cian = $this->removeDuplicateOffers($cian_offers);
        $unique_yandex = $this->removeDuplicateOffers($yandex_offers);
        
        $xlsx_data = $this->generateXLSXContent($unique_cian, $unique_yandex);
        if ($xlsx_data) {
            file_put_contents($filepath, $xlsx_data);
        }
        
        return [
            'filename' => $filename,
            'cian_offers' => count($cian_offers),
            'yandex_offers' => count($yandex_offers),
            'unique_cian' => count($unique_cian),
            'unique_yandex' => count($unique_yandex)
        ];
    }
    
    private function generateXLSXContent($cian_offers, $yandex_offers) {
        $zip = new ZipArchive();
        $temp_file = tempnam(sys_get_temp_dir(), 'xlsx');
        
        if ($zip->open($temp_file, ZipArchive::CREATE) === TRUE) {
            $this->addXLSXStructure($zip, $cian_offers, $yandex_offers);
            $zip->close();
            
            $content = file_get_contents($temp_file);
            unlink($temp_file);
            return $content;
        }
        
        return false;
    }
    
    private function addXLSXStructure($zip, $cian_offers, $yandex_offers) {
        // [Content_Types].xml
        $content_types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
</Types>';
        $zip->addFromString('[Content_Types].xml', $content_types);
        
        // _rels/.rels
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>';
        $zip->addFromString('_rels/.rels', $rels);
        
        // xl/workbook.xml
        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<sheets>
<sheet name="Недвижимость" sheetId="1" r:id="rId1"/>
</sheets>
</workbook>';
        $zip->addFromString('xl/workbook.xml', $workbook);
        
        // xl/_rels/workbook.xml.rels
        $workbook_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
</Relationships>';
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbook_rels);
        
        // xl/sharedStrings.xml
        $shared_strings = $this->generateSharedStrings($cian_offers, $yandex_offers);
        $zip->addFromString('xl/sharedStrings.xml', $shared_strings);
        
        // xl/worksheets/sheet1.xml
        $worksheet = $this->generateSingleWorksheet($cian_offers, $yandex_offers);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    }
    
    private function generateSharedStrings($cian_offers, $yandex_offers) {
        $strings = [];
        
        // Общие заголовки для всех данных
        $headers = [
            'Источник', 'ID', 'Фото', 'Название', 'Описание', 'Цена', 'Цена за м²', 
            'Площадь (м²)', 'Адрес', 'Метро', 'Время до метро', 'Этаж', 'Этажей всего', 
            'Комнат', 'Автор', 'Тип автора', 'Контакты', 'Дата публикации', 
            'Бейджи/Лейблы', 'Ссылка', 'Тип недвижимости'
        ];
        
        foreach ($headers as $header) {
            $strings[] = $header;
        }
        
        // Данные CIAN
        foreach ($cian_offers as $offer) {
            $this->addOfferToStrings($offer, $strings, 'cian');
        }
        
        // Данные Yandex
        foreach ($yandex_offers as $offer) {
            $this->addOfferToStrings($offer, $strings, 'yandex');
        }
        
        $string_table = '';
        foreach ($strings as $string) {
            $string_table .= '<si><t>' . htmlspecialchars($string) . '</t></si>';
        }
        
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">
' . $string_table . '
</sst>';
    }
    
    private function addOfferToStrings($offer, &$strings, $source) {
        $image_formula = $this->generateImageFormula($offer['images']);
        
        // Обработка метро
        $metro_station = '';
        $metro_time = '';
        if ($source === 'cian') {
            $metro_station = isset($offer['metro']['station']) ? $offer['metro']['station'] : '';
            $metro_time = isset($offer['metro']['remoteness']) ? $offer['metro']['remoteness'] : '';
        } else {
            if (!empty($offer['metro'])) {
                $metro_station = $offer['metro'][0]['name'] ?? '';
                $metro_time = $offer['metro'][0]['time'] ?? '';
            }
        }
        
        // Обработка бейджей/лейблов
        $badges_labels = '';
        if ($source === 'cian') {
            $badges_labels = implode(", ", $offer['labels'] ?? []);
        } else {
            $badges_labels = implode(", ", $offer['badges'] ?? []);
        }
        
        // Обработка цены
        $price = $source === 'cian' ? ($offer['price'] ?? '') : ($offer['price'] ?? '');
        $price_per_m2 = $source === 'cian' ? ($offer['price_per_meter'] ?? '') : ($offer['price_per_m2'] ?? '');
        
        $values = [
            $source === 'cian' ? 'CIAN' : 'Yandex',
            $offer['id'] ?? '',
            $image_formula,
            $offer['title'] ?? '',
            $offer['description'] ?? '',
            $price,
            $price_per_m2,
            $offer['area'] ?? '',
            $source === 'cian' ? (implode(", ", $offer['location'] ?? [])) : ($offer['address'] ?? ''),
            $metro_station,
            $metro_time,
            $offer['floor'] ?? '',
            $offer['floors_total'] ?? '',
            $offer['rooms'] ?? '',
            $source === 'cian' ? ($offer['author']['name'] ?? '') : ($offer['author'] ?? ''),
            $source === 'cian' ? ($offer['author']['type'] ?? '') : ($offer['author_type'] ?? ''),
            $offer['contacts'] ?? '',
            $offer['publish_date'] ?? '',
            $badges_labels,
            $offer['url'] ?? '',
            $offer['commercial_type'] ?? 'residential'
        ];
        
        foreach ($values as $value) {
            $strings[] = $value;
        }
    }
    
    private function generateSingleWorksheet($cian_offers, $yandex_offers) {
        $rows = '';
        $string_index = 0;
        $headers_count = 21;
        
        // Заголовки
        $row = '<row r="1">';
        for ($i = 0; $i < $headers_count; $i++) {
            $row .= '<c r="' . chr(65 + $i) . '1" t="s"><v>' . $string_index . '</v></c>';
            $string_index++;
        }
        $row .= '</row>';
        $rows .= $row;
        
        // Данные CIAN
        $row_num = 2;
        foreach ($cian_offers as $offer) {
            $rows .= $this->generateOfferRow($offer, $row_num, $string_index, 'cian');
            $row_num++;
            $string_index += $headers_count;
        }
        
        // Данные Yandex
        foreach ($yandex_offers as $offer) {
            $rows .= $this->generateOfferRow($offer, $row_num, $string_index, 'yandex');
            $row_num++;
            $string_index += $headers_count;
        }
        
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
<sheetData>
' . $rows . '
</sheetData>
</worksheet>';
    }
    
    private function generateOfferRow($offer, $row_num, $string_index, $source) {
        $image_formula = $this->generateImageFormula($offer['images']);
        
        // Обработка метро
        $metro_station = '';
        $metro_time = '';
        if ($source === 'cian') {
            $metro_station = isset($offer['metro']['station']) ? $offer['metro']['station'] : '';
            $metro_time = isset($offer['metro']['remoteness']) ? $offer['metro']['remoteness'] : '';
        } else {
            if (!empty($offer['metro'])) {
                $metro_station = $offer['metro'][0]['name'] ?? '';
                $metro_time = $offer['metro'][0]['time'] ?? '';
            }
        }
        
        // Обработка бейджей/лейблов
        $badges_labels = '';
        if ($source === 'cian') {
            $badges_labels = implode(", ", $offer['labels'] ?? []);
        } else {
            $badges_labels = implode(", ", $offer['badges'] ?? []);
        }
        
        // Обработка цены
        $price = $source === 'cian' ? ($offer['price'] ?? '') : ($offer['price'] ?? '');
        $price_per_m2 = $source === 'cian' ? ($offer['price_per_meter'] ?? '') : ($offer['price_per_m2'] ?? '');
        
        $row = '<row r="' . $row_num . '">';
        
        $values = [
            $source === 'cian' ? 'CIAN' : 'Yandex',
            $offer['id'] ?? '',
            $image_formula,
            $offer['title'] ?? '',
            $offer['description'] ?? '',
            $price,
            $price_per_m2,
            $offer['area'] ?? '',
            $source === 'cian' ? (implode(", ", $offer['location'] ?? [])) : ($offer['address'] ?? ''),
            $metro_station,
            $metro_time,
            $offer['floor'] ?? '',
            $offer['floors_total'] ?? '',
            $offer['rooms'] ?? '',
            $source === 'cian' ? ($offer['author']['name'] ?? '') : ($offer['author'] ?? ''),
            $source === 'cian' ? ($offer['author']['type'] ?? '') : ($offer['author_type'] ?? ''),
            $offer['contacts'] ?? '',
            $offer['publish_date'] ?? '',
            $badges_labels,
            $offer['url'] ?? '',
            $offer['commercial_type'] ?? 'residential'
        ];
        
        for ($i = 0; $i < 21; $i++) {
            $row .= '<c r="' . chr(65 + $i) . $row_num . '" t="s"><v>' . $string_index . '</v></c>';
            $string_index++;
        }
        
        $row .= '</row>';
        return $row;
    }
    
    // ========== MAIN PARSING METHOD ==========
    
    public function parseMultipleSources($settings) {
        $default_settings = [
            "start_page" => 1,
            "end_page" => 2,
            "region" => 1,
            "deal_type" => "sale",
            "offer_type" => "flat",
            "room1" => 1,
            "room2" => 1,
            "room3" => 0,
            "commercial" => 0,
            "commercial_type" => "all",
            "min_price" => 0,
            "max_price" => 0,
            "min_area" => 0,
            "max_area" => 0,
            "parse_cian" => true,
            "parse_yandex" => true
        ];
        
        $settings = array_merge($default_settings, $settings);
        
        $all_cian_offers = [];
        $all_yandex_offers = [];
        $console_output = [];
        
        // Парсинг CIAN (только если выбран)
        if ($settings['parse_cian']) {
            $console_output[] = "=== ПАРСИНГ CIAN ===";
            for ($page = $settings['start_page']; $page <= $settings['end_page']; $page++) {
                $url = $this->buildCianUrl($page, $settings);
                $console_output[] = "Parsing CIAN page {$page}: " . $url;
                
                $result = $this->parseCianPage($url);
                
                if (isset($result['offers'])) {
                    $filtered_offers = array_filter($result['offers'], function($offer) use ($settings) {
                        $price_ok = true;
                        $area_ok = true;
                        
                        if ($settings['min_price'] > 0 && isset($offer['price_value'])) {
                            $price_ok = $offer['price_value'] >= $settings['min_price'];
                        }
                        if ($settings['max_price'] > 0 && isset($offer['price_value'])) {
                            $price_ok = $price_ok && ($offer['price_value'] <= $settings['max_price']);
                        }
                        
                        if ($settings['min_area'] > 0 && isset($offer['area'])) {
                            $area_ok = $offer['area'] >= $settings['min_area'];
                        }
                        if ($settings['max_area'] > 0 && isset($offer['area'])) {
                            $area_ok = $area_ok && ($offer['area'] <= $settings['max_area']);
                        }
                        
                        return $price_ok && $area_ok;
                    });
                    
                    $all_cian_offers = array_merge($all_cian_offers, $filtered_offers);
                    $console_output[] = "CIAN: Found " . count($result['offers']) . " offers on page {$page} (" . count($filtered_offers) . " after filtering)";
                } else {
                    $console_output[] = "CIAN: No offers found on page {$page}";
                }
                
                sleep(1);
            }
            $console_output[] = "CIAN TOTAL: " . count($all_cian_offers) . " offers";
        }
        
        // Парсинг Yandex (только если выбран)
        if ($settings['parse_yandex']) {
            $console_output[] = "=== ПАРСИНГ YANDEX ===";
            $yandex_settings = [
                'region' => 'moskva',
                'operation' => $settings['deal_type'] == 'sale' ? self::OPERATION_BUY : self::OPERATION_RENT,
                'category' => $settings['commercial'] ? self::CATEGORY_COMMERCIAL : self::CATEGORY_APARTMENT,
                'commercial_type' => $settings['commercial_type'] != 'all' ? $settings['commercial_type'] : null,
                'price_min' => $settings['min_price'] > 0 ? $settings['min_price'] : null,
                'price_max' => $settings['max_price'] > 0 ? $settings['max_price'] : null,
                'area_min' => $settings['min_area'] > 0 ? $settings['min_area'] : null,
                'area_max' => $settings['max_area'] > 0 ? $settings['max_area'] : null,
                'page' => $settings['start_page']
            ];
            
            $console_output[] = "Parsing Yandex Realty...";
            $result = $this->parseYandexPage($yandex_settings);
            
            if ($result['success'] && isset($result['data']['offers'])) {
                $all_yandex_offers = $result['data']['offers'];
                $console_output[] = "Yandex: Found " . count($all_yandex_offers) . " offers";
            } else {
                $console_output[] = "Yandex: No offers found - " . ($result['error'] ?? 'Unknown error');
            }
            $console_output[] = "YANDEX TOTAL: " . count($all_yandex_offers) . " offers";
        }
        
        // Создаем XLSX файл
        $xlsx_result = $this->createXLSX($all_cian_offers, $all_yandex_offers);
        
        return [
            "status" => "success",
            "total_cian_offers" => count($all_cian_offers),
            "total_yandex_offers" => count($all_yandex_offers),
            "unique_cian" => $xlsx_result['unique_cian'],
            "unique_yandex" => $xlsx_result['unique_yandex'],
            "console_output" => $console_output,
            "search_settings" => $settings,
            "xlsx_file" => $xlsx_result['filename'],
            "cian_offers" => $all_cian_offers,
            "yandex_offers" => $all_yandex_offers
        ];
    }
}

// Обработка скачивания XLSX
if (isset($_GET['download_xlsx']) && !empty($_GET['file'])) {
    $filename = basename($_GET['file']);
    $filepath = __DIR__ . '/' . $filename;
    
    if (file_exists($filepath)) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit;
    }
}

// Обработка AJAX запроса
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json; charset=utf-8');
    
    $settings = [
        "start_page" => intval($_POST['start_page'] ?? 1),
        "end_page" => intval($_POST['end_page'] ?? 2),
        "region" => intval($_POST['region'] ?? 1),
        "deal_type" => $_POST['deal_type'] ?? 'sale',
        "offer_type" => $_POST['offer_type'] ?? 'flat',
        "room1" => isset($_POST['room1']) ? 1 : 0,
        "room2" => isset($_POST['room2']) ? 1 : 0,
        "room3" => isset($_POST['room3']) ? 1 : 0,
        "commercial" => isset($_POST['commercial']) ? 1 : 0,
        "commercial_type" => $_POST['commercial_type'] ?? 'all',
        "min_price" => intval($_POST['min_price'] ?? 0),
        "max_price" => intval($_POST['max_price'] ?? 0),
        "min_area" => intval($_POST['min_area'] ?? 0),
        "max_area" => intval($_POST['max_area'] ?? 0),
        "parse_cian" => isset($_POST['parse_cian']) ? 1 : 1,
        "parse_yandex" => isset($_POST['parse_yandex']) ? 1 : 1
    ];
    
    $parser = new UnifiedRealtyParser();
    $result = $parser->parseMultipleSources($settings);
    
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Парсер - CIAN/Yandex</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background: #f5f5f5; }
        .container { max-width: 1000px; margin: 0 auto; background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .form-group { margin-bottom: 15px; }
        label { display: block; margin-bottom: 5px; font-weight: bold; }
        input, select { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; }
        .checkbox-group { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
        .checkbox-group input { width: auto; }
        .filter-group { display: flex; gap: 15px; margin-bottom: 15px; }
        .filter-item { flex: 1; }
        button { background: #007bff; color: white; padding: 12px 30px; border: none; border-radius: 5px; cursor: pointer; font-size: 16px; margin-right: 10px; margin-bottom: 10px; }
        button:hover { background: #0056b3; }
        .btn-success { background: #28a745; }
        .btn-success:hover { background: #218838; }
        .btn-warning { background: #ffc107; color: #212529; }
        .btn-warning:hover { background: #e0a800; }
        .results { margin-top: 30px; }
        pre { background: #2d2d2d; color: #f8f8f2; padding: 15px; border-radius: 5px; overflow-x: auto; white-space: pre-wrap; }
        .loading { color: #007bff; font-weight: bold; }
        .error { color: #dc3545; font-weight: bold; }
        .success { color: #28a745; font-weight: bold; }
        .commercial-filters { background: #f8f9fa; padding: 15px; border-radius: 5px; margin-bottom: 15px; border-left: 4px solid #007bff; }
        .stats { background: #e9ecef; padding: 10px; border-radius: 5px; margin-bottom: 15px; }
        .info-box { background: #d1ecf1; border: 1px solid #bee5eb; color: #0c5460; padding: 10px; border-radius: 5px; margin-bottom: 15px; }
        .source-selector { display: flex; gap: 20px; margin-bottom: 20px; }
        .source-option { flex: 1; padding: 15px; border: 2px solid #e9ecef; border-radius: 8px; cursor: pointer; }
        .source-option.active { border-color: #007bff; background: #f8f9ff; }
        .source-option h3 { margin: 0 0 10px 0; }
    </style>
</head>
<body>
    <div class="container">
        <h1>Парсер - CIAN/Yandex</h1>
        
        <div class="source-selector">
            <div class="source-option active" onclick="toggleSource('all')">
                <h3>Все источники</h3>
                <p>CIAN + Yandex</p>
            </div>
            <div class="source-option" onclick="toggleSource('cian')">
                <h3>Только CIAN</h3>
                <p>Крупнейшая база недвижимости</p>
            </div>
            <div class="source-option" onclick="toggleSource('yandex')">
                <h3>Только Yandex</h3>
                <p>Яндекс.Недвижимость</p>
            </div>
        </div>
        
        <form method="POST" id="parserForm">
            <input type="hidden" name="parse_cian" id="parse_cian" value="1">
            <input type="hidden" name="parse_yandex" id="parse_yandex" value="1">
            
            <div class="filter-group">
                <div class="form-group filter-item">
                    <label>Стартовая страница:</label>
                    <input type="number" name="start_page" value="1" min="1" max="10">
                </div>
                <div class="form-group filter-item">
                    <label>Конечная страница:</label>
                    <input type="number" name="end_page" value="2" min="1" max="10">
                </div>
            </div>
            
            <div class="filter-group">
                <div class="form-group filter-item">
                    <label>Тип сделки:</label>
                    <select name="deal_type">
                        <option value="sale">Продажа</option>
                        <option value="rent">Аренда</option>
                    </select>
                </div>
                <div class="form-group filter-item">
                    <label>Регион:</label>
                    <select name="region">
                        <option value="1">Москва</option>
                        <option value="2">Санкт-Петербург</option>
                        <option value="4597">Новосибирск</option>
                        <option value="3">Екатеринбург</option>
                    </select>
                </div>
            </div>
            
            <div class="checkbox-group">
                <input type="checkbox" name="commercial" id="commercial">
                <label for="commercial">Коммерческая недвижимость</label>
            </div>
            
            <div class="commercial-filters" id="commercialFilters" style="display: none;">
                <div class="form-group">
                    <label>Тип коммерческой недвижимости:</label>
                    <select name="commercial_type">
                        <option value="all">Все типы</option>
                        <option value="office">Офисы</option>
                        <option value="retail">Торговая</option>
                        <option value="warehouse">Склады</option>
                        <option value="industrial">Производственная</option>
                    </select>
                </div>
            </div>
            
            <div id="residentialFilters">
                <div class="form-group">
                    <label>Тип жилой недвижимости:</label>
                    <select name="offer_type">
                        <option value="flat">Квартира</option>
                        <option value="room">Комната</option>
                        <option value="house">Дом</option>
                    </select>
                </div>
                <div class="checkbox-group">
                    <input type="checkbox" name="room1" id="room1" checked>
                    <label for="room1">1-комнатные</label>
                </div>
                <div class="checkbox-group">
                    <input type="checkbox" name="room2" id="room2" checked>
                    <label for="room2">2-комнатные</label>
                </div>
                 <div class="checkbox-group">
                    <input type="checkbox" name="room3" id="room3">
                    <label for="room3">3-комнатные</label>
                </div>
            </div>
            
            <div class="filter-group">
                <div class="form-group filter-item">
                    <label>Минимальная цена (₽):</label>
                    <input type="number" name="min_price" value="0" min="0">
                </div>
                <div class="form-group filter-item">
                    <label>Максимальная цена (₽):</label>
                    <input type="number" name="max_price" value="0" min="0">
                </div>
            </div>
            
            <div class="filter-group">
                <div class="form-group filter-item">
                    <label>Минимальный метраж (м²):</label>
                    <input type="number" name="min_area" value="0" min="0" step="0.1">
                </div>
                <div class="form-group filter-item">
                    <label>Максимальный метраж (м²):</label>
                    <input type="number" name="max_area" value="0" min="0" step="0.1">
                </div>
            </div>
            
            <button type="submit">Начать парсинг</button>
            <button type="button" id="downloadBtn" class="btn-success" style="display: none;">Скачать XLSX</button>
        </form>
        
        <div class="results" id="results" style="display: none;">
            <h3>Результаты парсинга:</h3>
            <div class="stats" id="statsInfo"></div>
            <pre id="jsonOutput"></pre>
        </div>
    </div>

    <script>
        function toggleSource(source) {
            const options = document.querySelectorAll('.source-option');
            options.forEach(opt => opt.classList.remove('active'));
            
            event.currentTarget.classList.add('active');
            
            document.getElementById('parse_cian').value = (source === 'all' || source === 'cian') ? '1' : '0';
            document.getElementById('parse_yandex').value = (source === 'all' || source === 'yandex') ? '1' : '0';
        }

        // Переключение между коммерческой и жилой недвижимостью
        document.getElementById('commercial').addEventListener('change', function() {
            const commercialFilters = document.getElementById('commercialFilters');
            const residentialFilters = document.getElementById('residentialFilters');
            
            if (this.checked) {
                commercialFilters.style.display = 'block';
                residentialFilters.style.display = 'none';
            } else {
                commercialFilters.style.display = 'none';
                residentialFilters.style.display = 'block';
            }
        });

        document.getElementById('parserForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const resultsDiv = document.getElementById('results');
            const output = document.getElementById('jsonOutput');
            const downloadBtn = document.getElementById('downloadBtn');
            const statsInfo = document.getElementById('statsInfo');
            
            resultsDiv.style.display = 'block';
            output.textContent = 'Загрузка...';
            output.className = 'loading';
            downloadBtn.style.display = 'none';
            statsInfo.innerHTML = '';
            
            const formData = new FormData(this);
            
            fetch('', {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                output.textContent = JSON.stringify(data, null, 2);
                output.className = '';
                
                // Показываем статистику
                if (data.total_cian_offers !== undefined && data.total_yandex_offers !== undefined) {
                    let statsHTML = `<strong>Статистика:</strong><br>`;
                    
                    if (data.total_cian_offers > 0) {
                        statsHTML += `CIAN: ${data.total_cian_offers} объявлений<br>`;
                    }
                    if (data.total_yandex_offers > 0) {
                        statsHTML += `Yandex: ${data.total_yandex_offers} объявлений<br>`;
                    }
                    
                    statsHTML += `Всего: ${data.total_cian_offers + data.total_yandex_offers} объявлений<br>`;
                    statsHTML += `⚠️ В Excel: изображения загружаются через формулу =IMAGE(url)`;
                    
                    statsInfo.innerHTML = statsHTML;
                }
                
                // Показываем кнопку скачивания если есть XLSX файл
                if (data.xlsx_file) {
                    downloadBtn.style.display = 'inline-block';
                    downloadBtn.onclick = function() {
                        window.location.href = '?download_xlsx=1&file=' + encodeURIComponent(data.xlsx_file);
                    };
                }
            })
            .catch(error => {
                output.textContent = 'Ошибка: ' + error.message;
                output.className = 'error';
                console.error('Error:', error);
            });
        });
    </script>
</body>
</html>