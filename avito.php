<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Парсер Авито</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: Arial, sans-serif;
            background-color: #f5f5f5;
            padding: 20px;
        }
        
        .container {
            max-width: 1200px;
            margin: 0 auto;
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            padding: 20px;
        }
        
        .notification {
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 15px 20px;
            border-radius: 5px;
            color: white;
            font-weight: bold;
            z-index: 1000;
            opacity: 0;
            transform: translateX(100%);
            transition: all 0.3s ease;
            max-width: 400px;
        }
        
        .notification.show {
            opacity: 1;
            transform: translateX(0);
        }
        
        .notification.success {
            background: #28a745;
        }
        
        .notification.error {
            background: #dc3545;
        }
        
        .notification.warning {
            background: #ffc107;
            color: #212529;
        }
        
        .header {
            text-align: center;
            margin-bottom: 30px;
            padding-bottom: 20px;
            border-bottom: 2px solid #007bff;
        }
        
        .controls {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 8px;
        }
        
        .form-group {
            display: flex;
            flex-direction: column;
        }
        
        label {
            margin-bottom: 5px;
            font-weight: bold;
            color: #333;
        }
        
        input, select, button {
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 5px;
            font-size: 14px;
        }
        
        button {
            background: #007bff;
            color: white;
            border: none;
            cursor: pointer;
            transition: background 0.3s;
        }
        
        button:hover {
            background: #0056b3;
        }
        
        button:disabled {
            background: #6c757d;
            cursor: not-allowed;
        }
        
        .filters {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
            padding: 15px;
            background: #e9ecef;
            border-radius: 8px;
        }
        
        .stats {
            margin-bottom: 20px;
            padding: 10px;
            background: #d4edda;
            border-radius: 5px;
            text-align: center;
        }
        
        .items-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }
        
        .item-card {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 15px;
            background: white;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .item-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .item-title {
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 10px;
            color: #007bff;
        }
        
        .item-price {
            font-size: 18px;
            font-weight: bold;
            color: #28a745;
            margin-bottom: 8px;
        }
        
        .item-address, .item-date {
            font-size: 12px;
            color: #666;
            margin-bottom: 5px;
        }
        
        .item-description {
            font-size: 14px;
            color: #333;
            margin-bottom: 10px;
            line-height: 1.4;
            max-height: 60px;
            overflow: hidden;
        }
        
        .item-link {
            display: inline-block;
            padding: 5px 10px;
            background: #007bff;
            color: white;
            text-decoration: none;
            border-radius: 3px;
            font-size: 12px;
        }
        
        .loading {
            text-align: center;
            padding: 20px;
            display: none;
        }
        
        .json-output {
            background: #f8f9fa;
            border: 1px solid #ddd;
            border-radius: 5px;
            padding: 15px;
            margin-top: 20px;
            display: none;
        }
        
        pre {
            white-space: pre-wrap;
            word-wrap: break-word;
            max-height: 400px;
            overflow-y: auto;
        }
    </style>
</head>
<body>
    <!-- Уведомления -->
    <div id="notification" class="notification"></div>

    <div class="container">
        <div class="header">
            <h1>🔍 Парсер Авито</h1>
            <p>Парсинг объявлений с фильтрацией в реальном времени</p>
        </div>
        
        <div class="controls">
            <div class="form-group">
                <label for="city">Город:</label>
                <input type="text" id="city" value="tula" placeholder="Например: tula">
            </div>
            
            <div class="form-group">
                <label for="category">Категория:</label>
                <input type="text" id="category" value="kvartiry" placeholder="Например: kvartiry">
            </div>
            
            <div class="form-group">
                <label for="pages">Страниц:</label>
                <input type="number" id="pages" value="1" min="1" max="2">
            </div>
            
            <div class="form-group">
                <label>&nbsp;</label>
                <button onclick="parseAvito()" id="parseBtn">🔄 Начать парсинг</button>
            </div>
        </div>
        
        <div class="filters">
            <div class="form-group">
                <label for="searchText">Поиск по тексту:</label>
                <input type="text" id="searchText" placeholder="Введите текст..." oninput="applyFilters()">
            </div>
            
            <div class="form-group">
                <label for="priceMin">Цена от:</label>
                <input type="number" id="priceMin" placeholder="0" oninput="applyFilters()">
            </div>
            
            <div class="form-group">
                <label for="priceMax">Цена до:</label>
                <input type="number" id="priceMax" placeholder="Максимум" oninput="applyFilters()">
            </div>
            
            <div class="form-group">
                <label>&nbsp;</label>
                <button onclick="showJSON()" id="jsonBtn">📋 Показать JSON</button>
            </div>
        </div>
        
        <div class="loading" id="loading">
            <p>⏳ Парсим данные с Авито... Это может занять несколько секунд</p>
        </div>
        
        <div class="stats" id="stats"></div>
        
        <div class="items-grid" id="itemsContainer">
            <p style="text-align: center; grid-column: 1/-1; color: #666;">
                Нажмите "Начать парсинг" для загрузки объявлений
            </p>
        </div>
        
        <div class="json-output" id="jsonOutput">
            <h3>JSON данные:</h3>
            <pre id="jsonContent"></pre>
        </div>
    </div>

    <script>
        let currentItems = [];
        let notificationTimeout = null;

        // Система уведомлений
        function showNotification(message, type = 'success') {
            const notification = document.getElementById('notification');
            notification.textContent = message;
            notification.className = `notification ${type} show`;
            
            // Очищаем предыдущий таймер
            if (notificationTimeout) {
                clearTimeout(notificationTimeout);
            }
            
            // Показываем уведомление на 1 минуту (60000 мс)
            notificationTimeout = setTimeout(() => {
                notification.classList.remove('show');
            }, 60000); // 60 секунд
        }

        function hideNotification() {
            const notification = document.getElementById('notification');
            notification.classList.remove('show');
            if (notificationTimeout) {
                clearTimeout(notificationTimeout);
            }
        }

        async function parseAvito() {
            const city = document.getElementById('city').value.trim() || 'tula';
            const category = document.getElementById('category').value.trim() || 'kvartiry';
            const pages = document.getElementById('pages').value || 1;
            
            if (!city || !category) {
                showNotification('Пожалуйста, заполните город и категорию', 'error');
                return;
            }
            
            document.getElementById('loading').style.display = 'block';
            document.getElementById('parseBtn').disabled = true;
            document.getElementById('itemsContainer').innerHTML = '';
            document.getElementById('stats').innerHTML = '';
            hideNotification();
            
            try {
                showNotification('Начинаем парсинг данных...', 'warning');
                
                const url = `avito.php?action=parse&city=${encodeURIComponent(city)}&category=${encodeURIComponent(category)}&pages=${pages}`;
                
                const response = await fetch(url);
                
                if (!response.ok) {
                    throw new Error(`HTTP ошибка! статус: ${response.status}`);
                }
                
                const text = await response.text();
                let data;
                
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    console.error('JSON parse error:', e, 'Response text:', text);
                    throw new Error('Неверный формат ответа от сервера');
                }
                
                if(data.success) {
                    currentItems = data.data || [];
                    displayItems(currentItems);
                    updateStats(currentItems.length);
                    
                    if (currentItems.length === 0) {
                        showNotification('Не удалось найти объявления. Попробуйте изменить параметры поиска.', 'warning');
                    } else {
                        showNotification(data.message || `Успешно получено ${currentItems.length} объявлений`, 'success');
                    }
                } else {
                    throw new Error(data.error || 'Неизвестная ошибка при парсинге');
                }
            } catch(error) {
                console.error('Error:', error);
                showNotification('Ошибка: ' + error.message, 'error');
            } finally {
                document.getElementById('loading').style.display = 'none';
                document.getElementById('parseBtn').disabled = false;
            }
        }
        
        function displayItems(items) {
            const container = document.getElementById('itemsContainer');
            
            if(!items || items.length === 0) {
                container.innerHTML = '<p style="text-align: center; grid-column: 1/-1; color: #666;">Объявления не найдены</p>';
                return;
            }
            
            container.innerHTML = items.map(item => `
                <div class="item-card">
                    <div class="item-title">${escapeHtml(item.title || 'Без названия')}</div>
                    <div class="item-price">${escapeHtml(item.price || 'Цена не указана')}</div>
                    <div class="item-address">📍 ${escapeHtml(item.address || 'Адрес не указан')}</div>
                    <div class="item-date">📅 ${escapeHtml(item.date || 'Дата не указана')}</div>
                    <div class="item-description">${escapeHtml(item.description || 'Описание отсутствует')}</div>
                    ${item.link ? `<a href="${escapeHtml(item.link)}" target="_blank" class="item-link">Перейти к объявлению</a>` : ''}
                </div>
            `).join('');
        }
        
        async function applyFilters() {
            if(currentItems.length === 0) return;
            
            const searchText = document.getElementById('searchText').value;
            const priceMin = parseInt(document.getElementById('priceMin').value) || 0;
            const priceMax = parseInt(document.getElementById('priceMax').value) || Number.MAX_SAFE_INTEGER;
            
            try {
                const response = await fetch('avito.php?action=filter', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        items: currentItems,
                        searchText: searchText,
                        priceMin: priceMin,
                        priceMax: priceMax
                    })
                });
                
                if (!response.ok) {
                    throw new Error(`HTTP ошибка! статус: ${response.status}`);
                }
                
                const data = await response.json();
                
                if(data.success) {
                    displayItems(data.data);
                    updateStats(data.data.length, currentItems.length);
                    showNotification(data.message || `Отфильтровано ${data.data.length} объявлений`, 'success');
                } else {
                    throw new Error(data.error || 'Ошибка фильтрации');
                }
            } catch(error) {
                console.error('Filter error:', error);
                showNotification('Ошибка фильтрации: ' + error.message, 'error');
            }
        }
        
        function updateStats(filteredCount, totalCount = null) {
            const statsDiv = document.getElementById('stats');
            if(totalCount !== null) {
                statsDiv.innerHTML = `Показано: <strong>${filteredCount}</strong> из <strong>${totalCount}</strong> объявлений`;
            } else {
                statsDiv.innerHTML = `Найдено объявлений: <strong>${filteredCount}</strong>`;
            }
            
            if (filteredCount > 0) {
                statsDiv.style.display = 'block';
            }
        }
        
        function showJSON() {
            if(!currentItems || currentItems.length === 0) {
                showNotification('Нет данных для отображения', 'error');
                return;
            }
            
            const jsonOutput = document.getElementById('jsonOutput');
            const jsonContent = document.getElementById('jsonContent');
            
            jsonContent.textContent = JSON.stringify(currentItems, null, 2);
            jsonOutput.style.display = 'block';
            showNotification('JSON данные отображены ниже', 'success');
        }
        
        function escapeHtml(unsafe) {
            if(unsafe === null || unsafe === undefined) return '';
            if(typeof unsafe !== 'string') return String(unsafe);
            return unsafe
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }
        
        // Закрытие уведомления по клику
        document.getElementById('notification').addEventListener('click', hideNotification);
        
        // Enter для быстрого поиска
        document.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                parseAvito();
            }
        });
    </script>
</body>
</html>