<?php
class CianParser {
    private $base_url = "https://www.cian.ru/cat.php";
    private $user_agent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36";
    private $xlsx_filename = "";
    
    public function __construct() {
        $this->xlsx_filename = "cian_parser_" . date('Y-m-d_H-i-s') . ".xlsx";
    }
    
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
        
        if ($http_code == 200) {
            return $result;
        }
        
        return false;
    }
    
    private function parseOfferCard($html) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        
        $offer = [
            "title" => "",
            "subtitle" => "",
            "price" => "",
            "price_value" => 0,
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
            "unique_id" => ""
        ];
        
        // Заголовок - более универсальный поиск
        $titleNodes = $xpath->query('//span[@data-mark="OfferTitle"] | //h1 | //h2 | //div[contains(@class, "title")]//a');
        if ($titleNodes->length > 0) {
            $offer["title"] = trim($titleNodes->item(0)->textContent);
        }
        
        // Подзаголовок
        $subtitleNodes = $xpath->query('//span[@data-mark="OfferSubtitle"] | //div[contains(@class, "subtitle")]');
        if ($subtitleNodes->length > 0) {
            $offer["subtitle"] = trim($subtitleNodes->item(0)->textContent);
            
            // Парсим площадь для коммерческой недвижимости
            if (preg_match('/([\d,]+)\s*м²/ui', $offer["subtitle"], $matches)) {
                $offer["area"] = (float)str_replace(',', '.', $matches[1]);
            }
            
            // Определяем тип коммерческой недвижимости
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
                $offer["commercial_type"] = "commercial";
            }
        }
        
        // Цена
        $priceNodes = $xpath->query('//span[@data-mark="MainPrice"] | //div[contains(@class, "price")] | //span[contains(@class, "price")]');
        if ($priceNodes->length > 0) {
            $offer["price"] = trim($priceNodes->item(0)->textContent);
            // Извлекаем числовое значение цены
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
                    // Создаем уникальный ID из URL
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
                // Улучшаем качество изображений для бота
                $src = str_replace(['_64x48', '_128x96', '_256x192'], '_640x480', $src);
                $images[] = $src;
            }
        }
        $offer["images"] = array_slice(array_unique($images), 0, 10); // До 10 фото
        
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
    
    private function removeDuplicateOffers($offers) {
        $unique_offers = [];
        $seen_ids = [];
        
        foreach ($offers as $offer) {
            if (!empty($offer['unique_id']) && !in_array($offer['unique_id'], $seen_ids)) {
                $seen_ids[] = $offer['unique_id'];
                $unique_offers[] = $offer;
            }
        }
        
        return $unique_offers;
    }
    
    private function generateImageFormula($image_urls) {
        if (empty($image_urls)) {
            return "Нет фото";
        }
        
        // Берем первую картинку для отображения
        $first_image = $image_urls[0];
        
        // Создаем формулу Excel =IMAGE(url)
        return '=IMAGE("' . $first_image . '")';
    }
    
    public function createXLSX($offers) {
        $filename = $this->xlsx_filename;
        $filepath = __DIR__ . '/' . $filename;
        
        // Удаляем дубликаты перед созданием файла
        $unique_offers = $this->removeDuplicateOffers($offers);
        
        // Создаем простой XLSX файл
        $xlsx_data = $this->generateXLSXContent($unique_offers);
        file_put_contents($filepath, $xlsx_data);
        
        return [
            'filename' => $filename,
            'total_offers' => count($offers),
            'unique_offers' => count($unique_offers),
            'duplicates_removed' => count($offers) - count($unique_offers)
        ];
    }
    
    private function generateXLSXContent($offers) {
        // Простая реализация XLSX без библиотек
        $zip = new ZipArchive();
        $temp_file = tempnam(sys_get_temp_dir(), 'xlsx');
        
        if ($zip->open($temp_file, ZipArchive::CREATE) === TRUE) {
            // Добавляем необходимые файлы для XLSX
            $this->addXLSXStructure($zip, $offers);
            $zip->close();
            
            $content = file_get_contents($temp_file);
            unlink($temp_file);
            return $content;
        }
        
        return false;
    }
    
    private function addXLSXStructure($zip, $offers) {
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
<sheet name="Sheet1" sheetId="1" r:id="rId1"/>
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
        $shared_strings = $this->generateSharedStrings($offers);
        $zip->addFromString('xl/sharedStrings.xml', $shared_strings);
        
        // xl/worksheets/sheet1.xml
        $worksheet = $this->generateWorksheet($offers);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    }
    
    private function generateSharedStrings($offers) {
        $strings = [];
        $headers = ['Фото', 'Название', 'Стоимость', 'Цена за м²', 'Контакты', 'Описание', 'Ссылка', 'Метраж (м²)', 'Тип', 'Метро', 'Время до метро', 'Локация', 'Лейблы'];
        
        foreach ($headers as $header) {
            $strings[] = $header;
        }
        
        foreach ($offers as $offer) {
            // Генерируем формулу IMAGE для первого изображения
            $image_formula = $this->generateImageFormula($offer['images']);
            $strings[] = $image_formula;
            $strings[] = $offer['title'];
            $strings[] = $offer['price'];
            $strings[] = $offer['price_per_meter'];
            $strings[] = $offer['contacts'] ?? '';
            $strings[] = $offer['description'];
            $strings[] = $offer['url'];
            $strings[] = $offer['area'] ?? '';
            $strings[] = $offer['commercial_type'] ?: 'residential';
            $strings[] = isset($offer['metro']['station']) ? $offer['metro']['station'] : '';
            $strings[] = isset($offer['metro']['remoteness']) ? $offer['metro']['remoteness'] : '';
            $strings[] = implode(", ", $offer['location']);
            $strings[] = implode(", ", $offer['labels']);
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
    
    private function generateWorksheet($offers) {
        $rows = '';
        $string_index = 0;
        
        // Заголовки
        $row = '<row r="1">';
        for ($i = 0; $i < 13; $i++) {
            $row .= '<c r="' . chr(65 + $i) . '1" t="s"><v>' . $string_index . '</v></c>';
            $string_index++;
        }
        $row .= '</row>';
        $rows .= $row;
        
        // Данные
        $row_num = 2;
        foreach ($offers as $offer) {
            $row = '<row r="' . $row_num . '">';
            
            // Генерируем формулу IMAGE для первого изображения
            $image_formula = $this->generateImageFormula($offer['images']);
            $location = implode(", ", $offer['location']);
            $labels = implode(", ", $offer['labels']);
            $metro_station = isset($offer['metro']['station']) ? $offer['metro']['station'] : '';
            $metro_remoteness = isset($offer['metro']['remoteness']) ? $offer['metro']['remoteness'] : '';
            
            $values = [
                $image_formula,
                $offer['title'],
                $offer['price'],
                $offer['price_per_meter'],
                $offer['contacts'] ?? '',
                $offer['description'],
                $offer['url'],
                $offer['area'] ?? '',
                $offer['commercial_type'] ?: 'residential',
                $metro_station,
                $metro_remoteness,
                $location,
                $labels
            ];
            
            for ($i = 0; $i < 13; $i++) {
                $row .= '<c r="' . chr(65 + $i) . $row_num . '" t="s"><v>' . $string_index . '</v></c>';
                $string_index++;
            }
            
            $row .= '</row>';
            $rows .= $row;
            $row_num++;
        }
        
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
<sheetData>
' . $rows . '
</sheetData>
</worksheet>';
    }
    
    public function parsePage($url) {
        $html = $this->makeRequest($url);
        if (!$html) {
            return ["error" => "Failed to fetch page"];
        }
        
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        
        // Ищем все карточки объявлений - обновленные селекторы
        $offerCards = $xpath->query('//article[contains(@class, "container")] | //div[contains(@data-name, "Offer")] | //div[contains(@class, "offer-container")] | //div[contains(@class, "card")]');
        
        $offers = [];
        
        foreach ($offerCards as $card) {
            $cardHtml = $dom->saveHTML($card);
            $offer = $this->parseOfferCard($cardHtml);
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
    
    public function parseMultiplePages($settings = []) {
        $default_settings = [
            "start_page" => 1,
            "end_page" => 2,
            "region" => 1,
            "deal_type" => "sale",
            "offer_type" => "flat",
            "room1" => 1,
            "room2" => 1,
            "room3" => 1,
            "commercial" => 0,
            "commercial_type" => "all",
            "min_price" => 0,
            "max_price" => 0,
            "min_area" => 0,
            "max_area" => 0
        ];
        
        $settings = array_merge($default_settings, $settings);
        
        $all_offers = [];
        $console_output = [];
        
        for ($page = $settings['start_page']; $page <= $settings['end_page']; $page++) {
            $url = $this->buildUrl($page, $settings);
            $console_output[] = "Parsing page {$page}: " . $url;
            
            $result = $this->parsePage($url);
            
            if (isset($result['offers'])) {
                // Фильтрация по цене и метражу
                $filtered_offers = array_filter($result['offers'], function($offer) use ($settings) {
                    $price_ok = true;
                    $area_ok = true;
                    
                    // Фильтр по цене
                    if ($settings['min_price'] > 0 && isset($offer['price_value'])) {
                        $price_ok = $offer['price_value'] >= $settings['min_price'];
                    }
                    if ($settings['max_price'] > 0 && isset($offer['price_value'])) {
                        $price_ok = $price_ok && ($offer['price_value'] <= $settings['max_price']);
                    }
                    
                    // Фильтр по метражу
                    if ($settings['min_area'] > 0 && isset($offer['area'])) {
                        $area_ok = $offer['area'] >= $settings['min_area'];
                    }
                    if ($settings['max_area'] > 0 && isset($offer['area'])) {
                        $area_ok = $area_ok && ($offer['area'] <= $settings['max_area']);
                    }
                    
                    return $price_ok && $area_ok;
                });
                
                $all_offers = array_merge($all_offers, $filtered_offers);
                $console_output[] = "Found " . count($result['offers']) . " offers on page {$page} (" . count($filtered_offers) . " after filtering)";
            } else {
                $console_output[] = "No offers found on page {$page}";
            }
            
            // Задержка между запросами
            sleep(rand(1, 3));
        }
        
        // Создаем XLSX файл с удалением дубликатов
        $xlsx_result = $this->createXLSX($all_offers);
        
        return [
            "status" => "success",
            "total_offers" => count($all_offers),
            "unique_offers" => $xlsx_result['unique_offers'],
            "duplicates_removed" => $xlsx_result['duplicates_removed'],
            "console_output" => $console_output,
            "search_settings" => $settings,
            "xlsx_file" => $xlsx_result['filename'],
            "offers" => $all_offers
        ];
    }
    
    private function buildUrl($page, $settings) {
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
            // Параметры для жилой недвижимости
            if ($settings['offer_type'] == 'flat' || $settings['offer_type'] == 'room') {
                if ($settings['room1']) $params['room1'] = 1;
                if ($settings['room2']) $params['room2'] = 1;
                if ($settings['room3']) $params['room3'] = 1;
            }
        }
        
        // Фильтры по цене
        if ($settings['min_price'] > 0) {
            $params['minprice'] = $settings['min_price'];
        }
        if ($settings['max_price'] > 0) {
            $params['maxprice'] = $settings['max_price'];
        }
        
        // Фильтры по площади
        if ($settings['min_area'] > 0) {
            $params['mintarea'] = $settings['min_area'];
        }
        if ($settings['max_area'] > 0) {
            $params['maxtarea'] = $settings['max_area'];
        }
        
        return $this->base_url . '?' . http_build_query($params);
    }
    
    // НОВЫЕ МЕТОДЫ ДЛЯ РАБОТЫ С БОТОМ
    
    /**
     * Упрощенный парсинг для быстрого поиска
     */
    public function quickSearch($query, $city = 'Москва') {
        // Преобразуем текстовый запрос в параметры
        $settings = $this->parseSearchQuery($query, $city);
        $settings['start_page'] = 1;
        $settings['end_page'] = 1;
        
        return $this->parseMultiplePages($settings);
    }
    
    /**
     * Парсинг текстового запроса в параметры ЦИАН
     */
    private function parseSearchQuery($query, $city) {
        $query_lower = mb_strtolower($query);
        $settings = [
            'region' => 1, // По умолчанию Москва
            'deal_type' => 'sale',
            'offer_type' => 'flat',
            'room1' => 0,
            'room2' => 0,
            'room3' => 0,
            'commercial' => 0,
            'min_price' => 0,
            'max_price' => 0,
            'min_area' => 0,
            'max_area' => 0
        ];
        
        // Определяем город
        $city_mapping = [
            'москва' => 1,
            'санкт-петербург' => 2,
            'спб' => 2,
            'новосибирск' => 4597,
            'екатеринбург' => 3,
            'казань' => 6,
            'нижний новгород' => 47,
            'красноярск' => 62,
            'челябинск' => 104,
            'самара' => 78,
            'омск' => 66,
            'ростов' => 93,
            'уфа' => 172,
            'краснодар' => 95,
            'пермь' => 76
        ];
        
        foreach ($city_mapping as $city_name => $region_id) {
            if (strpos($query_lower, $city_name) !== false) {
                $settings['region'] = $region_id;
                break;
            }
        }
        
        // Определяем тип сделки
        if (strpos($query_lower, 'аренда') !== false || strpos($query_lower, 'снять') !== false) {
            $settings['deal_type'] = 'rent';
        }
        
        // Определяем тип недвижимости
        if (strpos($query_lower, 'комната') !== false) {
            $settings['offer_type'] = 'room';
        } elseif (strpos($query_lower, 'дом') !== false || strpos($query_lower, 'коттедж') !== false) {
            $settings['offer_type'] = 'house';
        } elseif (strpos($query_lower, 'офис') !== false || 
                 strpos($query_lower, 'коммерч') !== false || 
                 strpos($query_lower, 'торг') !== false ||
                 strpos($query_lower, 'склад') !== false) {
            $settings['commercial'] = 1;
            $settings['offer_type'] = 'commercial';
        }
        
        // Определяем количество комнат
        if (strpos($query_lower, 'студия') !== false || strpos($query_lower, '1-комнат') !== false) {
            $settings['room1'] = 1;
        } elseif (strpos($query_lower, '2-комнат') !== false || strpos($query_lower, 'двухкомнат') !== false) {
            $settings['room2'] = 1;
        } elseif (strpos($query_lower, '3-комнат') !== false || strpos($query_lower, 'трехкомнат') !== false) {
            $settings['room3'] = 1;
        }
        
        // Парсим цену
        if (preg_match('/(?:до|по)\s*(\d+)\s*(?:тыс|т\.р|р|руб)/u', $query_lower, $matches)) {
            $price = (int)$matches[1];
            if (strpos($query_lower, 'тыс') !== false || strpos($query_lower, 'т.р') !== false) {
                $price *= 1000;
            }
            $settings['max_price'] = $price;
        }
        
        // Парсим площадь
        if (preg_match('/(\d+)\s*м²/u', $query_lower, $matches)) {
            $settings['min_area'] = (int)$matches[1];
        }
        
        return $settings;
    }
    
    /**
     * Получение детальной информации по объявлению
     */
    public function getOfferDetails($url) {
        $html = $this->makeRequest($url);
        if (!$html) {
            return ["error" => "Failed to fetch offer details"];
        }
        
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xpath = new DOMXPath($dom);
        
        $details = [];
        
        // Детальная информация
        $detailNodes = $xpath->query('//div[contains(@class, "description")]//p | //div[contains(@class, "info")]');
        foreach ($detailNodes as $node) {
            $text = trim($node->textContent);
            if ($text && strlen($text) > 10) {
                $details[] = $text;
            }
        }
        
        // Характеристики
        $featureNodes = $xpath->query('//div[contains(@class, "feature")] | //div[contains(@class, "spec")]');
        foreach ($featureNodes as $node) {
            $text = trim($node->textContent);
            if ($text) {
                $details[] = $text;
            }
        }
        
        return [
            "details" => $details,
            "full_description" => implode("\n\n", $details)
        ];
    }
    
    /**
     * Проверка доступности объявления
     */
    public function checkOfferAvailability($url) {
        $html = $this->makeRequest($url);
        if (!$html) {
            return false;
        }
        
        // Проверяем наличие сообщения о снятии с публикации
        if (strpos($html, 'снят') !== false || strpos($html, 'недоступн') !== false) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Получение региона по названию города
     */
    public function getRegionId($city_name) {
        $city_mapping = [
            'москва' => 1,
            'санкт-петербург' => 2,
            'спб' => 2,
            'новосибирск' => 4597,
            'екатеринбург' => 3,
            'нижний новгород' => 47,
            'казань' => 6,
            'челябинск' => 104,
            'омск' => 66,
            'самара' => 78,
            'ростов-на-дону' => 93,
            'уфа' => 172,
            'красноярск' => 62,
            'пермь' => 76,
            'воронеж' => 56,
            'волгоград' => 38
        ];
        
        $city_lower = mb_strtolower(trim($city_name));
        return $city_mapping[$city_lower] ?? 1; // По умолчанию Москва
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
        "max_area" => intval($_POST['max_area'] ?? 0)
    ];
    
    $parser = new CianParser();
    $result = $parser->parseMultiplePages($settings);
    
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// Обработка тестового запроса
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['test'])) {
    header('Content-Type: application/json; charset=utf-8');
    
    $parser = new CianParser();
    $test_url = "https://www.cian.ru/cat.php?engine_version=2&p=1&region=1&deal_type=sale&offer_type=flat&room1=1&room2=1";
    $result = $parser->parsePage($test_url);
    
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
?>