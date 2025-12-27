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
        
        // Заголовок - более универсальный поиск
        $titleNodes = $xpath->query('//span[@data-mark="OfferTitle"] | //h2 | //div[contains(@class, "title")]//a');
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
            
            sleep(1);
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
            }
        }
        
        // Фильтры по цене
        if ($settings['min_price'] > 0) {
            $params['minprice'] = $settings['min_price'];
        }
        if ($settings['max_price'] > 0) {
            $params['maxprice'] = $settings['max_price'];
        }
        
        return $this->base_url . '?' . http_build_query($params);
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

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CIAN Parser</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background: #f5f5f5; }
        .container { max-width: 900px; margin: 0 auto; background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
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
        .results { margin-top: 30px; }
        pre { background: #2d2d2d; color: #f8f8f2; padding: 15px; border-radius: 5px; overflow-x: auto; white-space: pre-wrap; }
        .loading { color: #007bff; font-weight: bold; }
        .error { color: #dc3545; font-weight: bold; }
        .success { color: #28a745; font-weight: bold; }
        .commercial-filters { background: #f8f9fa; padding: 15px; border-radius: 5px; margin-bottom: 15px; border-left: 4px solid #007bff; }
        .stats { background: #e9ecef; padding: 10px; border-radius: 5px; margin-bottom: 15px; }
        .info-box { background: #d1ecf1; border: 1px solid #bee5eb; color: #0c5460; padding: 10px; border-radius: 5px; margin-bottom: 15px; }
    </style>
</head>
<body>
    <div class="container">
        <h1>CIAN</h1>
        
        <form method="POST" id="parserForm">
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
                    <input type="checkbox" name="room1" id="room1">
                    <label for="room1">1-комнатные</label>
                </div>
                <div class="checkbox-group">
                    <input type="checkbox" name="room2" id="room2">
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
                if (data.duplicates_removed !== undefined) {
                    statsInfo.innerHTML = `
                        <strong>Статистика:</strong><br>
                        Всего объявлений: ${data.unique_offers}<br>
                        ⚠️ В Excel: изображения загружаются через формулу =IMAGE(url)
                    `;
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

        document.getElementById('testBtn').addEventListener('click', function() {
            const resultsDiv = document.getElementById('results');
            const output = document.getElementById('jsonOutput');
            const downloadBtn = document.getElementById('downloadBtn');
            const statsInfo = document.getElementById('statsInfo');
            
            resultsDiv.style.display = 'block';
            output.textContent = 'Выполнение тестового парсинга...';
            output.className = 'loading';
            downloadBtn.style.display = 'none';
            statsInfo.innerHTML = '';
            
            fetch('?test=1')
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                output.textContent = JSON.stringify(data, null, 2);
                output.className = '';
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