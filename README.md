# joomla_ai_framework
Внешнее имя и публичный репозиторий: **joomla_ai_framework** — https://github.com/FutureLabRussia/joomla_ai_framework
Внутренний ключ и GitLab команды: `ext-lib_ai-framework` — https://gitlab.home/hermes/ext-lib_ai-framework
Тип: ext. Объект: библиотека Joomla «AI-Framework» (LLM для компонентов сайта), element `ai-framework`, namespace `Joomla\AI`.
Source of truth: `/home/hera/project/extension/lib_ai-framework_4.0` (git, `main`).
Создан 09.12.2026, наполнение — задачей проекта.

---

# AI-Framework для Joomla — библиотека `ai-framework` 4.2.1

Проект: **joomla_ai_framework** — https://github.com/FutureLabRussia/joomla_ai_framework
Внутренний репозиторий команды (GitLab): `hermes/ext-lib_ai-framework`; устанавливаемое расширение
Joomla — библиотека `ai-framework` (namespace `Joomla\AI`).

Библиотека даёт компонентам и модулям Joomla один интерфейс к нескольким LLM-провайдерам
(OpenAI, GigaChat через cloud.ru, Anthropic, Ollama, LM Studio) без composer и без SDK каждого
поставщика. Вы пишете `$ai->chat(...)` один раз и меняете провайдера настройкой.

Версия в этом дереве — **4.2.1** (`<version>` в `ai-framework.xml`). Что изменилось относительно
4.1.0 — в разделе [«Что изменилось в 4.2.0»](#что-изменилось-в-420); полная история, включая
изменения 4.1.0 и 4.0.2, — в `CHANGELOG.md` репозитория сборки (в пакет расширения этот файл не
входит: `ai-framework.xml` его не перечисляет).

## Требования

- Joomla 5.x (проверено на Joomla 5.4.12)
- PHP 8.1 или выше — минимальная версия Joomla 5; файлы библиотеки проверены `php -l` на PHP 8.4.28
- API-ключ OpenAI для провайдера `openai`
- API-ключ cloud.ru (`CLOUD_RU_API_KEY`) для провайдера `gigachat`

## Установка

Библиотека ставится как обычное расширение Joomla типа `library` — из архива, без composer.
`composer.json` в дистрибутиве отсутствует, установка через `composer require` к этому пакету
не относится.

1. В административной панели откройте **Система → Установка → Расширения**.
2. На вкладке **«Загрузить файл пакета»** выберите zip-архив сборки 4.2.1 и нажмите **«Загрузить и установить»**.
3. Joomla распакует файлы в `libraries/ai-framework` (имя каталога задаёт `<libraryname>ai-framework</libraryname>`)
   и зарегистрирует неймспейс `Joomla\AI` (в манифесте — `<namespace path="src">Joomla\AI</namespace>`).
4. Проверьте установку: **Система → Управление → Расширения**, найдите `AI-Framework`, тип `Библиотека`;
   версия должна быть `4.2.1`.

Обновление поверх предыдущей сборки идёт тем же способом: `element` (`ai-framework`), `libraryname`
и неймспейс не менялись, поэтому Joomla обновляет существующую запись библиотеки, а не создаёт вторую.

Документация и примеры, которые входят в пакет, лежат в `libraries/ai-framework/docs/`.

Названия пунктов меню — как в Joomla 5. Установка на стенде заказчика в этой задаче не выполнялась:
шаги описаны по манифесту (`<type>library</type>`, `<libraryname>`, `<namespace>`) и по установке
Joomla 5, но не проверялись на живом сайте.

## Инициализация провайдера

Ключ передаётся опцией провайдера — в Joomla это обычное поле настроек компонента или плагина.
Переменные окружения тоже читаются, но для сайта основной канал — опции.

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', [
    'api_key'  => $params->get('openai_api_key'),
    // Необязательные значения по умолчанию:
    // 'model'    => 'gpt-6.2-sol',
    // 'base_url' => 'https://api.openai.com/v1',
    // 'voice'    => 'alloy',
    // 'moderate' => false,
]);
```

`AIFactory::getAI()` принимает `openai`, `anthropic`, `ollama`, `lmstudio`, `gigachat`
(`AIFactory::getAvailableProviders()`). Провайдер `gigachat` с 4.1.0 работает через
OpenAI-совместимый шлюз **cloud.ru Foundation Models** — раздел
[«Провайдер `gigachat`»](#провайдер-gigachat-cloudru).

Порядок выбора модели для любого метода: опция вызова `model` → `setDefaultModel()` → опция
провайдера `model` → модель по умолчанию для этой возможности (таблица ниже).

## Что умеет провайдер `openai`

| Возможность | Метод | Модель по умолчанию | Эндпоинт |
|---|---|---|---|
| Чат | `chat()` | `gpt-6.2-sol` | `POST /chat/completions` |
| Ответы (Responses API) | `respond()` | `gpt-6.2-sol` | `POST /responses` |
| Анализ изображения | `vision()` | `gpt-6.2-sol` | `POST /chat/completions` |
| Генерация изображения | `generateImage()` | `gpt-image-2.5-sunburst` | `POST /images/generations` |
| Редактирование изображения | `editImage()` | `gpt-image-2.5-sunburst` | `POST /images/edits` |
| Вариации изображения | `createImageVariation()` | `gpt-image-2.5-sunburst` | `POST /images/edits` (старый путь `/images/variations` — по флагу `legacy_variations`) |
| Синтез речи | `speech()` | `google/gemini-2.5-flash-tts` | `POST /audio/speech` |
| Транскрибация | `transcribe()` | `gpt-transcribe` | `POST /audio/transcriptions` |
| Перевод аудио | `translate()` | `gpt-transcribe` (шаг 1) + `gpt-6.2-sol` (шаг 2) | `POST /audio/transcriptions` + `POST /chat/completions` |
| Эмбеддинги | `createEmbeddings()` | модель передаётся аргументом | `POST /embeddings` |
| Модерация | `moderate()`, `isContentFlagged()` | `omni-moderation-latest` | `POST /moderations` |
| Список моделей | `getAvailableModels()` и методы-подсказки | — | `GET /models` |

Модель в любом методе — свободная строка. Локального перечня допустимых моделей в библиотеке
больше нет: неизвестное или отключённое имя вернёт ошибку API (`400`/`404`, исключение
`ProviderException` с телом ответа), а не отказ библиотеки.

## Провайдер `gigachat` (cloud.ru)

С 4.1.0 `gigachat` работает через OpenAI-совместимый шлюз **cloud.ru Foundation Models**:
`POST https://foundation-models.api.cloud.ru/v1/chat/completions`. Имя провайдера и имя класса
(`GigaChatProvider`) не изменились, поэтому `AIFactory::getAI('gigachat', …)` работает как раньше.

```php
use Joomla\AI\AIFactory;

$giga = AIFactory::getAI('gigachat', [
    'api_key' => $params->get('cloud_ru_api_key'),   // или переменная окружения CLOUD_RU_API_KEY
    // 'base_url' => 'https://foundation-models.api.cloud.ru/v1',   // значение по умолчанию
    // 'model'    => 'GigaChat/GigaChat-4-708B-A41',                // значение по умолчанию
]);

echo $giga->chat('Кратко объясни, что такое Joomla ACL', [
    'max_completion_tokens' => 512,
    'temperature'           => 0.3,
])->getContent();
```

| Что | Значение 4.2.1 |
|---|---|
| `base_url` по умолчанию | `https://foundation-models.api.cloud.ru/v1` (завершающий `/` срезается) |
| модель по умолчанию | `GigaChat/GigaChat-4-708B-A41` |
| ключ | опция `api_key` → `$_ENV['CLOUD_RU_API_KEY']` → `getenv('CLOUD_RU_API_KEY')` |
| без ключа | `AuthenticationException` (`401`), HTTP-запроса нет |
| эндпоинт | только `POST /chat/completions` |

**Что поддержано:** только чат. В тело запроса уходят `model`, `messages`, `n` (1…128),
`max_completion_tokens` (алиас `max_tokens`), `temperature`. Остальные параметры chat
(`top_p`, `reasoning_effort`, `response_format`, `tools`, `store`, `metadata` и другие) этот
провайдер в 4.2.0 **не пробрасывает**.

**Что не поддержано:** изображения, аудио, эмбеддинги. Методы `generateImage()`, `editImage()`,
`createImageVariation()`, `speech()`, `transcribe()`, `translate()`, `createEmbeddings()` —
заглушки: `ProviderException` с кодом `CAPABILITY_NOT_SUPPORTED` и HTTP-статусом `501`,
запроса к API нет.

```php
use Joomla\AI\Exception\ProviderException;

try {
    $giga->generateImage('Логотип Joomla');
} catch (ProviderException $e) {
    echo $e->getHttpStatusCode();      // 501
    echo $e->getProviderErrorCode();   // CAPABILITY_NOT_SUPPORTED
}
```

**Отличие от нативного OAuth Сбера:** OAuth-поток GigaChat (`ngw.devices.sberbank.ru`, сертификаты
НУЦ) в 4.2.0 не реализован — нет доступа и стенда для проверки. Единственный рабочий путь —
шлюз cloud.ru с ключом в заголовке `Authorization: Bearer`.

**Лимит токенов:** `GigaChat-4-708B-A41` — reasoning-модель, часть бюджета уходит на рассуждение:
при `max_completion_tokens` ≤ 64 ответ может прийти с пустым `content` и `finish_reason = "length"`
(`Response::getStatusCode()` = 206), поэтому для коротких ответов задавайте лимит явно — не меньше
**512** токенов. Замеры, проверка ответа и ограничения `vision()` — в
[`docs/providers/gigachat.md`](docs/providers/gigachat.md).

## Примеры

### Чат

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

$response = $ai->chat('Перечисли три способа ускорить Joomla-сайт', [
    'model'                 => 'gpt-6.2-sol',
    'max_completion_tokens' => 600,
    'reasoning_effort'      => 'medium',
    'verbosity'             => 'low',
]);

echo $response->getContent();
$meta = $response->getMetadata();      // model, usage, finish_reason, id, object, service_tier, choices
```

История диалога передаётся в `messages` — произвольный набор сообщений, текст в первом аргументе
тогда не используется:

```php
$response = $ai->chat('', [
    'messages' => [
        ['role' => 'system',    'content' => 'Ты разработчик Joomla.'],
        ['role' => 'user',      'content' => 'Как создать своё поле формы?'],
        ['role' => 'assistant', 'content' => 'Сначала опишите тип поля...'],
        ['role' => 'user',      'content' => 'А как его зарегистрировать?'],
    ],
]);
```

### Ответ через Responses API (`respond()`)

`respond()` отправляет `POST /responses` — второй, более новый способ получить ответ модели.
`chat()` при этом не меняется, оба метода живут рядом. Метод есть **только** у провайдера
`openai`: у остальных провайдеров его нет, поэтому при настраиваемом провайдере проверяйте
`method_exists($ai->getProvider(), 'respond')`.

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

$response = $ai->respond('Перечисли три способа ускорить Joomla-сайт', [
    'model'             => 'gpt-6.2-sol',
    'instructions'      => 'Ты разработчик Joomla. Отвечай короткими пунктами.',
    'max_output_tokens' => 400,                        // минимум 16
    'reasoning'         => ['effort' => 'medium'],
    'text'              => ['verbosity' => 'low'],
    'store'             => false,                      // не хранить ответ на сервере
]);

echo $response->getContent();
```

Вход можно передать массивом items вместо строки:

```php
$response = $ai->respond([
    ['type' => 'message', 'role' => 'developer', 'content' => [['type' => 'input_text', 'text' => 'Отвечай кратко.']]],
    ['type' => 'message', 'role' => 'user',      'content' => [['type' => 'input_text', 'text' => 'Что такое Joomla ACL?']]],
], ['max_output_tokens' => 300]);
```

**Читайте ответ из `output[]`, а не из `output_text`.** Спецификация объявляет в корне ответа поле
`output_text`, но шлюзы его может не отдавать: текст тогда лежит в `output[0].content[*].text`
(проверено на `routerai.ru` 08.12.2026 — поля `output_text` в ответе не было). Библиотека
обрабатывает оба случая: непустое корневое поле имеет приоритет, иначе текст собирается из
`output[]`.

| Где что лежит в `getMetadata()` | Содержимое |
|---|---|
| `output` | полный массив `output[]` — единственный источник структурных данных |
| `message` | собранный текст, то же, что `getContent()` |
| `reasoning_output` | «размышления» модели — в текст ответа не попадают |
| `tool_calls` | вызовы инструментов (`call_id`, `name`, `arguments`) — в текст не попадают |
| `usage` | токены; шлюз может добавить `cost` |
| `incomplete_details` | почему ответ обрезан (`max_output_tokens`, `content_filter`, …) |
| `next_previous_response_id` | id, который нужно передать в следующий вызов |

Продолжение диалога — через `previous_response_id`, библиотека состояние между вызовами не хранит:

```php
$session = Joomla\CMS\Factory::getApplication()->getSession();

$first = $ai->respond('Первый вопрос', ['max_output_tokens' => 200]);
$session->set('ai.last_response_id', $first->getMetadata()['next_previous_response_id']);

$second = $ai->respond('Второй вопрос', [
    'previous_response_id' => $session->get('ai.last_response_id'),
    'max_output_tokens'    => 200,
]);
```

Что важно знать до первого вызова:

- **`store => false` для чувствительного контента.** Значение по умолчанию библиотека не
  подставляет, сервер считает ответ сохранённым. Но при `store => false` цепочка
  `previous_response_id` контекста не найдёт — выбирайте: приватность или диалог.
- **`stream` не поддержан.** `stream: true` или непустой `stream_options` — `InvalidArgumentException`
  до HTTP-запроса, денег за такой вызов не списывают.
- **Картинки через `/responses` не сохраняются:** base64 лежит внутри `output[]`, `saveFile()`
  с таким ответом не сработает — для изображений остаётся `generateImage()`.
- Полный список опций, коды статуса и разбор `output[]` — в
  [`docs/providers/openai.md`](docs/providers/openai.md#responses-api-respond).

### Анализ изображения

```php
$response = $ai->vision(
    'Что на этом скриншоте? Опиши интерфейс.',
    'https://example.com/screenshot.png',      // URL или data:image/...;base64,...
    ['model' => 'gpt-6.2-sol']
);

echo $response->getContent();
```

`vision()` — это тот же `POST /chat/completions`, где в `content` лежат две части: текст и
`image_url`. Отдельного списка vision-моделей в спецификации OpenAI 2.3.0 нет, поэтому
пригодность модели к изображениям библиотека не проверяет — ответ даёт API.

### Генерация изображения

```php
$image = $ai->generateImage('Минималистичная обложка статьи о Joomla', [
    'model'              => 'gpt-image-2.5-sunburst',
    'size'               => '1536x1024',
    'quality'            => 'high',
    'output_format'      => 'webp',
    'output_compression' => 80,
]);

$image->saveFile('cover.webp');
```

`response_format` в запрос не уходит: модели GPT Image всегда возвращают `b64_json`.
Если вы передали `response_format => 'url'`, библиотека проигнорирует значение и запишет
в metadata `response_format_ignored: 'url'` и `response_format_note`.

### Редактирование изображения

```php
$edited = $ai->editImage(
    ['photo1.png', 'photo2.png'],               // путь или массив путей, до 16 файлов
    'Собери из этих фото один коллаж',
    [
        'model'          => 'gpt-image-2.5-sunburst',
        'mask'           => 'mask.png',         // необязательно
        'input_fidelity' => 'high',
        'quality'        => 'high',
    ]
);

$edited->saveFile('collage.png');
```

### Вариация изображения

```php
$variation = $ai->createImageVariation('source.png', [
    'prompt' => 'Тот же сюжет, другой ракурс',   // необязательно: у метода есть промпт по умолчанию
    'size'   => '1024x1024',
    'n'      => 1,
]);

$variation->saveFile('variation.png');
```

Метод идёт в `POST /images/edits` тем же билдером, что `editImage()`, поэтому принимает те же
опции: `size`, `quality`, `output_format`, `background`, `input_fidelity`, `n` (1…10) и остальные.
Модель по умолчанию — `gpt-image-2.5-sunburst`. В metadata: `variation_method = 'images/edits'`,
`variation_prompt`, `source_image` (`name`, `bytes`, `sha256`) и `source_model`, если вы его
передали. Вариация тарифицируется как генерация изображения: замер 08.12.2026 для 1024×1024 при
`n = 1` — **1,5354 ₽**, при `n > 1` стоимость умножается. Старый путь `/images/variations` остался
только за флагом `legacy_variations => true`.

### Синтез речи

```php
$audio = $ai->speech('Добро пожаловать на сайт!', [
    'voice'           => 'Kore',        // голос Gemini; он же по умолчанию
    'response_format' => 'mp3',         // запрашиваем mp3 — про фактический формат см. ниже
]);

$audio->saveFile('welcome.mp3');        // файл сохранится как welcome.pcm
```

Модель по умолчанию — `google/gemini-2.5-flash-tts`. Это модель OpenAI-совместимого шлюза: на
`api.openai.com` её нет, там передавайте `model` явно. Голос по умолчанию выбирается по семейству
модели — `Kore` для Gemini, `alloy` для остальных; голос чужого семейства API отклоняет (`400`).
Подсказки по голосам: `getSuggestedVoices()` — 30 имён Gemini,
`getSuggestedVoices('gpt-4o-mini-tts')` — 13 имён OpenAI, `getAvailableVoices()` — те же 30 имён
Gemini.

Текст — до 4096 **символов** (не байт). С `tts-1` и `tts-1-hd` параметры `instructions` и
`stream_format` не работают: библиотека откажет `InvalidArgumentException` до запроса.

`response_format` уходит в запрос, но тип ответа определяет не он: библиотека берёт MIME из
заголовка `Content-Type`, затем из сигнатуры первых байт и только потом верит запрошенному
формату. Шлюз на замерах 08.12.2026 всегда отвечал `audio/pcm` и игнорировал и `mp3`, и `wav`,
поэтому файл получает честное расширение `.pcm`:

| Ключ metadata | Что означает |
|---|---|
| `format` | запрошенный формат (`mp3`) — ключ сохранён для обратной совместимости |
| `content_type` | фактический MIME ответа (`audio/pcm`) |
| `format_actual` | расширение по фактическому MIME (`pcm`) |
| `mime_source` | источник MIME: `header`, `signature` или `request` |
| `response_format_ignored` | запрошенный формат, если фактический от него отличается |

Библиотека аудио не конвертирует. Если нужен проигрываемый MP3, конвертируйте файл после вызова
или берите провайдера, который соблюдает `response_format`.

### Перевод аудио

```php
$translation = $ai->translate('interview.mp3', [
    'language'        => 'ru',        // язык записи, шаг 1
    'target_language' => 'English',   // язык перевода, шаг 2
]);

echo $translation->getContent();                                   // перевод
echo $translation->getMetadata()['source_text'];                   // транскрипт
```

Перевод собирается из двух шагов: `transcribe()` (аудио → текст) и `chat()` (текст → целевой
язык, `temperature = 0`). Старый однозапросный путь `POST /audio/translations` доступен по флагу
`legacy_translations => true`; автоматического фолбэка нет.

- `getContent()` — только перевод; исходный текст — в `metadata['source_text']`.
- Пустая транскрипция (тишина, шум) — не исключение, а ответ со статусом **204**: второй шаг не
  вызывается, `metadata['translation_skipped'] = 'empty_transcription'`, `getContent()` — пустая
  строка.
- Стоимость — два платных запроса: посекундная транскрибация (минимум 1 с) плюс чат. Замер
  09.12.2026 на записи 4 с: 0,0409 ₽ + 0,0285 ₽ = **0,0694 ₽**.
- Ограничения шага 1 — как у `transcribe()`: форматы `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`,
  `ogg`, `wav`, `webm` (без `pcm`) и файл до 25 МБ.

### Транскрибация

```php
$text = $ai->transcribe('meeting.mp3', [
    'model'           => 'gpt-transcribe',
    'language'        => 'ru',
    'response_format' => 'json',
    'keywords'        => ['Joomla', 'расширение'],
]);

echo $text->getContent();
```

Форматы файла: `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`, `ogg`, `wav`, `webm`.
`response_format` — `json` (по умолчанию), `text`, `srt`, `verbose_json`, `vtt`.
`timestamp_granularities` работает только с `verbose_json`, `include: ['logprobs']` — только с `json`.

### Эмбеддинги

```php
$embeddings = $ai->createEmbeddings(
    ['Joomla — система управления контентом', 'Joomla — CMS'],
    'text-embedding-3-small',
    ['dimensions' => 512, 'encoding_format' => 'float']
);

// Один вход: getContent() — JSON самого вектора.
// Несколько входов: JSON-список записей {embedding, index, object}.
$vectors = json_decode($embeddings->getContent(), true);
$meta    = $embeddings->getMetadata();   // embedding_count, encoding_format, usage, requested_dimensions
```

`dimensions` — от 1 до 3072 (общий предел спецификации, без привязки к модели).
`encoding_format` — `float` (по умолчанию) или `base64`.

### Модерация

```php
$result = $ai->moderate('Текст, который нужно проверить');

if ($ai->isContentFlagged($result)) {
    echo 'Заблокировано: ' . implode(', ', array_keys(array_filter($result['results'][0]['categories'])));
}
```

`moderate()` возвращает ответ API массивом; `isContentFlagged()` читает `results[0].flagged`.

## Модерация входа: по умолчанию выключена

В 4.0.0 `chat()`, `vision()`, `generateImage()`, `editImage()`, `speech()` и `createEmbeddings()`
делали дополнительный запрос к `/moderations` перед каждым вызовом. С 4.0.2 клиентская модерация
выключена по умолчанию.

Включение — опция вызова или опция провайдера:

```php
$ai = AIFactory::getAI('openai', [
    'api_key'  => $params->get('openai_api_key'),
    'moderate' => true,          // модерация всех вызовов
]);

$ai->chat('Текст', ['moderate' => true]);   // или только для одного вызова
```

При включении поведение fail-closed: если `/moderations` вернул ошибку, выбрасывается исключение
и основной вызов не выполняется. Заблокированный контент — исключение с сообщением
`Content flagged by moderation system and blocked.`

Если в чате задан серверный параметр `moderation` (модерация на стороне OpenAI), клиентский
запрос не дублируется.

## Модели: что отключается и когда

Даты — из спецификации OpenAI 2.3.0 (`x-openai-enum-deprecations`) и страницы
<https://developers.openai.com/api/docs/deprecations>. Проверено 08.12.2026.

| Модель / путь | Статус | Что делать |
|---|---|---|
| все модели `/audio/speech` OpenAI (`tts-1`, `tts-1-hd`, `gpt-4o-mini-tts`, `gpt-4o-mini-tts-2025-12-15`) | объявлено отключение **2027-01-06** | замены в спецификации 2.3.0 нет; дефолт 4.2.0 — шлюзовая модель `google/gemini-2.5-flash-tts`, следите за разделом deprecations |
| `whisper-1`, `gpt-4o-transcribe`, `gpt-4o-mini-transcribe`, `gpt-4o-transcribe-diarize` | объявлено отключение **2027-02-26** | для транскрибации уже сейчас используйте `gpt-transcribe` |
| `gpt-4o`, `gpt-4o-mini` | объявлено отключение **2027-01-14** | в 4.2.0 это не дефолты; если задаёте явно — планируйте замену |
| путь `/audio/translations` | помечен `deprecated`, `whisper-1` отключается 26.02.2027 | по умолчанию не используется: `translate()` = `transcribe()` + `chat()`; старый путь — по флагу `legacy_translations` |
| путь `/images/variations` | помечен `deprecated`, модель `dall-e-2` отключена 12.05.2026 | по умолчанию не используется: `createImageVariation()` идёт в `/images/edits`; старый путь — по флагу `legacy_variations` |

В 4.1.0 `translate()` и `createImageVariation()` были помечены `@deprecated 4.1.0` (только в
docblock, поведение не менялось). В 4.2.0 пометка **снята**: оба метода больше не зависят от
отключённых путей и моделей, а поведение 4.1.0 сохранено за флагами `legacy_translations` и
`legacy_variations`.

## Что изменилось в 4.2.0

- **Дефолтная модель синтеза речи — `google/gemini-2.5-flash-tts`** вместо `gpt-4o-mini-tts`:
  модели OpenAI в каталоге шлюза нет, а у всех TTS-моделей OpenAI объявлено отключение
  06.01.2027. Голос по умолчанию выбирается по семейству модели (`Kore` для Gemini, `alloy` для
  остальных), добавлены подсказки `getSuggestedVoices()` — 30 имён Gemini, 13 имён OpenAI.
- **Фактический формат аудио вместо запрошенного**: `response_format` по-прежнему уходит в запрос,
  но MIME определяется по заголовку ответа, затем по сигнатуре первых байт и только потом по
  запрошенному формату. `content_type` в metadata теперь фактический, добавлены `format_actual` и
  `mime_source`, расхождение фиксируется заметкой `response_format_ignored`. Файл сохраняется с
  честным расширением (`.pcm`), а не `.mp3` с PCM внутри.
- **`translate()` = `transcribe()` + `chat()`**: два шага, `translation_method =
  'transcriptions+chat'`. Транскрипт доступен в `metadata['source_text']`, пустая транскрипция
  даёт статус `204` без второго платного запроса. Старый путь — `legacy_translations => true`.
- **`createImageVariation()` = `POST /images/edits`**: `variation_method = 'images/edits'`, промпт
  по умолчанию, те же опции, что у `editImage()`, в metadata — `variation_prompt`, `source_image`,
  `source_model`. Старый путь — `legacy_variations => true`.
- **Снят `@deprecated`** с `translate()` и `createImageVariation()`: оба метода работают на
  действующих путях и моделях и остаются в публичном API.
- **Метаданные изображений**: аддитивно пробрасываются `size`, `quality`, `background`,
  `output_format`, `generation_id` и `media_type` (`generation_id` и `media_type` — из `data[0]`).
- Дефолты 4.1.0 (`chat()`, `respond()`, генерация и редактирование изображений, эмбеддинги,
  модерация) не менялись; полная история — в `CHANGELOG.md`.

## Что изменилось в 4.1.0

- **Новый метод `respond()`** — `POST /responses` (Responses API), рядом с `chat()`, который не
  изменился. Опции по схеме `CreateResponse` спеки 2.3.0 передаются как есть, ответ разбирается
  из `output[]`; интерфейса для метода в 4.1.0 нет — проверка через `method_exists()`.
- **`GigaChatProvider` переписан на cloud.ru Foundation Models** — OpenAI-совместимый эндпоинт
  `https://foundation-models.api.cloud.ru/v1`, модель `GigaChat/GigaChat-4-708B-A41`, ключ
  `CLOUD_RU_API_KEY` (или опция `api_key`). Работает только чат; изображения, аудио и эмбеддинги —
  заглушки `501 CAPABILITY_NOT_SUPPORTED`.
- **Два метода помечены `@deprecated 4.1.0`:** `translate()` и `createImageVariation()` — пути
  `/audio/translations` и `/images/variations` устарели в спецификации, поведение прежнее.
  (В 4.2.0 пометка снята: оба метода переведены на действующие пути.)
- **Изменения 4.0.2** (перечни моделей убраны, 27 параметров чата, новые дефолты, отключённая по
  умолчанию модерация) остаются в силе и описаны в `CHANGELOG.md` и
  [`docs/providers/openai.md`](docs/providers/openai.md).

## Чего нет в 4.2.0

| Что | Почему |
|---|---|
| `/videos` | все операции в спецификации помечены `deprecated` |
| `/audio/voices` | управление пользовательскими голосами не входит в возможности библиотеки; списки голосов — только подсказки (`getSuggestedVoices()`) |
| `GET /chat/completions`, `GET`/`DELETE /models/{model}` | чтение сохранённых ответов и удаление моделей библиотеке не нужны |
| Потоковые ответы (`stream`) в `chat()`, `vision()`, `respond()` | в `Response` нет потокового контракта; вызов с `stream: true` отклоняется до HTTP-запроса |
| Стриминг изображений (`stream`, `partial_images`) | по той же причине |
| Конвертация аудио (PCM → WAV/MP3) | библиотека сохраняет ответ как есть; частота дискретизации PCM из ответа невосстановима |
| Автоматический фолбэк `translate()` на `/audio/translations` | второй скрытый платный вызов и невоспроизводимые metadata; путь включается флагом `legacy_translations` |
| Нативный OAuth GigaChat (Сбер, сертификаты НУЦ) | не реализован; провайдер работает через cloud.ru |

## Metadata: что библиотека сообщает о ваших опциях

Если библиотека преобразовала параметр, факт пишется в `getMetadata()`:

| Ключ | Когда появляется |
|---|---|
| `deprecated_user_mapped_to_safety_identifier` | передан `user` |
| `deprecated_parameter_ignored` | передан `prompt_cache_retention`, `function_call` или `functions` |
| `deprecated_style_ignored` | передан `style` в запросе изображения |
| `response_format_ignored`, `response_format_note` | передан `response_format` в запросе изображения |
| `response_format_ignored` (аудио) | фактический формат `speech()` отличается от запрошенного |
| `format_actual`, `mime_source` | всегда в metadata `speech()`: расширение по факту и источник MIME (`header`, `signature`, `request`) |
| `variation_method`, `variation_prompt`, `source_image`, `source_model` | вызван `createImageVariation()` |
| `translation_method`, `source_text`, `source_text_length`, `steps` | вызван `translate()`; транскрипт, его длина и число шагов |
| `translation_skipped` | `translate()` получил пустую транскрипцию (статус 204) |
| `model_mapped_to_transcription_model` | в `translate()` модель передана старым ключом `model` |
| `response_format_ignored_in_two_step` | в `translate()` передан `response_format` (двухшаговый путь всегда возвращает текст) |
| `endpoint_deprecated` | вызван legacy-путь: `createImageVariation()` с `legacy_variations` или `translate()` с `legacy_translations` |
| `stream_ignored` | `stream: true` при транскрибации моделью `whisper-1` (спецификация предписывает игнорировать) |
| `response_format_hint` | для `gpt-4o-transcribe`/`gpt-4o-mini-transcribe` задан `response_format`, отличный от `json` |
| `max_tokens_mapped_to_max_output_tokens` | в `respond()` передан `max_tokens` вместо `max_output_tokens` |
| `deprecated_truncation_passed` | в `respond()` передан `truncation` (в `CreateResponse` поле помечено `deprecated`) |

## Ошибки

Исключения наследуются от `Joomla\AI\Exception\AIException`:

| Ситуация | Исключение |
|---|---|
| `401`, `403` | `AuthenticationException` |
| `429` с текстом про quota/billing | `QuotaExceededException` |
| `429` с текстом про rate limit | `RateLimitException` |
| прочие HTTP-ошибки, включая `400` по модели | `ProviderException` |
| неверный тип или диапазон параметра | `InvalidArgumentException` |
| ответ не разбирается как JSON | `UnserializableResponseException` |

```php
use Joomla\AI\Exception\AuthenticationException;
use Joomla\AI\Exception\ProviderException;

try {
    $response = $ai->chat('Привет');
} catch (AuthenticationException $e) {
    // ключ неверный или отозван
} catch (ProviderException $e) {
    // ошибка API: тело ответа в исключении
}
```

## Документация

- `docs/overview.md` — архитектура и состав библиотеки
- `docs/getting-started.md` — установка и первый запрос
- `docs/providers/openai.md` — справочник по провайдеру OpenAI: методы, параметры, `respond()`, ограничения
- `docs/providers/gigachat.md` — провайдер GigaChat через cloud.ru Foundation Models
- `CHANGELOG.md` в репозитории сборки — история версий

## Лицензия

GNU General Public License version 2 or later — см. `LICENSE`.
