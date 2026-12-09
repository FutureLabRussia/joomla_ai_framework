# Changelog

Все значимые изменения библиотеки `ai-framework`. Формат — [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/),
нумерация — [Semantic Versioning](https://semver.org/lang/ru/).

Записи 4.0.2 опираются на исходники в этом дереве (`src/Provider/OpenAIProvider.php`,
`src/AbstractProvider.php`, `ai-framework.xml`) и отчёт `ext-lib_ai-framework-02-be`.
Даты — по журналу работ команды.

## [4.2.2] — 2026-12-09

Удалена служебная шапка README (внутренний путь GitLab и строка Source of truth): в публичном
README не должно быть внутренних адресов. Код и состав пакета не менялись, `<version>` поднята до 4.2.2.

### Удалено (документация)

- `README.md`: служебный блок из 6 строк перед заголовком библиотеки.

## [4.2.1] — 2026-12-09

Сборка меняет только документацию: README (ru/en) называет проект его внешним именем
`joomla_ai_framework` и даёт ссылку на публичный репозиторий. Код, состав пакета и поведение
не менялись; `<version>` в `ai-framework.xml` поднята до 4.2.1, чтобы номер сборки отличался от 4.2.0.

### Изменено (документация)

- `README.md`, `README_EN.md`: блок «Проект / репозиторий» в начале файла.

## [4.2.0] — 2026-12-09

Сборка делает рабочими методы, которые в 4.1.0 зависели от отключённых путей и моделей:
`translate()` и `createImageVariation()` собраны из действующих запросов, дефолт синтеза речи
переведён на модель шлюза. Сигнатуры публичных методов не менялись, поведение 4.1.0 доступно по
флагам `legacy_translations` и `legacy_variations`. Версия в `ai-framework.xml` — `4.2.0`, состав
пакета — те же **23** PHP-файла `src/`, новых файлов 0.

### Добавлено

- `OpenAIProvider::getSuggestedVoices(?string $model = null): array` — подсказки по голосам для
  семейства модели: 30 имён Gemini, 13 имён OpenAI, `[]` для неизвестного семейства (без
  исключения). `getAvailableVoices()` сохранила сигнатуру и теперь возвращает голоса семейства
  дефолтной модели — 30 имён Gemini. (`ext-lib_ai-framework-15-be`)
- Голоса: константы `SUGGESTED_VOICES_GEMINI` (30 имён), `DEFAULT_VOICE_GEMINI` (`Kore`),
  `DEFAULT_VOICE_OPENAI` (`alloy`); голос по умолчанию выбирается по семейству модели, потому что
  голос чужого семейства API отклоняет (`alloy` для Gemini → `400`). (`ext-lib_ai-framework-15-be`)
- Metadata `speech()`: `format_actual` (расширение по фактическому MIME), `mime_source`
  (`header` / `signature` / `request`), заметка `response_format_ignored`. (`ext-lib_ai-framework-15-be`)
- `translate()`: опции `transcription_model`, `translation_model`, `target_language`,
  `chat_temperature`, флаг `legacy_translations`; metadata `translation_method`, `source_text`,
  `source_text_length`, `steps`, `translation_skipped`. (`ext-lib_ai-framework-15-be`)
- `createImageVariation()`: константа `DEFAULT_VARIATION_PROMPT`, опции `prompt`, `source_model`,
  флаг `legacy_variations`; metadata `variation_method`, `variation_prompt`, `source_image`,
  `source_model`. (`ext-lib_ai-framework-15-be`)
- Аддитивный проброс служебных полей ответа изображений: `size`, `quality`, `background`,
  `output_format`, `generation_id`, `media_type` (и `media_type` в `images[i]`); существующие ключи
  не менялись и не удалялись. (`ext-lib_ai-framework-15-be`)

### Изменено

- **Синтез речи.** `DEFAULT_MODEL_SPEECH` — `google/gemini-2.5-flash-tts` вместо `gpt-4o-mini-tts`:
  модели OpenAI нет в каталоге шлюза, а у всех TTS-моделей OpenAI в спецификации 2.3.0 объявлено
  отключение **06.01.2027**. На `api.openai.com` нового дефолта нет — там `model` передаётся явно.
  `response_format` по-прежнему отправляется, но тип ответа определяется по фактическому
  `Content-Type`: `content_type` в metadata стал фактическим, файл получает расширение по факту
  (`.pcm`), расхождение описано в `format_actual` и заметке `response_format_ignored`.
  (`ext-lib_ai-framework-15-be`)
- **`translate()` — два шага вместо одного запроса:** `transcribe()` (`/audio/transcriptions`) и
  `chat()` с инструкцией перевода (`temperature = 0`), `translation_method =
  'transcriptions+chat'`. `getContent()` остаётся переводом, транскрипт — в `metadata['source_text']`.
  Пустая транскрипция (тишина, шум) даёт статус `204` без второго платного запроса. Опция `model`
  стала алиасом модели шага 1, `response_format` в двухшаговой ветке игнорируется. Старый путь
  `/audio/translations` — по флагу `legacy_translations => true`. (`ext-lib_ai-framework-15-be`)
- **`createImageVariation()` идёт в `POST /images/edits`** с промптом по умолчанию
  (`variation_method = 'images/edits'`); набор опций совпадает с `editImage()`, модель по
  умолчанию — `gpt-image-2.5-sunburst`. Старый путь `/images/variations` — по флагу
  `legacy_variations => true`. (`ext-lib_ai-framework-15-be`)
- Изменилась только приватная `parseAudioResponse()` (необязательный третий параметр — заголовок
  `Content-Type`); сигнатуры публичных методов `speech()`, `translate()`,
  `createImageVariation()`, `getAvailableVoices()` не менялись. (`ext-lib_ai-framework-15-be`)
- Документация `README.md`, `README_EN.md`, `docs/**` приведена к коду 4.2.0: версия, таблицы
  возможностей и опций, разделы TTS / перевода / вариаций, таблица metadata, раздел «Что изменилось
  в 4.2.0». (`ext-lib_ai-framework-17-docs`)

### Удалено

- Снят `@deprecated` с `OpenAIProvider::translate()` и `OpenAIProvider::createImageVariation()`:
  оба метода больше не зависят от отключённых путей и моделей (`/audio/translations` с `whisper-1`
  и `/images/variations` с `dall-e-2`), а замены в API у них нет. Пометка означала «публичный API
  будет удалён» и читалась как «не используйте», хотя метод стал рабочим. `trigger_error` и
  `E_USER_DEPRECATED` не использовались и не введены. С приватных `buildTranslationPayload()` и
  `buildImageVariationPayload()` тег тоже снят — вместо него `@note` про legacy-флаг.
  (`ext-lib_ai-framework-15-be`)

### Примечания

- **`response_format` в TTS — advisory.** Параметр отправляется (спецификация его объявляет), но тип
  ответа определяет фактический `Content-Type`: шлюз `routerai.ru` на замерах 08.12.2026 отдавал
  `audio/pcm` и игнорировал и `mp3`, и `wav`.
  Потребитель, ожидавший `.mp3`, получит `.pcm` и увидит причину в `format_actual` и
  `response_format_ignored`.
- **Стоимость `translate()` удваивается:** два платных запроса. Замер 09.12.2026 на записи 4 с —
  0,0409 ₽ (транскрибация) + 0,0285 ₽ (чат) = 0,0694 ₽; короткая фраза в матрице — ≈ 0,02 ₽.
- **Бюджет токенов GigaChat остаётся:** `GigaChat-4-708B-A41` — reasoning-модель, при
  `max_completion_tokens` ≤ 64 ответ приходит с пустым `content` и `finish_reason = "length"`
  (статус 206). Для коротких ответов задавайте лимит явно, не меньше 512 токенов; библиотека его
  не корректирует. (`ext-lib_ai-framework-12-docs`, дефект D-09-1)
- **Чем проверено:** `php -l` 23/23 (PHP 8.4.28), mock-пробы — 90 проверок, 0 провалов; живые
  вызовы 09.12.2026 — 4 HTTP-запроса на шлюзе `routerai.ru` (`speech()`, оба шага `translate()`,
  `createImageVariation()`). `api.openai.com` из этой сборки не вызывался.
  (`ext-lib_ai-framework-15-be`)

## [4.1.0] — 2026-12-08

Новые возможности: метод `respond()` (`POST /responses`) у провайдера `openai` и провайдер
`gigachat` на OpenAI-совместимом шлюзе cloud.ru Foundation Models. `chat()` и остальные методы
OpenAI не менялись; `translate()` и `createImageVariation()` помечены устаревшими без изменения
поведения. Версия в `ai-framework.xml` — `4.1.0`. Состав пакета — те же **23** PHP-файла `src/`,
новых файлов 0.

### Добавлено

- `OpenAIProvider::respond(string|array $input, array $options = []): Response` — `POST /responses`
  (Responses API). Поля схемы `CreateResponse` спеки OpenAI 2.3.0 (`instructions`,
  `max_output_tokens`, `reasoning`, `text`, `tools`, `tool_choice`, `parallel_tool_calls`,
  `include`, `store`, `metadata`, `previous_response_id`, `conversation`, `service_tier`,
  `safety_identifier`, `prompt_cache_key`, `truncation` и остальные) передаются как есть, без
  локальных списков моделей. (`ext-lib_ai-framework-08-be`)
- Разбор ответа `/responses` из массива `output[]`: `message` → текст, `reasoning` →
  `metadata['reasoning_output']`, tool-call items → `metadata['tool_calls']`, прочие типы —
  только в `metadata['output']`; в metadata 34 ключа, включая `output_types`, `usage`,
  `incomplete_details` и `next_previous_response_id`. (`ext-lib_ai-framework-08-be`)
- Семантические коды статуса для `/responses`: `completed` → 200, `incomplete` → 206
  (`content_filter` → 422), `failed` → 500, `queued`/`in_progress` → 202, `cancelled` → 499.
  (`ext-lib_ai-framework-08-be`)
- Провайдер `gigachat` работает через cloud.ru Foundation Models: `base_url` по умолчанию
  `https://foundation-models.api.cloud.ru/v1`, модель `GigaChat/GigaChat-4-708B-A41`, ключ из
  опции `api_key` / `$_ENV['CLOUD_RU_API_KEY']` / `getenv('CLOUD_RU_API_KEY')`.
  (`ext-lib_ai-framework-08-be`)
- Документация: `docs/providers/gigachat.md`, разделы про `respond()` в `README.md`,
  `README_EN.md` и `docs/providers/openai.md`, таблица устаревших методов и моделей.
  (`ext-lib_ai-framework-11-docs`)

### Изменено

- `GigaChatProvider` переписан с копии LM Studio на OpenAI-совместимый эндпоинт cloud.ru: адрес,
  модель по умолчанию, порядок чтения ключа, `isSupported()` учитывает опцию `api_key`.
  Имя класса, `element` и адресация через `AIFactory` не изменились.
  (`ext-lib_ai-framework-08-be`)
- `GigaChatProvider::chat()`: `max_tokens` принимается как алиас `max_completion_tokens`;
  `stream`/`stream_options` отклоняются до HTTP-запроса; параметры `modalities`/`audio`
  отклоняются с сообщением «audio modality is not supported by provider GigaChat».
  (`ext-lib_ai-framework-08-be`)
- Методы изображений, аудио и эмбеддингов у `gigachat` — заглушки: `ProviderException` с
  `providerErrorCode = CAPABILITY_NOT_SUPPORTED` и HTTP-статусом `501`, запроса к API нет.
  Объявленные интерфейсы `Image`/`Audio`/`Embedding` сохранены. (`ext-lib_ai-framework-08-be`)
- `ai-framework.xml`: `<version>4.1.0</version>`, `<creationDate>2026-12-08</creationDate>`.
  (`ext-lib_ai-framework-08-be`)
- Документация `README.md`, `README_EN.md`, `docs/**` приведена к коду 4.1.0: версия, список
  провайдеров, `respond()`, GigaChat, таблица `@deprecated`. (`ext-lib_ai-framework-11-docs`)

### Помечено устаревшим

- `OpenAIProvider::translate()` — `@deprecated 4.1.0`: путь `POST /audio/translations` помечен в
  спецификации 2.3.0 как `deprecated`, единственная модель `whisper-1` имеет объявленное отключение
  **2027-02-26**. Замена планируется в 4.2: `transcribe()` + `chat()` с инструкцией перевода.
  Поведение, сигнатура и дефолт не менялись, `trigger_error` не вызывается.
  (`ext-lib_ai-framework-08-be`)
- `OpenAIProvider::createImageVariation()` — `@deprecated 4.1.0`: путь `POST /images/variations`
  помечен `deprecated`, модель `dall-e-2` отключена на стороне OpenAI **2026-05-12**, у
  `api.openai.com` метод нерабочий. Замена в 4.2 — `/images/edits`. Поведение не менялось.
  (`ext-lib_ai-framework-08-be`)
- Модели `/audio/speech` (`tts-1`, `tts-1-hd`, `gpt-4o-mini-tts`, `gpt-4o-mini-tts-2025-12-15`) —
  у всех объявлено отключение **2027-01-06**, замены в спецификации 2.3.0 нет; метод `speech()`
  остаётся как есть. (`ext-lib_ai-framework-11-docs`)

### Исправлено

- `gigachat` больше не обращается к локальному адресу LM Studio и не читает `OPENAI_API_KEY`:
  провайдер работал только при запущенном LM Studio и всегда отвечал `false` из `isSupported()`
  на настроенном сайте. (`ext-lib_ai-framework-08-be`)
- `gigachat` без ключа даёт `AuthenticationException` (`401`) до HTTP-запроса с текстом
  «GigaChat API key not configured…» вместо невнятной ошибки соединения.
  (`ext-lib_ai-framework-08-be`)
- Docblock класса `GigaChatProvider` больше не называет его «OpenAI provider implementation».
  (`ext-lib_ai-framework-08-be`)
- Ответ `/responses` со `status = failed` и непустым `error` даёт `ProviderException` с телом
  ошибки, как `chat()` в 4.0.2; код `500` остаётся для `failed` с `error: null`.
  (`ext-lib_ai-framework-08-be`)
- Документация: убрано утверждение, что `gigachat` — экспериментальная копия LM Studio; исправлены
  обещания про `/responses` в разделах «Чего нет в…». (`ext-lib_ai-framework-11-docs`)

### Не вошло в 4.1.0

- GigaChat-4 и малый бюджет токенов: при `max_completion_tokens` ≤ 64 ответ cloud.ru приходит с
  пустым `content` и `finish_reason = "length"` — бюджет уходит на reasoning. Для коротких ответов
  указывать лимит явно, ≥ 512 токенов. Библиотека лимит не корректирует (пробрасывает как есть);
  пометка — в `README.md`, `README_EN.md` и `docs/providers/gigachat.md`.
  (`ext-lib_ai-framework-09-qa`, дефект D-09-1; замеры — `ext-lib_ai-framework-12-docs`)
- Потоковый разбор SSE для `/responses` и `chat()` (`stream` отклоняется до запроса).
- Сохранение изображений из `/responses` (`image_generation_call` остаётся в `metadata['output']`).
- Интерфейс для `respond()` — появится, когда метод будет у второго провайдера.
- Нативный OAuth GigaChat (Сбер, `ngw.devices.sberbank.ru`, сертификаты НУЦ).
- Вынос общего слоя провайдеров и чистка неиспользуемых билдеров `GigaChatProvider` — кандидаты
  на 4.2 вместе с правкой `LmstudioProvider`.

## [4.0.2] — 2026-12-08

Провайдер OpenAI приведён к спецификации OpenAI 2.3.0: снята локальная проверка моделей,
параметры чата и изображений передаются по действующей схеме, исправлены дефекты разбора ответа
и обработки ошибок. Версия в `ai-framework.xml` — `4.0.2`.

### Добавлено

- Параметры чата, которые раньше не доходили до API: `max_completion_tokens`, `reasoning_effort`,
  `verbosity`, `top_p`, `frequency_penalty`, `presence_penalty`, `logprobs`, `top_logprobs`,
  `logit_bias`, `stop`, `response_format`, `tools`, `tool_choice`, `parallel_tool_calls`, `store`,
  `metadata`, `service_tier`, `safety_identifier`, `prompt_cache_key`, `prompt_cache_options`,
  `web_search_options`, `prediction`, `stream_options`, `moderation` (серверная модерация).
  `vision()` использует тот же набор опций. (`ext-lib_ai-framework-02-be`)
- Параметры изображений: `n`, `size`, `quality`, `output_format`, `output_compression`,
  `background`, `moderation`, `complexity`, `safety_identifier`, `svg`, `frame_count`,
  `frame_duration_ms`, `input_fidelity` (только для `editImage()`). (`ext-lib_ai-framework-02-be`)
- Параметры транскрибации: `keywords`, `languages`, `known_speaker_names`,
  `known_speaker_references`; массивы в multipart передаются повторяющимся полем `name[]`.
  (`ext-lib_ai-framework-02-be`)
- Заметки о преобразовании опций в metadata ответа: `max_tokens_mapped_to_max_completion_tokens`,
  `legacy_max_tokens_ignored`, `deprecated_user_mapped_to_safety_identifier`,
  `deprecated_parameter_ignored`, `deprecated_style_ignored`, `response_format_ignored`,
  `endpoint_deprecated`, `stream_ignored`, `response_format_hint`. (`ext-lib_ai-framework-02-be`)
- Поля ответа в metadata: `object`, `service_tier`, `moderation`, `id`, `choices`, а также
  `refusal`, `annotations`, `tool_calls`, `audio` из `message` и `usage`/`metadata` там, где их
  отдаёт API. (`ext-lib_ai-framework-02-be`)
- `CHANGELOG.md` — этот файл. (`ext-lib_ai-framework-04-docs`)

### Изменено

- Модели по умолчанию заменены на действующие: чат и vision — `gpt-6.2-sol`; генерация и
  редактирование изображений — `gpt-image-2.5-sunburst`; транскрибация — `gpt-transcribe`;
  модерация — `omni-moderation-latest`. Синтез речи остаётся на `gpt-4o-mini-tts`, перевод —
  на `whisper-1` (у обеих объявлено отключение на стороне OpenAI). (`ext-lib_ai-framework-02-be`)
- `max_tokens` принимается как алиас `max_completion_tokens`: ключ `max_tokens` в тело запроса
  не попадает. Если заданы оба параметра, приоритет у `max_completion_tokens`.
  (`ext-lib_ai-framework-02-be`)
- Параметр `user` (deprecated в спецификации) маппится на `safety_identifier`;
  `prompt_cache_retention`, `function_call`, `functions` принимаются, но не отправляются.
  (`ext-lib_ai-framework-02-be`)
- `response_format` и `style` в запросах изображений не отправляются: модели GPT Image всегда
  возвращают `b64_json`. (`ext-lib_ai-framework-02-be`)
- `modalities: ['audio']` больше не привязан к одной модели; голос синтеза речи и голос
  аудио-ответа принимаются как любая непустая строка (`marin` и `cedar` добавлены в подсказку
  `getAvailableVoices()`, всего 13 значений). (`ext-lib_ai-framework-02-be`)
- Лимит текста в `speech()` считается в символах, а не в байтах: текст до 4096 символов проходит.
  (`ext-lib_ai-framework-02-be`)
- `instructions` и `stream_format` разрешены для всех моделей синтеза, кроме `tts-1` и `tts-1-hd`.
  (`ext-lib_ai-framework-02-be`)
- `isSupported()` учитывает ключ, переданный опцией провайдера, а не только переменные окружения.
  (`ext-lib_ai-framework-02-be`)
- Манифест: `<version>4.0.2</version>`, `<creationDate>2026-12-08</creationDate>`,
  в `<files>` добавлен `README_EN.md`. (`ext-lib_ai-framework-02-be`)
- Документация приведена к коду 4.0.2: `README.md`, `README_EN.md`, `docs/overview.md`,
  `docs/getting-started.md`, `docs/providers/openai.md`, `docs/providers/ollama.md`,
  `docs/providers/anthropic.md`. (`ext-lib_ai-framework-04-docs`)

### Исправлено

- Локальные перечни моделей удалены вместе с ветками отказа по имени модели: неверная или
  отключённая модель больше не блокируется библиотекой, решение принимает API (`400`/`404` →
  `ProviderException` с телом ответа). (`ext-lib_ai-framework-02-be`)
- `stream: true` в `chat()`, `vision()`, `generateImage()`, `editImage()` даёт
  `InvalidArgumentException` до HTTP-запроса вместо `UnserializableResponseException` после
  оплаченного запроса; при транскрибации моделью `whisper-1` параметр не отправляется
  (`stream_ignored` в metadata). (`ext-lib_ai-framework-02-be`)
- Клиентская модерация входа выключена по умолчанию и включается опцией `moderate`; при включении
  ошибка `/moderations` не проглатывается. Раньше каждый вызов `chat()`, `vision()`,
  `generateImage()`, `editImage()`, `speech()` и `createEmbeddings()` делал лишний запрос
  к `/moderations`, и его недоступность ломала основную операцию. (`ext-lib_ai-framework-02-be`)
- `parseOpenAIResponse()` читает поля через `??`, `content`-массив приводится к строке;
  `parseEmbeddingResponse()` тоже читает поля через `??`. (`ext-lib_ai-framework-02-be`)
- `file_get_contents()` при чтении изображений и маски проверяется: нечитаемый файл даёт
  `InvalidArgumentException::fileNotFound()` до формирования запроса. (`ext-lib_ai-framework-02-be`)
- Удалена ветка с неверным текстом ошибки «streaming for text-to-speech» для `whisper-1`.
  (`ext-lib_ai-framework-02-be`)
- `validateImageSize()` и `validateImageQuality()` проверяют общие множества значений спецификации
  вместо переключателя по отключённым моделям. (`ext-lib_ai-framework-02-be`)
- `n` в чате проверяется по диапазону 1…128 и больше не приводится молча. (`ext-lib_ai-framework-02-be`)
- `makeMultipartPostRequest()` разворачивает массив в повторяющееся поле `name[]`: параметры
  `keywords`, `languages`, `known_speaker_names`, `known_speaker_references` и
  `timestamp_granularities` больше не уходят строкой `Array`. (`ext-lib_ai-framework-02-be`)

### Удалено

- Семь констант-перечней моделей (`CHAT_MODELS`, `VISION_MODELS`, `IMAGE_MODELS`, `TTS_MODELS`,
  `EMBEDDING_MODELS`, `TRANSCRIPTION_MODELS`, `MODERATION_MODELS`) и 14 вызовов `invalidModel()`
  во всех билдерах запросов. (`ext-lib_ai-framework-02-be`)
- Модели, отключённые на стороне OpenAI, из значений по умолчанию и из примеров документации:
  image-модели DALL·E 2/3 и GPT Image 1, chat-модели GPT-4 Turbo и GPT-3.5 Turbo.
  (`ext-lib_ai-framework-02-be`, `ext-lib_ai-framework-04-docs`)

### Помечено устаревшим

- `createImageVariation()` — путь `/images/variations` помечен в спецификации как deprecated;
  метод оставлен до 4.1, в metadata отдаёт `endpoint_deprecated: true`.
  (`ext-lib_ai-framework-02-be`)
- `translate()` — путь `/audio/translations` помечен как deprecated, `whisper-1` имеет
  объявленное отключение 2027-02-26; метод оставлен до 4.1. (`ext-lib_ai-framework-02-be`)
- Все модели `/audio/speech` имеют объявленное отключение 2027-01-06, замены в спецификации
  2.3.0 нет. (`ext-lib_ai-framework-01-arch`)

### Не вошло в 4.0.2

- `/responses`, `/videos`, `/audio/voices`, `GET /chat/completions`, `GET`/`DELETE /models/{model}`,
  потоковые ответы (SSE), JSON-форма `/images/edits`. (`ext-lib_ai-framework-01-arch`)
- Провайдер `gigachat`: в 4.0.2 это копия провайдера LM Studio, к API GigaChat он не обращается.
  (`ext-lib_ai-framework-01-arch`)

## [4.0.1] — номер занят, в этом репозитории сборки нет

Номер `4.0.1` использован сборкой, установленной на стенде заказчика; её файлы отличаются от
этого дерева и в репозитории отсутствуют. Чтобы «что стоит на стенде» отвечалось по номеру,
следующая сборка этого дерева получила `4.0.2`. (`ext-lib_ai-framework-01-arch`)

## [4.0.0] — 2026-05-05

Первая сборка библиотеки как устанавливаемого расширения Joomla типа `library`
(`<libraryname>ai-framework</libraryname>`, неймспейс `Joomla\AI`), без composer.
Дата — последний коммит канонического дерева 4.0.0 (`872cf40`); `<creationDate>` манифеста
этой сборки — `2025-09-23`.

### Добавлено

- Провайдеры `openai`, `anthropic`, `ollama`, `lmstudio`, `gigachat` и фабрика `AIFactory`.
- Интерфейсы возможностей: чат, изображения, аудио, эмбеддинги, модерация, модели.
- Класс `Response` с `getContent()`, `getMetadata()`, `getProvider()`, `saveFile()`.
- Русский и английский README, каталог `docs/`.

### Известные ограничения 4.0.0 (исправлены в 4.0.2)

- Локальные перечни моделей блокировали действующие модели.
- Параметры чата передавались частично (8 из 37 в спецификации).
- `stream: true` приводил к `UnserializableResponseException` после HTTP-запроса.
- Модерация входа выполнялась на каждый вызов и ломала операцию при недоступности `/moderations`.
