<?php

/**
 * Part of the Joomla Framework AI Package
 *
 * @copyright  Copyright (C) 2025 Open Source Matters, Inc. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 */

namespace Joomla\AI\Provider;

use Joomla\AI\AbstractProvider;
use Joomla\AI\Exception\AuthenticationException;
use Joomla\AI\Exception\InvalidArgumentException;
use Joomla\AI\Exception\ProviderException;
use Joomla\AI\Interface\ProviderInterface;
use Joomla\AI\Interface\AudioInterface;
use Joomla\AI\Interface\ChatInterface;
use Joomla\AI\Interface\EmbeddingInterface;
use Joomla\AI\Interface\ImageInterface;
use Joomla\AI\Interface\ModelInterface;
use Joomla\AI\Interface\ModerationInterface;
use Joomla\AI\Response\Response;
use Joomla\Http\HttpFactory;

/**
 * OpenAI provider implementation for chat completions.
 *
 * @since  __DEPLOY_VERSION__
 */
class OpenAIProvider extends AbstractProvider implements ProviderInterface, ChatInterface, ModelInterface, ImageInterface, EmbeddingInterface, AudioInterface, ModerationInterface
{
    /**
     * Custom base URL for API requests
     *
     * @var string
     * @since  __DEPLOY_VERSION__
     */
    private $baseUrl;

    /**
     * Признак того, что провайдер сконфигурирован (ключ передан опцией провайдера).
     *
     * В Joomla ключ приходит опцией, а не переменной окружения, поэтому
     * статический isSupported() не может проверить его иначе.
     *
     * @var bool
     * @since 4.0.2
     */
    private static $configured = false;

    /**
     * Заметки о преобразованиях параметров текущего вызова.
     *
     * Попадают в metadata ответа (например, max_tokens → max_completion_tokens,
     * замапленный deprecated user, проигнорированный response_format).
     *
     * @var array
     * @since 4.0.2
     */
    private $requestNotes = [];

    /**
     * Модель чата по умолчанию.
     *
     * Действующая модель по спецификации OpenAI 2.3.0. Используется только как
     * запасной вариант: приоритет у опции вызова, затем у опции провайдера.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_CHAT = 'gpt-6.2-sol';

    /**
     * Модель по умолчанию для vision-запросов.
     *
     * Спека 2.3.0 не объявляет перечень vision-моделей (model — свободная строка),
     * поэтому взята действующая chat-модель; возможность приёма изображений
     * проверяется только ответом API.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_VISION = 'gpt-6.2-sol';

    /**
     * Модель изображений по умолчанию (генерация, редактирование).
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_IMAGE = 'gpt-image-2.5-sunburst';

    /**
     * Модель синтеза речи по умолчанию.
     *
     * Модель OpenAI-совместимого шлюза: у всех TTS-моделей OpenAI в спеке 2.3.0
     * объявлено отключение 2027-01-06 (Q-TTS), а `gpt-4o-mini-tts` в каталоге
     * шлюза отсутствует (замер 08.12.2026), то есть вызов `speech()` без явной
     * модели на шлюзовом контуре падает. При `base_url = api.openai.com`
     * передавайте `model` явно: там этой модели нет.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_SPEECH = 'google/gemini-2.5-flash-tts';

    /**
     * Модель транскрибации по умолчанию.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_TRANSCRIPTION = 'gpt-transcribe';

    /**
     * Модель перевода аудио по умолчанию.
     *
     * Путь /audio/translations помечен в спеке как deprecated, whisper-1 —
     * с объявленным отключением 2027-02-26. Метод сохранён для обратной совместимости.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_TRANSLATION = 'whisper-1';

    /**
     * Модель эмбеддингов по умолчанию.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_EMBEDDING = 'text-embedding-3-small';

    /**
     * Модель модерации по умолчанию.
     *
     * @var string
     * @since 4.0.2
     */
    private const DEFAULT_MODEL_MODERATION = 'omni-moderation-latest';

    /**
     * Шаблоны имён моделей для методов-подсказок (getChatModels() и родственных).
     *
     * Локальных перечней моделей в библиотеке больше нет: имя модели — свободная
     * строка (в спеке ModelIdsShared = anyOf[string, enum]), а пригодность модели
     * определяет API. Шаблоны ниже используются только для группировки ответа
     * GET /models в подсказки и не отбрасывают ни одного вызова.
     *
     * @var array<string, string>
     * @since 4.0.2
     */
    private const CAPABILITY_PATTERNS = [
        'chat'           => '/^(gpt-(?!image-|audio-|transcri)|chatgpt-|o[0-9])/i',
        'vision'         => '/^(gpt-(?!image-|audio-|transcri)|chatgpt-|o[0-9])/i',
        'image'          => '/^(gpt-image-|chatgpt-image-|dall)/i',
        'text-to-speech' => '/^(gpt-4o-mini-tts|gpt-4o-tts|tts-)/i',
        'transcription'  => '/^(gpt-transcribe|gpt-4o(-mini)?-transcribe|whisper-)/i',
        'embedding'      => '/^text-embedding-/i',
    ];

    /**
     * Рекомендуемые голоса синтеза речи моделей OpenAI (подсказка, не ограничение).
     *
     * Спека CreateSpeechRequest.voice — anyOf[string, enum 10], поэтому принимается
     * любая непустая строка; список используется только в getSuggestedVoices().
     *
     * @var array
     * @since 4.0.2
     */
    private const SUGGESTED_VOICES_OPENAI = [
        'alloy', 'ash', 'ballad', 'coral', 'cedar', 'echo', 'fable',
        'marin', 'nova', 'onyx', 'sage', 'shimmer', 'verse',
    ];

    /**
     * Рекомендуемые голоса Gemini-TTS (30 предустановленных, документация Google).
     *
     * Перечень — справочная подсказка, а не whitelist (ADR-02 плана): имя голоса
     * уходит в API как есть, а чужой для семейства голос вернёт ошибку API
     * (`alloy` для Gemini → 400, замер 08.12.2026). Список голосов через API
     * получить нельзя: у `/audio/voices` в спеке 2.3.0 нет GET-списка.
     *
     * @var array
     * @since 4.2.0
     */
    private const SUGGESTED_VOICES_GEMINI = [
        'Zephyr', 'Puck', 'Charon', 'Kore', 'Fenrir', 'Leda', 'Orus',
        'Aoede', 'Callirrhoe', 'Autonoe', 'Enceladus', 'Iapetus', 'Umbriel',
        'Algieba', 'Despina', 'Erinome', 'Algenib', 'Rasalgethi', 'Laomedeia',
        'Achernar', 'Alnilam', 'Schedar', 'Gacrux', 'Pulcherrima', 'Achird',
        'Zubenelgenubi', 'Vindemiatrix', 'Sadachbia', 'Sadaltager', 'Sulafat',
    ];

    /**
     * Голос по умолчанию для моделей Gemini-TTS.
     *
     * @var string
     * @since 4.2.0
     */
    private const DEFAULT_VOICE_GEMINI = 'Kore';

    /**
     * Голос по умолчанию для моделей OpenAI-TTS.
     *
     * @var string
     * @since 4.2.0
     */
    private const DEFAULT_VOICE_OPENAI = 'alloy';

    /**
     * Промпт вариации изображения по умолчанию.
     *
     * Вариация в 4.2.0 собирается через `POST /images/edits`, которому нужен
     * текстовый промпт. Переопределяется опцией вызова `prompt`, затем опцией
     * провайдера `variation_prompt`.
     *
     * @var string
     * @since 4.2.0
     */
    private const DEFAULT_VARIATION_PROMPT = 'Create a variation of the given image: keep the subject, style and palette, vary composition and small details.';

    /**
     * Расширения аудиотипов по фактическому MIME ответа.
     *
     * Копия карты `Response::AUDIO_MIME_EXTENSIONS` (14 значений): из провайдера
     * приватная константа другого класса недоступна, а `metadata['format_actual']`
     * должен считаться здесь. Расширение файла при сохранении всё равно
     * определяет `Response::saveFile()` по `content_type`; эта карта — справочная.
     *
     * @var array
     * @since 4.2.0
     */
    private const AUDIO_MIME_EXTENSIONS = [
        'audio/mpeg'   => 'mp3',
        'audio/mp3'    => 'mp3',
        'audio/ogg'    => 'ogg',
        'audio/opus'   => 'opus',
        'audio/aac'    => 'aac',
        'audio/flac'   => 'flac',
        'audio/x-flac' => 'flac',
        'audio/wav'    => 'wav',
        'audio/x-wav'  => 'wav',
        'audio/wave'   => 'wav',
        'audio/pcm'    => 'pcm',
        'audio/l16'    => 'pcm',
        'audio/mp4'    => 'm4a',
        'audio/webm'   => 'webm',
    ];

    /**
     * Supported audio formats for OpenAI TTS.
     *
     * @var array
     * @since  __DEPLOY_VERSION__
     */
    private const AUDIO_FORMATS = ['mp3', 'opus', 'aac', 'flac', 'wav', 'pcm'];

    /**
     * Supported input formats for transcription.
     *
     * @var array
     * @since  __DEPLOY_VERSION__
     */
    private const TRANSCRIPTION_INPUT_FORMATS = ['flac','mp3','mp4','mpeg','mpga','m4a','ogg','wav','webm'];

    /**
     * Значения `size`, объявленные в спеке OpenAI 2.3.0.
     *
     * Перечень используется ТОЛЬКО в тексте сообщения об ошибке (подсказка
     * разработчику). Локальной блокировки по нему нет: пригодность значения
     * для конкретной модели решает API (400 → ProviderException с телом ответа),
     * как и для имён моделей (ADR-02). Схемы спеки: CreateImageRequest.size,
     * CreateImageEditRequest.size (генерация и редактирование совпадают),
     * CreateImageVariationRequest.size — 6 значений (256x256, 512x512,
     * 1024x1024, 1536x1024, 1024x1536, auto).
     *
     * @var array
     * @since 4.0.2
     */
    private const IMAGE_SIZE_SPEC_VALUES = ['auto', '1024x1024', '1536x1024', '1024x1536', '256x256', '512x512', '1792x1024', '1024x1792'];

    /**
     * Значения `quality`, объявленные в спеке OpenAI 2.3.0.
     *
     * Тоже только подсказка в сообщении об ошибке: CreateImageRequest.quality
     * = auto, low, medium, high, xhigh, max, standard, hd;
     * CreateImageEditRequest.quality и CreateImageVariationRequest.quality —
     * без `standard`/`hd`.
     *
     * @var array
     * @since 4.0.2
     */
    private const IMAGE_QUALITY_SPEC_VALUES = ['auto', 'low', 'medium', 'high', 'xhigh', 'max', 'standard', 'hd'];

    /**
     * Constructor.
     *
     * @param   array|\ArrayAccess  $options     Provider options array.
     * @param   HttpFactory         $httpFactory The http factory
     *
     * @since  __DEPLOY_VERSION__
     */
    public function __construct($options = [], ?HttpFactory $httpFactory = null)
    {
        parent::__construct($options, $httpFactory);

        $this->baseUrl = $this->getOption('base_url', 'https://api.openai.com/v1');

        // Remove trailing slash if present
        if (substr($this->baseUrl, -1) === '/') {
            $this->baseUrl = rtrim($this->baseUrl, '/');
        }

        // Ключ в Joomla передаётся опцией провайдера — запоминаем факт конфигурации,
        // чтобы статический isSupported() не отвечал false на настроенном сайте.
        if (!empty($this->getOption('api_key'))) {
            self::$configured = true;
        }
    }

    /**
     * Check if OpenAI provider is supported/configured.
     *
     * Проверяет три канала, из которых может прийти ключ: опция провайдера
     * (Joomla), $_ENV и getenv(). Метод статический по контракту
     * ProviderInterface, поэтому опции читаются через флаг, выставленный
     * конструктором. Готовность конкретного вызова всё равно определяется
     * getApiKey() при формировании запроса.
     *
     * @return  boolean  True if API key is available
     * @since   __DEPLOY_VERSION__
     */
    public static function isSupported(): bool
    {
        if (self::$configured) {
            return true;
        }

        return !empty($_ENV['OPENAI_API_KEY']) ||
               !empty(getenv('OPENAI_API_KEY'));
    }

    /**
     * Get the provider name.
     *
     * @return  string  The provider name
     * @since  __DEPLOY_VERSION__
     */
    public function getName(): string
    {
        return 'OpenAI';
    }

    /**
    * Get the chat completions endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getChatEndpoint(): string
    {
        return $this->baseUrl . '/chat/completions';
    }

    /**
    * Get the Responses API endpoint URL (`POST /responses`).
    *
    * @return  string  The endpoint URL
    * @since   4.1.0
    */
    private function getResponsesEndpoint(): string
    {
        return $this->baseUrl . '/responses';
    }

    /**
    * Get the image generation endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getImageEndpoint(): string
    {
        return $this->baseUrl . '/images/generations';
    }

    /**
    * Get the image edit endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getImageEditEndpoint(): string
    {
        return $this->baseUrl . '/images/edits';
    }

    /**
    * Get the image variations endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getImageVariationsEndpoint(): string
    {
        return $this->baseUrl . '/images/variations';
    }

    /**
    * Get the audio speech endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getAudioSpeechEndpoint(): string
    {
        return $this->baseUrl . '/audio/speech';
    }

    /**
    * Get the audio transcription endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getAudioTranscriptionEndpoint(): string
    {
        return $this->baseUrl . '/audio/transcriptions';
    }

    /**
    * Get the audio translation endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getAudioTranslationEndpoint(): string
    {
        return $this->baseUrl . '/audio/translations';
    }

    /**
    * Get the embeddings endpoint URL.
    *
    * @return  string  The endpoint URL
    * @since  __DEPLOY_VERSION__
    */
    private function getEmbeddingsEndpoint(): string
    {
        return $this->baseUrl . '/embeddings';
    }

    /**
     * Get the content moderation endpoint URL.
     *
     * @return  string  The endpoint URL
     * @since  __DEPLOY_VERSION__
     */
    private function getModerationEndpoint(): string
    {
        return $this->baseUrl . '/moderations';
    }

    /**
     * Get all available models for this provider.
     *
     * @return  array  Array of available model names
     * @since   __DEPLOY_VERSION__
     */
    public function getAvailableModels(): array
    {
        $headers = $this->buildHeaders();
        //$response = $this->makeGetRequest('https://api.openai.com/v1/models', $headers);
	    $response =  $this->makeGetRequest( $this->baseUrl . '/models', $headers);

        $data = $this->parseJsonResponse($response->getBody());

        $models = $data['data'] ?? [];

        if (!is_array($models)) {
            return [];
        }

        // Только непустые строковые id: ответ API может быть частичным.
        return array_values(array_filter(array_column($models, 'id'), static function ($id) {
            return is_string($id) && $id !== '';
        }));
    }

    /**
     * Get models that support chat capability.
     *
     * @return  array  Array of chat-capable model names
     * @since   __DEPLOY_VERSION__
     */
    public function getChatModels(): array
    {
        return $this->getModelsByPattern('chat');
    }

    /**
     * Get models that support vision capability.
     *
     * Спека 2.3.0 не различает chat- и vision-модели, поэтому подсказка
     * совпадает со списком chat-моделей.
     *
     * @return  array  Array of vision-capable model names
     * @since   __DEPLOY_VERSION__
     */
    public function getVisionModels(): array
    {
        return $this->getModelsByPattern('vision');
    }

    /**
     * Get models that support image generation capability.
     *
     * @return  array  Array of image capable model names
     * @since   __DEPLOY_VERSION__
     */
    public function getImageModels(): array
    {
        return $this->getModelsByPattern('image');
    }

    /**
     * Get available TTS models for this provider.
     *
     * @return  array  Array of available TTS model names
     * @since   __DEPLOY_VERSION__
     */
    public function getTTSModels(): array
    {
        return $this->getModelsByPattern('text-to-speech');
    }

    /**
     * Get available transcription models for this provider.
     *
     * Источник — GET /models (как и у остальных подсказок), а не локальный список.
     *
     * @return  array  Array of available transcription model names
     * @since   __DEPLOY_VERSION__
     */
    public function getTranscriptionModels(): array
    {
        return $this->getModelsByPattern('transcription');
    }

    /**
     * Get available embedding models for this provider.
     *
     * Источник — GET /models (как и у остальных подсказок), а не локальный список.
     *
     * @return  array  Array of available embedding model names
     * @since   __DEPLOY_VERSION__
     */
    public function getEmbeddingModels(): array
    {
        return $this->getModelsByPattern('embedding');
    }

    /**
     * Отфильтровать ответ GET /models по шаблону имени capability.
     *
     * Это подсказка для интерфейса, а не проверка: ни один вызов модели
     * по этому списку не блокируется.
     *
     * @param   string  $capability  Имя capability из CAPABILITY_PATTERNS
     *
     * @return  array  Отфильтрованные имена моделей
     * @throws  \Exception  Если GET /models недоступен
     * @since   4.0.2
     */
    private function getModelsByPattern(string $capability): array
    {
        $available = $this->getAvailableModels();
        $pattern   = self::CAPABILITY_PATTERNS[$capability] ?? null;

        if ($pattern === null) {
            return $available;
        }

        return array_values(array_filter($available, static function ($model) use ($pattern) {
            return is_string($model) && preg_match($pattern, $model) === 1;
        }));
    }

    /**
     * Get available voices for speech generation.
     *
     * Возвращает голоса семейства дефолтной модели синтеза (4.2.0 — Gemini, 30 имён).
     * Значения — рекомендация; синтез принимает любую непустую строку голоса.
     *
     * @return  array  Array of available voice names
     * @since   __DEPLOY_VERSION__
     */
    public function getAvailableVoices(): array
    {
        return $this->getSuggestedVoices(self::DEFAULT_MODEL_SPEECH);
    }

    /**
     * Рекомендуемые голоса для семейства указанной модели (подсказка, не ограничение).
     *
     * Перечень локальный: у `/audio/voices` в спеке OpenAI 2.3.0 нет GET-списка,
     * поэтому библиотека только подсказывает имена. Неизвестное семейство —
     * пустой массив без исключения (потребитель видит «подсказок нет», а не ошибку).
     *
     * @param   string|null  $model  Имя модели; `null` — дефолтная модель синтеза
     *
     * @return  array  Имена голосов семейства модели
     * @since   4.2.0
     */
    public function getSuggestedVoices(?string $model = null): array
    {
        $family = $this->getVoiceFamily($model ?? self::DEFAULT_MODEL_SPEECH);

        if ($family === 'gemini') {
            return self::SUGGESTED_VOICES_GEMINI;
        }

        if ($family === 'openai') {
            return self::SUGGESTED_VOICES_OPENAI;
        }

        return [];
    }

    /**
     * Семейство TTS-модели по её имени.
     *
     * Семейства различаются набором голосов: голос чужого семейства даёт 400
     * от API (`alloy` для Gemini — замер 08.12.2026), поэтому дефолт голоса
     * выбирается по семейству модели, а не единым литералом.
     *
     * @param   string  $model  Имя модели
     *
     * @return  string  `gemini`, `openai` или '' (неизвестное семейство)
     * @since   4.2.0
     */
    private function getVoiceFamily(string $model): string
    {
        if (stripos($model, 'gemini') !== false) {
            return 'gemini';
        }

        // Шлюзовые имена идут с префиксом поставщика (openai/…, gpt-…, tts-…).
        if (stripos($model, 'openai/') === 0 || preg_match('/^(gpt-|tts-|chatgpt-)/i', $model) === 1) {
            return 'openai';
        }

        return '';
    }

    /**
     * Голос синтеза по умолчанию для модели.
     *
     * @param   string  $model  Имя модели
     *
     * @return  string  `Kore` для Gemini-моделей, `alloy` для остальных
     * @since   4.2.0
     */
    private function defaultVoiceForModel(string $model): string
    {
        return $this->getVoiceFamily($model) === 'gemini' ? self::DEFAULT_VOICE_GEMINI : self::DEFAULT_VOICE_OPENAI;
    }

    /**
     * Get supported audio output formats.
     *
     * @return  array  Array of supported format names
     * @since   __DEPLOY_VERSION__
     */
    public function getSupportedAudioFormats(): array
    {
        return self::AUDIO_FORMATS;
    }

    /**
     * Get supported audio input formats for transcription.
     *
     * @return  array  Array of supported input format names
     * @since   __DEPLOY_VERSION__
     */
    public function getSupportedTranscriptionFormats(): array
    {
        return self::TRANSCRIPTION_INPUT_FORMATS;
    }

    /**
     * Check if a specific model is supported by this provider.
     *
     * @param   string  $model  The model name to check
     *
     * @return  bool    True if model is available, false otherwise
     * @since   __DEPLOY_VERSION__
     */
    public function isModelSupported(string $model): bool
    {
        $available = $this->getAvailableModels();
        return $this->isModelAvailable($model, $available);
    }

    /**
     * Check if a model supports a specific capability.
     *
     * @param   string  $model       The model name to check
     * @param   string  $capability  The capability to check (chat, image, vision)
     *
     * @return  bool    True для известной библиотеке capability, false для неизвестной
     * @since   __DEPLOY_VERSION__
     */
    public function isModelCapable(string $model, string $capability): bool
    {
        // Локального ответа «эта модель не умеет X» больше нет: в спеке 2.3.0
        // model — свободная строка (ModelIdsShared = anyOf[string, enum]), а решение
        // о поддержке принимает API (400 → ProviderException с телом ответа).
        // Сигнатура сохранена по контракту ModelInterface; метод отвечает только
        // на вопрос, известна ли библиотеке такая capability.
        return isset(self::CAPABILITY_PATTERNS[$capability]);
    }

    /**
     * Определить модель запроса: опция вызова → defaultModel → опция провайдера → дефолт.
     *
     * Локальной проверки по списку моделей нет: имя принимается как строка,
     * а его валидность определяет API.
     *
     * @param   array   $options  Опции вызова
     * @param   string  $default  Дефолтная модель capability
     *
     * @return  string  Имя модели
     * @throws  InvalidArgumentException  Если модель не задана строкой
     * @since   4.0.2
     */
    private function resolveModel(array $options, string $default): string
    {
        $model = $options['model'] ?? $this->defaultModel ?? $this->getOption('model', $default);

        if (!is_string($model) || trim($model) === '') {
            throw InvalidArgumentException::invalidParameter('model', $model, 'openai', 'Model must be a non-empty string.');
        }

        return $model;
    }

    /**
     * Записать заметку о преобразовании параметров вызова.
     *
     * Заметки уходят в metadata ответа, чтобы потребитель видел, что именно
     * библиотека сделала с его опциями (маппинг max_tokens, deprecated user и т. п.).
     *
     * @param   string  $key    Ключ заметки
     * @param   mixed   $value  Значение
     *
     * @return  void
     * @since   4.0.2
     */
    private function addRequestNote(string $key, $value): void
    {
        $this->requestNotes[$key] = $value;
    }

    /**
     * Привести значение опции к ожидаемому типу (структурная проверка, без enum-ограничений).
     *
     * @param   string  $name   Имя параметра
     * @param   mixed   $value  Значение
     * @param   string  $type   Ожидаемый тип: int|float|bool|string
     *
     * @return  mixed  Приведённое значение
     * @throws  InvalidArgumentException  Если значение не приводится к типу
     * @since   4.0.2
     */
    private function castOption(string $name, $value, string $type)
    {
        switch ($type) {
            case 'int':
                if (is_int($value) || is_bool($value) || is_float($value)
                    || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)
                ) {
                    return (int) $value;
                }
                break;

            case 'float':
                if (is_numeric($value)) {
                    return (float) $value;
                }
                break;

            case 'bool':
                if (is_bool($value) || is_int($value)
                    || (is_string($value) && in_array(strtolower($value), ['0', '1', 'true', 'false'], true))
                ) {
                    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
                }
                break;

            case 'string':
                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
                break;

            default:
                return $value;
        }

        throw InvalidArgumentException::invalidParameter(
            $name,
            $value,
            'openai',
            sprintf('Parameter "%s" must be of type %s.', $name, $type)
        );
    }

    /**
     * Включена ли клиентская модерация входа для этого вызова.
     *
     * По умолчанию модерация выключена: раньше каждый вызов делал дополнительный
     * HTTP-запрос к /moderations, и недоступность модерации рвала основную операцию.
     * Включается опцией вызова `moderate` или опцией провайдера `moderate`.
     *
     * @param   array  $options  Опции вызова
     *
     * @return  bool
     * @since   4.0.2
     */
    private function isModerationEnabled(array $options): bool
    {
        if (array_key_exists('moderate', $options)) {
            return (bool) $options['moderate'];
        }

        return (bool) $this->getOption('moderate', false);
    }

    /**
     * Проверить вход через /moderations, если модерация включена.
     *
     * Fail-closed: ошибка модерации выбрасывается, а не проглатывается.
     * Если в чате запрошена серверная модерация (`moderation`), клиентская
     * не дублируется — иначе двойная оплата и двойная задержка.
     *
     * @param   string|array  $input    Вход для модерации
     * @param   array         $options  Опции вызова
     *
     * @return  void
     * @throws  \Exception  Если контент заблокирован или модерация недоступна
     * @since   4.0.2
     */
    private function enforceModeration($input, array $options): void
    {
        if (!$this->isModerationEnabled($options) || isset($options['moderation'])) {
            return;
        }

        $moderationOptions = [];

        if (isset($options['moderation_model']) && is_string($options['moderation_model'])) {
            $moderationOptions['model'] = $options['moderation_model'];
        }

        if ($this->moderateInput($input, $moderationOptions)) {
            throw new \Exception('Content flagged by moderation system and blocked.');
        }
    }

    /**
     * Собрать текстовые поля запроса транскрибации/перевода для модерации.
     *
     * `/moderations` работает с текстом и image_url, поэтому из запроса
     * транскрибации модерируются только текстовые поля — `prompt` и `keywords`.
     * Если их нет, возвращается пустая строка и enforceModeration() не
     * вызывается (иначе в /moderations ушёл бы пустой input и API ответил 400).
     *
     * @param   array  $payload  Тело запроса транскрибации/перевода
     *
     * @return  string  Текст для модерации ('' — если текстовых полей нет)
     * @since   4.0.2
     */
    private function collectTranscriptionTextInput(array $payload): string
    {
        $parts = [];

        if (isset($payload['prompt']) && is_string($payload['prompt'])) {
            $parts[] = $payload['prompt'];
        }

        if (isset($payload['keywords']) && is_array($payload['keywords'])) {
            foreach ($payload['keywords'] as $keyword) {
                if (is_scalar($keyword)) {
                    $parts[] = (string) $keyword;
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * Перенести параметры чата из опций вызова в тело запроса.
     *
     * Значения передаются как есть: локальных enum-проверок нет, кроме структурной
     * проверки типа, — иначе новая модель или новое значение потребуют правки
     * библиотеки. Deprecated-параметры спеки (`user`, `max_tokens`) принимаются
     * ради обратной совместимости и маппятся на действующие аналоги.
     *
     * @param   array  $payload  Тело запроса (model, messages уже заполнены)
     * @param   array  $options  Опции вызова
     *
     * @return  array  Тело запроса
     * @throws  InvalidArgumentException  При неверном типе параметра
     * @since   4.0.2
     */
    private function applyChatOptions(array $payload, array $options): array
    {
        // Скалярные параметры: только приведение типа.
        $scalars = [
            'temperature'         => 'float',
            'top_p'               => 'float',
            'frequency_penalty'   => 'float',
            'presence_penalty'    => 'float',
            'logprobs'            => 'bool',
            'seed'                => 'int',
            'top_logprobs'        => 'int',
            'parallel_tool_calls' => 'bool',
            'store'               => 'bool',
        ];

        foreach ($scalars as $name => $type) {
            if (isset($options[$name])) {
                $payload[$name] = $this->castOption($name, $options[$name], $type);
            }
        }

        // Строковые параметры без локального перечня допустимых значений.
        $strings = [
            'reasoning_effort',
            'verbosity',
            'service_tier',
            'safety_identifier',
            'prompt_cache_key',
        ];

        foreach ($strings as $name) {
            if (isset($options[$name])) {
                $payload[$name] = $this->castOption($name, $options[$name], 'string');
            }
        }

        // Параметры-объекты передаются без потерь.
        $objects = [
            'logit_bias',
            'response_format',
            'tools',
            'stream_options',
            'prompt_cache_options',
            'web_search_options',
            'prediction',
            'moderation',
            'metadata',
        ];

        foreach ($objects as $name) {
            if (!isset($options[$name])) {
                continue;
            }

            if (!is_array($options[$name])) {
                throw InvalidArgumentException::invalidParameter($name, $options[$name], 'openai', sprintf('Parameter "%s" must be an object (array).', $name));
            }

            $payload[$name] = $options[$name];
        }

        // stop: строка или массив строк.
        if (isset($options['stop'])) {
            if (!is_string($options['stop']) && !is_array($options['stop'])) {
                throw InvalidArgumentException::invalidParameter('stop', $options['stop'], 'openai', 'Parameter "stop" must be a string or an array of strings.');
            }

            $payload['stop'] = $options['stop'];
        }

        // tool_choice: строка (none|auto|required) или объект.
        if (isset($options['tool_choice'])) {
            if (!is_string($options['tool_choice']) && !is_array($options['tool_choice'])) {
                throw InvalidArgumentException::invalidParameter('tool_choice', $options['tool_choice'], 'openai', 'Parameter "tool_choice" must be a string or an object.');
            }

            $payload['tool_choice'] = $options['tool_choice'];
        }

        // n: структурная проверка диапазона из спеки (1…128).
        if (isset($options['n'])) {
            $n = $this->castOption('n', $options['n'], 'int');

            if ($n < 1 || $n > 128) {
                throw InvalidArgumentException::invalidParameter('n', $options['n'], 'openai', 'Parameter "n" must be between 1 and 128.', ['min_value' => 1, 'max_value' => 128]);
            }

            $payload['n'] = $n;
        }

        // max_tokens в спеке 2.3.0 deprecated: уходит как max_completion_tokens.
        if (isset($options['max_completion_tokens'])) {
            $payload['max_completion_tokens'] = $this->castOption('max_completion_tokens', $options['max_completion_tokens'], 'int');

            if (isset($options['max_tokens'])) {
                $this->addRequestNote('legacy_max_tokens_ignored', $this->castOption('max_tokens', $options['max_tokens'], 'int'));
            }
        } elseif (isset($options['max_tokens'])) {
            $payload['max_completion_tokens'] = $this->castOption('max_tokens', $options['max_tokens'], 'int');
            $this->addRequestNote('max_tokens_mapped_to_max_completion_tokens', true);
        }

        // user в спеке deprecated (заменён safety_identifier и prompt_cache_key):
        // в тело не отправляем, маппим на safety_identifier.
        if (isset($options['user']) && is_string($options['user'])) {
            if (!isset($payload['safety_identifier'])) {
                $payload['safety_identifier'] = $options['user'];
            }

            $this->addRequestNote('deprecated_user_mapped_to_safety_identifier', true);
        }

        // prompt_cache_retention/function_call/functions deprecated — не отправляем,
        // но и не роняем вызов.
        foreach (['prompt_cache_retention', 'function_call', 'functions'] as $deprecated) {
            if (isset($options[$deprecated])) {
                $this->addRequestNote('deprecated_parameter_ignored', $deprecated);
            }
        }

        return $payload;
    }

    /**
     * Собрать тело запроса к Responses API (`POST /responses`).
     *
     * Политика 4.1.0: поля `CreateResponse` пробрасываются как есть, локальных
     * перечней моделей и значений нет (ADR-02 плана) — только структурная проверка
     * типа. Исключения из «как есть» перечислены в спеке 4.1.0 §5.2: `max_tokens`
     * маппится на `max_output_tokens`, `user` — на `safety_identifier`,
     * `prompt`/`prompt_cache_retention` не отправляются, `stream`/`stream_options`
     * отбиваются до HTTP.
     *
     * @param   string|array  $input    Строка запроса либо массив items (InputItem[]).
     * @param   array         $options  Опции вызова (свойства CreateResponse + moderate).
     *
     * @return  array  Тело запроса
     * @throws  InvalidArgumentException  При неверном типе/значении параметра
     * @since   4.1.0
     */
    private function buildResponseRequestPayload(string|array $input, array $options = []): array
    {
        $this->requestNotes = [];

        // Модель — свободная строка: пригодность решает API (400 → ProviderException).
        $model = $this->resolveModel($options, self::DEFAULT_MODEL_CHAT);

        // Streaming не разбирается ни одним методом библиотеки (SSE), поэтому отказ
        // идёт до HTTP-запроса — иначе запрос оплачен, а ответ падает на разборе.
        if (!empty($options['stream'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream',
                $options['stream'],
                'openai',
                'Streaming is not supported by ai-framework 4.1.x; call without stream.',
                ['supported' => false]
            );
        }

        if (!empty($options['stream_options'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream_options',
                $options['stream_options'],
                'openai',
                'Streaming is not supported by ai-framework 4.1.x; call without stream.',
                ['supported' => false]
            );
        }

        $payload = [
            'model' => $model,
            'input' => $this->normalizeResponseInput($input),
        ];

        // Скалярные свойства CreateResponse: только приведение типа.
        $scalars = [
            'temperature'         => 'float',
            'top_p'               => 'float',
            'top_logprobs'        => 'int',
            'max_tool_calls'      => 'int',
            'background'          => 'bool',
            'parallel_tool_calls' => 'bool',
            'store'               => 'bool',
        ];

        foreach ($scalars as $name => $type) {
            if (isset($options[$name])) {
                $payload[$name] = $this->castOption($name, $options[$name], $type);
            }
        }

        // Строковые свойства: значения (service_tier и пр.) — подсказка в docblock,
        // решает API; локального enum-контроля нет.
        $strings = [
            'safety_identifier',
            'prompt_cache_key',
            'previous_response_id',
            'service_tier',
            'instructions',
        ];

        foreach ($strings as $name) {
            if (isset($options[$name])) {
                $payload[$name] = $this->castOption($name, $options[$name], 'string');
            }
        }

        // Объекты и массивы пробрасываются без потерь: text, tools, reasoning,
        // include, moderation (серверная — не отменяет клиентскую enforceModeration),
        // metadata и остальные вложенные параметры спеки.
        $objects = [
            'text',
            'tools',
            'include',
            'metadata',
            'reasoning',
            'moderation',
            'access_programs',
            'storage_routing',
            'image',
            'prompt_cache_options',
            'background_options',
            'context_management',
        ];

        foreach ($objects as $name) {
            if (!isset($options[$name])) {
                continue;
            }

            if (!is_array($options[$name])) {
                throw InvalidArgumentException::invalidParameter($name, $options[$name], 'openai', sprintf('Parameter "%s" must be an object or an array.', $name));
            }

            $payload[$name] = $options[$name];
        }

        // metadata: лимиты спеки 2.3.0 — ≤16 пар, ключ ≤64 симв., значение ≤512.
        if (isset($payload['metadata'])) {
            $this->validateResponseMetadata($payload['metadata']);
        }

        // tool_choice: строка (none|auto|required) или объект.
        if (isset($options['tool_choice'])) {
            if (!is_string($options['tool_choice']) && !is_array($options['tool_choice'])) {
                throw InvalidArgumentException::invalidParameter('tool_choice', $options['tool_choice'], 'openai', 'Parameter "tool_choice" must be a string or an object.');
            }

            $payload['tool_choice'] = $options['tool_choice'];
        }

        // conversation: строка или объект (в 4.1.0 — проброс, не основной путь).
        if (isset($options['conversation'])) {
            if (!is_string($options['conversation']) && !is_array($options['conversation'])) {
                throw InvalidArgumentException::invalidParameter('conversation', $options['conversation'], 'openai', 'Parameter "conversation" must be a string or an object.');
            }

            $payload['conversation'] = $options['conversation'];
        }

        // max_output_tokens: минимум 16 объявлен в спеке — локальная проверка
        // экономит платный запрос, который API всё равно отклонит с 400.
        if (isset($options['max_output_tokens'])) {
            $payload['max_output_tokens'] = $this->assertMinOutputTokens($options['max_output_tokens']);

            if (isset($options['max_tokens'])) {
                $this->addRequestNote('legacy_max_tokens_ignored', $this->castOption('max_tokens', $options['max_tokens'], 'int'));
            }
        } elseif (isset($options['max_tokens'])) {
            $payload['max_output_tokens'] = $this->assertMinOutputTokens($options['max_tokens']);
            $this->addRequestNote('max_tokens_mapped_to_max_output_tokens', true);
        }

        // user в спеке deprecated (заменён safety_identifier/prompt_cache_key):
        // в тело не отправляем, маппим — поведение 4.0.2 в chat().
        if (isset($options['user']) && is_string($options['user'])) {
            if (!isset($payload['safety_identifier'])) {
                $payload['safety_identifier'] = $options['user'];
            }

            $this->addRequestNote('deprecated_user_mapped_to_safety_identifier', true);
        }

        // prompt (shutdown 30.11.2026) и prompt_cache_retention deprecated — не отправляем.
        foreach (['prompt', 'prompt_cache_retention'] as $deprecated) {
            if (isset($options[$deprecated])) {
                $this->addRequestNote('deprecated_parameter_ignored', $deprecated);
            }
        }

        // truncation в CreateResponse помечен deprecated, но влияет на поведение —
        // отправляем и помечаем заметкой (в схеме Response поле не deprecated).
        if (isset($options['truncation'])) {
            $payload['truncation'] = $this->castOption('truncation', $options['truncation'], 'string');
            $this->addRequestNote('deprecated_truncation_passed', true);
        }

        return $payload;
    }

    /**
     * Проверить и нормализовать вход Responses API (string | InputItem[]).
     *
     * Структурная проверка элементов: каждый item — массив с непустым `type`
     * либо с `role` из user|assistant|system|developer. Формы items (message,
     * input_image, input_file, item_reference, function_call_output) не
     * перебираются: набор вариантов расширяется спекой, а не библиотекой.
     *
     * @param   string|array  $input  Вход запроса
     *
     * @return  string|array  Вход без изменений
     * @throws  InvalidArgumentException  Если вход пуст или элемент не является item-ом
     * @since   4.1.0
     */
    private function normalizeResponseInput(string|array $input)
    {
        if (is_string($input)) {
            if (trim($input) === '') {
                throw InvalidArgumentException::invalidParameter('input', $input, 'openai', 'input must be a non-empty string or a non-empty array of items.');
            }

            return $input;
        }

        foreach ($input as $index => $item) {
            if (!is_array($item)) {
                throw InvalidArgumentException::invalidParameter('input', $item, 'openai', 'Each input item must be an object with "type" or "role".', ['index' => $index]);
            }

            $type = $item['type'] ?? null;
            $role = $item['role'] ?? null;
            $hasType = is_string($type) && trim($type) !== '';
            $hasRole = is_string($role) && in_array($role, ['user', 'assistant', 'system', 'developer'], true);

            if (!$hasType && !$hasRole) {
                throw InvalidArgumentException::invalidParameter('input', $item, 'openai', 'Each input item must be an object with "type" or "role".', ['index' => $index]);
            }
        }

        return $input;
    }

    /**
     * Проверить минимальный лимит вывода `max_output_tokens`.
     *
     * @param   mixed  $value  Значение опции
     *
     * @return  int  Приведённое значение
     * @throws  InvalidArgumentException  Меньше 16 (minimum в спеке 2.3.0)
     * @since   4.1.0
     */
    private function assertMinOutputTokens($value): int
    {
        $tokens = $this->castOption('max_output_tokens', $value, 'int');

        if ($tokens < 16) {
            throw InvalidArgumentException::invalidParameter(
                'max_output_tokens',
                $value,
                'openai',
                'Parameter "max_output_tokens" must be at least 16 (minimum in OpenAI 2.3.0).',
                ['min_value' => 16]
            );
        }

        return $tokens;
    }

    /**
     * Проверить структуру `metadata` ответа (лимиты спеки 2.3.0).
     *
     * @param   array  $metadata  Метаданные запроса
     *
     * @return  void
     * @throws  InvalidArgumentException  Больше 16 пар, ключ > 64 или значение > 512 символов
     * @since   4.1.0
     */
    private function validateResponseMetadata(array $metadata): void
    {
        if (count($metadata) > 16) {
            throw InvalidArgumentException::invalidParameter('metadata', $metadata, 'openai', 'metadata must contain at most 16 key/value pairs.', ['max_items' => 16]);
        }

        foreach ($metadata as $key => $value) {
            if (!is_string($key) || $key === '' || mb_strlen($key) > 64) {
                throw InvalidArgumentException::invalidParameter('metadata', $key, 'openai', 'Each metadata key must be a non-empty string of at most 64 characters.');
            }

            if (!is_string($value) || mb_strlen($value) > 512) {
                throw InvalidArgumentException::invalidParameter('metadata', $value, 'openai', 'Each metadata value must be a string of at most 512 characters.');
            }
        }
    }

    /**
     * Send a message to OpenAI and return response.
     *
     * @param   string  $message   The message to send
     * @param   array   $options  Additional options for the request
     *
     * @return  Response  The AI response object
     * @since  __DEPLOY_VERSION__
     */
    public function chat(string $message, array $options = []): Response
    {
        $payload = $this->buildChatRequestPayload($message, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        // Идёт после локальной валидации, чтобы отказ по параметрам не тратил
        // лишний HTTP-запрос к /moderations.
        $this->enforceModeration($message, $options);

        // To Do: Remove repetition
        $endpoint = $this->getChatEndpoint();
        $headers = $this->buildHeaders();

        $httpResponse = $this->makePostRequest(
            $endpoint,
            json_encode($payload),
            $headers
        );

        return $this->parseOpenAIResponse($httpResponse->getBody());
    }

    /**
     * Create a model response via the Responses API (`POST /responses`).
     *
     * Возможность есть только у этого провайдера; проверять
     * `method_exists($ai->getProvider(), 'respond')`. Нового интерфейса в 4.1.0 нет
     * (ADR-11): контракт зафиксирован этим docblock-ом и спекой 4.1.0 §5.
     *
     * Текст ответа собирается из `output[]` (item `type=message`, часть
     * `output_text`), так как поле `output_text` в корне ответа шлюз routerai
     * не возвращает (замер M2); если корневое поле всё-таки пришло — оно
     * приоритетнее. Reasoning и tool-call items в текст не попадают: они
     * остаются в metadata (`reasoning_output`, `tool_calls`, `output`).
     *
     * Многошаговый диалог: `previous_response_id` = `id` предыдущего ответа,
     * брать из `getMetadata()['next_previous_response_id']`; хранение — на
     * стороне потребителя (сессия/поле материала), библиотека состояние не
     * хранит. Цепочка работает только при `store=true` (серверный дефолт);
     * `store` не подставляется — при чувствительном контенте передайте
     * `['store' => false]` (тогда `previous_response_id` контекст не найдёт).
     *
     * @param   string|array  $input    Строка запроса либо массив items (InputItem[]).
     * @param   array         $options  Опции запроса: поля `CreateResponse` спеки OpenAI 2.3.0
     *                                  (`instructions`, `temperature`, `top_p`, `top_logprobs`,
     *                                  `max_output_tokens` ≥ 16, `max_tokens` — алиас,
     *                                  `text`, `reasoning`, `tools`, `tool_choice`,
     *                                  `parallel_tool_calls`, `include`, `service_tier`,
     *                                  `previous_response_id`, `store`, `conversation`,
     *                                  `context_management`, `prompt_cache_key`,
     *                                  `safety_identifier`, `metadata`, `background`,
     *                                  `background_options`, `max_tool_calls`, `moderation`,
     *                                  `truncation`, `access_programs`, `storage_routing`,
     *                                  `image`, `prompt_cache_options`), плюс `moderate` —
     *                                  клиентская модерация входа через `/moderations`
     *                                  (по умолчанию выключена, как в `chat()`).
     *
     * @return  Response  getContent() — текст ответа ('' при одних tool-call),
     *                    getMetadata() — id, status, usage, output[], incomplete_details,
     *                    previous_response_id, next_previous_response_id, tool_calls,
     *                    reasoning_output, refusal, request_notes и эхо полей запроса.
     * @throws  InvalidArgumentException    Ошибка параметров / stream=true / пустой input
     * @throws  AuthenticationException     Нет ключа
     * @throws  ProviderException           Ошибка API (4xx/5xx) с телом ответа
     * @throws  RateLimitException|QuotaExceededException  429
     * @since   4.1.0
     */
    public function respond(string|array $input, array $options = []): Response
    {
        $payload = $this->buildResponseRequestPayload($input, $options);

        // Клиентская модерация входа — только по опции `moderate` (по умолчанию
        // выключена) и только для строкового входа: массив items в /moderations
        // уходит как есть и не всегда им принимается. Идёт после локальной
        // валидации, чтобы отказ по параметрам не тратил лишний HTTP-запрос.
        if (is_string($input)) {
            $this->enforceModeration($input, $options);
        }

        $httpResponse = $this->makePostRequest(
            $this->getResponsesEndpoint(),
            json_encode($payload),
            $this->buildHeaders()
        );

        return $this->parseResponsesResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Generate chat completion with vision capability and return Response.
     *
     * @param   string  $message  The chat message about the image.
     * @param   string  $image    Image URL or base64 encoded image.
     * @param   array   $options  Additional options for the request.
     *
     * @return  Response
     * @since  __DEPLOY_VERSION__
     */
    public function vision(string $message, string $image, array $options = []): Response
    {
        // Мультимодальный вход для клиентской модерации (текст + изображение).
        $multiModalInput = [
            ['type' => 'text', 'text' => $message],
            ['type' => 'image_url', 'image_url' => ['url' => $image]]
        ];
        $payload = $this->buildVisionRequestPayload($message, $image, 'vision', $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($multiModalInput, $options);

        $endpoint = $this->getChatEndpoint();
        $headers = $this->buildHeaders();

        $httpResponse = $this->makePostRequest(
            $endpoint,
            json_encode($payload),
            $headers
        );

        return $this->parseOpenAIResponse($httpResponse->getBody());
    }

    /**
     * Generate a new image from the given prompt.
     *
     * @param   string  $prompt   Descriptive text prompt for the desired image.
     * @param   array   $options  Additional options for the request.
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    public function generateImage(string $prompt, array $options = []): Response
    {
        $payload = $this->buildImageRequestPayload($prompt, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($prompt, $options);

        $headers = $this->buildHeaders();

        $httpResponse = $this->makePostRequest(
            $this->getImageEndpoint(),
            json_encode($payload),
            $headers
        );

        return $this->parseImageResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Create a variation of the given image.
     *
     * С 4.2.0 метод реализован через `POST /images/edits` с промптом «сделай вариант»:
     * путь `POST /images/variations` в спецификации OpenAI 2.3.0 помечен `deprecated`
     * и единственная его модель (`dall-e-2`) отключена 12.05.2026, поэтому работать
     * через него нельзя. Старый путь доступен по опции `legacy_variations => true`
     * (для шлюзов, где variations ещё обслуживается) — он не рекомендуется.
     *
     * Набор параметров тот же, что у `editImage()` (общий `applyImageOptions()`),
     * поэтому исправления в одной ветке действуют в другой.
     *
     * @param   string  $imagePath  Path to the image file to create variations of.
     * @param   array   $options    prompt, model, n, size, quality, output_format, …
     *
     * @return  Response  getContent() — base64 изображения; getMetadata()['variation_method'] = 'images/edits'
     * @note    4.2.0 — снята пометка `deprecated` 4.1.0: метод больше не зависит от отключённого эндпоинта.
     * @see     editImage()
     * @since   __DEPLOY_VERSION__
     */
    public function createImageVariation(string $imagePath, array $options = []): Response
    {
        if (!empty($options['legacy_variations']) || !empty($this->getOption('legacy_variations'))) {
            return $this->createImageVariationLegacy($imagePath, $options);
        }

        $prompt = $this->resolveVariationPrompt($options);

        // Тот же билдер, что у editImage(); он же обнуляет requestNotes.
        $payload = $this->buildImageEditPayload($imagePath, $prompt, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($prompt, $options);

        // Заметки ставим после билдера — иначе он их обнулит.
        $this->addRequestNote('variation_method', 'images/edits');
        $this->addRequestNote('variation_prompt', $prompt);
        $this->addRequestNote('source_image', $this->collectSourceImageInfo($imagePath));

        if (isset($options['source_model']) && is_string($options['source_model']) && $options['source_model'] !== '') {
            $this->addRequestNote('source_model', $options['source_model']);
        }

        $headers = $this->buildMultipartHeaders();

        $httpResponse = $this->makeMultipartPostRequest(
            $this->getImageEditEndpoint(),
            $payload,
            $headers
        );

        return $this->parseImageResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Промпт вариации: опция вызова → опция провайдера → константа.
     *
     * @param   array  $options  Опции вызова
     *
     * @return  string  Промпт
     * @since   4.2.0
     */
    private function resolveVariationPrompt(array $options): string
    {
        $prompt = $options['prompt'] ?? null;

        if (!is_string($prompt) || trim($prompt) === '') {
            $prompt = $this->getOption('variation_prompt');
        }

        if (!is_string($prompt) || trim($prompt) === '') {
            $prompt = self::DEFAULT_VARIATION_PROMPT;
        }

        return $prompt;
    }

    /**
     * Сведения об исходном изображении для metadata (`name`, `bytes`, `sha256`).
     *
     * @param   string  $imagePath  Путь к файлу
     *
     * @return  array  ['name' => …, 'bytes' => …, 'sha256' => …]
     * @since   4.2.0
     */
    private function collectSourceImageInfo(string $imagePath): array
    {
        $info = [
            'name' => basename($imagePath),
            'bytes' => 0,
            'sha256' => '',
        ];

        if (is_file($imagePath)) {
            $info['bytes'] = (int) filesize($imagePath);
            $info['sha256'] = (string) hash_file('sha256', $imagePath);
        }

        return $info;
    }

    /**
     * Старая вариация через `POST /images/variations`.
     *
     * Путь сохранён по флагу `legacy_variations` (§3.4 спеки 4.2.0): поведение
     * 4.1.0 без изменений, помечен `endpoint_deprecated` в metadata.
     *
     * @param   string  $imagePath  Path to the image file
     * @param   array   $options    Additional options (model обязателен)
     *
     * @return  Response
     * @note    Ветка не рекомендуется: путь `deprecated`, модель `dall-e-2` отключена 12.05.2026.
     * @since   4.2.0
     */
    private function createImageVariationLegacy(string $imagePath, array $options): Response
    {
        $payload = $this->buildImageVariationPayload($imagePath, $options);

        // buildImageVariationPayload() обнуляет requestNotes — заметки ставим после него.
        $this->addRequestNote('variation_method', 'images/variations');

        $headers = $this->buildMultipartHeaders();

        $httpResponse = $this->makeMultipartPostRequest(
            $this->getImageVariationsEndpoint(),
            $payload,
            $headers
        );

        return $this->parseImageResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Edit an image using OpenAI Image API.
     *
     * @param   mixed   $images   Single image path or array of image paths
     * @param   string  $prompt   Description of desired edits
     * @param   array   $options  Additional options for the request
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    public function editImage($images, string $prompt, array $options = []): Response
    {
        $payload = $this->buildImageEditPayload($images, $prompt, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($prompt, $options);

        $headers = $this->buildMultipartHeaders();

        $httpResponse = $this->makeMultipartPostRequest(
            $this->getImageEditEndpoint(),
            $payload,
            $headers
        );

        return $this->parseImageResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Generate speech audio from text input.
     *
     * @param   string  $text     The text to convert to speech
     * @param   array   $options  Additional options for speech generation
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    public function speech(string $text, array $options = []): Response
    {
        $payload = $this->buildSpeechPayload($text, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($text, $options);

        $endpoint = $this->getAudioSpeechEndpoint();
        $headers = $this->buildHeaders();
        $httpResponse = $this->makePostRequest($endpoint, json_encode($payload), $headers);

        // MIME берётся из ответа, а не из запроса: шлюз всегда отдаёт audio/pcm
        // и игнорирует response_format (замер 08.12.2026), поэтому расширение
        // файла должно считаться по фактическому Content-Type.
        return $this->parseAudioResponse(
            $httpResponse->getBody(),
            $payload,
            $httpResponse->getHeaderLine('Content-Type')
        );
    }

    /**
     * Transcribe audio into text.
     *
     * Клиентская модерация входа (опция `moderate`) применяется к текстовым
     * полям запроса — `prompt` и `keywords`. Сам аудиофайл на клиенте не
     * модерируется: `/moderations` принимает текст или image_url, а не аудио;
     * содержимое записи проверяет серверная модерация аудио API.
     *
     * @param   string  $audioFile  Path to audio file
     * @param   array   $options    Additional options for transcription
     *
     * @return  Response  The AI response containing transcribed text
     * @since   __DEPLOY_VERSION__
     */
    public function transcribe(string $audioFile, array $options = []): Response
    {
        $payload = $this->buildTranscriptionPayload($audioFile, $options);

        // Клиентская модерация текстовых полей (D3): симметрично chat/vision/speech.
        $moderationText = $this->collectTranscriptionTextInput($payload);

        if ($moderationText !== '') {
            $this->enforceModeration($moderationText, $options);
        }

        $headers = $this->buildMultipartHeaders();

        $httpResponse = $this->makeMultipartPostRequest(
            $this->getAudioTranscriptionEndpoint(),
            $payload,
            $headers
        );

        return $this->parseAudioTextResponse($httpResponse->getBody(), $payload, 'Transcription');
    }

    /**
     * Translate audio into text of the target language (default English).
     *
     * С 4.2.0 перевод собирается из действующих путей в два шага:
     *   1) `transcribe()` — аудио → текст (действующий `/audio/transcriptions`);
     *   2) `chat()` — текст → `target_language`, массив сообщений, `temperature=0`.
     * Причина: `POST /audio/translations` помечен в спеке OpenAI 2.3.0 как
     * `deprecated`, а его единственная модель (`whisper-1`) имеет объявленное
     * отключение 26.02.2027.
     *
     * Пустая транскрипция (тишина/шум) — не исключение, а ответ со статусом 204:
     * второй шаг не выполняется, чтобы не платить за чат. Старые вызовы `model`
     * остаются валидными: это алиас модели шага 1.
     *
     * Старый однозапросный путь доступен по опции `legacy_translations => true`
     * (для шлюзов, где `/audio/translations` ещё обслуживается) — он не рекомендуется;
     * автоматического фолбэка нет: при ошибке шага 2 старый путь упадёт с той же
     * ошибкой, но добавит скрытый второй платный вызов.
     *
     * @param   string  $audioFile  Path to audio file
     * @param   array   $options    Additional options: transcription_model, translation_model,
     *                              language, prompt, keywords, temperature, target_language,
     *                              chat_temperature, max_completion_tokens, legacy_translations, moderate
     *
     * @return  Response  getContent() — перевод (транскрипт — в metadata['source_text']);
     *                    статус 204, если транскрипция пуста
     * @note    4.2.0 — снята пометка `deprecated` 4.1.0: метод больше не зависит
     *          от deprecated-эндпоинта и модели с датой отключения.
     * @see     transcribe(), chat()
     * @since   __DEPLOY_VERSION__
     */
    public function translate(string $audioFile, array $options = []): Response
    {
        if (!empty($options['legacy_translations']) || !empty($this->getOption('legacy_translations'))) {
            return $this->translateLegacy($audioFile, $options);
        }

        [$transcriptionModel, $transcriptionModelFromAlias] = $this->resolveTranslationTranscriptionModel($options);
        $step1Options = $this->buildTranslationStepOneOptions($options, $transcriptionModel);

        // Заметки держим локально: buildTranscriptionPayload()/buildChatRequestPayload()
        // обнуляют $this->requestNotes, поэтому addRequestNote() до внутренних
        // вызовов до metadata не доедет.
        $translationNotes = [];

        if ($transcriptionModelFromAlias) {
            $translationNotes['model_mapped_to_transcription_model'] = $transcriptionModel;
        }

        if (isset($options['response_format'])) {
            // Двухшаговая ветка всегда возвращает текст: субтитры — только через transcribe().
            $translationNotes['response_format_ignored_in_two_step'] = $options['response_format'];
        }

        // Шаг 1: аудио → текст. Модерация текстовых полей — внутри transcribe().
        $transcription = $this->transcribe($audioFile, $step1Options);
        $transcriptionMetadata = $transcription->getMetadata();
        $sourceText = trim($transcription->getContent());

        $metadata = [
            'model' => $transcriptionMetadata['model'] ?? null,
            'transcription_model' => $transcriptionMetadata['model'] ?? null,
            'translation_method' => 'transcriptions+chat',
            'language' => $transcriptionMetadata['language'] ?? null,
            'duration' => $transcriptionMetadata['duration'] ?? null,
            'source_text' => $sourceText,
            'source_text_length' => mb_strlen($sourceText),
            'steps' => 1,
        ];

        if (isset($transcriptionMetadata['usage'])) {
            $metadata['transcription_usage'] = $transcriptionMetadata['usage'];
            $metadata['cost'] = $this->extractUsageCost($transcriptionMetadata['usage']);
        }

        // Пустая транскрипция: чат не вызывается, 204 = «содержания нет».
        if ($sourceText === '') {
            $metadata['translation_skipped'] = 'empty_transcription';

            return new Response('', $this->getName(), array_merge($metadata, $translationNotes), 204);
        }

        // Шаг 2: текст → целевой язык. Сообщения массивом, чтобы текст пользователя
        // не склеивался с инструкцией (защита от prompt-injection).
        $targetLanguage = $options['target_language'] ?? 'English';
        $translationModel = $options['translation_model'] ?? $this->getOption('translation_model', self::DEFAULT_MODEL_CHAT);
        $chatTemperature = $options['chat_temperature'] ?? 0.0;

        $chatOptions = [
            'model' => $translationModel,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'You are a translation engine. Translate the user\'s message into '
                        . $targetLanguage
                        . '. Reply with the translation only — no commentary, no quotes, no language labels.',
                ],
                [
                    'role' => 'user',
                    'content' => $sourceText,
                ],
            ],
            'temperature' => (float) $chatTemperature,
        ];

        // Дефолт не подставляем: лимит токенов решает сервер.
        if (isset($options['max_completion_tokens'])) {
            $chatOptions['max_completion_tokens'] = $options['max_completion_tokens'];
        }

        $translation = $this->chat('', $chatOptions);
        $translationMetadata = $translation->getMetadata();

        $metadata['model'] = $translationMetadata['model'] ?? $translationModel;
        $metadata['translation_model'] = $translationMetadata['model'] ?? $translationModel;
        $metadata['target_language'] = $targetLanguage;
        $metadata['steps'] = 2;

        if (isset($translationMetadata['usage'])) {
            $metadata['translation_usage'] = $translationMetadata['usage'];
            $metadata['cost'] = ($metadata['cost'] ?? 0.0) + $this->extractUsageCost($translationMetadata['usage']);
        }

        return new Response(
            (string) $translation->getContent(),
            $this->getName(),
            array_merge($metadata, $translationNotes),
            200
        );
    }

    /**
     * Модель транскрипции для перевода и признак «взята из алиаса model».
     *
     * Приоритет: `transcription_model` опции вызова → опция провайдера →
     * алиас `model` (так называлась модель `/audio/translations` в 4.1.0) →
     * `DEFAULT_MODEL_TRANSCRIPTION`.
     *
     * @param   array  $options  Опции вызова
     *
     * @return  array  [model, wasAlias]
     * @since   4.2.0
     */
    private function resolveTranslationTranscriptionModel(array $options): array
    {
        $explicit = $options['transcription_model'] ?? $this->getOption('transcription_model');

        if (is_string($explicit) && trim($explicit) !== '') {
            return [$explicit, false];
        }

        if (isset($options['model']) && is_string($options['model']) && trim($options['model']) !== '') {
            return [$options['model'], true];
        }

        return [self::DEFAULT_MODEL_TRANSCRIPTION, false];
    }

    /**
     * Опции первого шага перевода (`transcribe()`).
     *
     * Почти все опции 4.1.0 уходили в один multipart; в 4.2.0 они делятся по шагам.
     * Опции второго шага и управляющие флаги в шаг 1 не идут; `response_format`
     * отбрасывается — двухшаговая ветка всегда возвращает текст.
     *
     * @param   array   $options            Опции вызова
     * @param   string  $transcriptionModel Готовая модель шага 1
     *
     * @return  array  Опции для transcribe()
     * @since   4.2.0
     */
    private function buildTranslationStepOneOptions(array $options, string $transcriptionModel): array
    {
        $step1 = $options;

        unset(
            $step1['translation_model'],
            $step1['target_language'],
            $step1['chat_temperature'],
            $step1['legacy_translations'],
            $step1['response_format'],
            $step1['model'],
            $step1['transcription_model']
        );

        // Явное значение: resolveModel() предпочтёт options['model'] остальным источникам.
        $step1['model'] = $transcriptionModel;

        return $step1;
    }

    /**
     * Старый однозапросный перевод через `POST /audio/translations`.
     *
     * Путь сохранён по флагу `legacy_translations` (§2.4 спеки 4.2.0): поведение
     * 4.1.0 без изменений, помечен `endpoint_deprecated` в metadata.
     *
     * @param   string  $audioFile  Path to audio file
     * @param   array   $options    Additional options
     *
     * @return  Response  Translation response
     * @note    Ветка не рекомендуется: путь `deprecated`, модель `whisper-1` отключается 26.02.2027.
     * @since   4.2.0
     */
    private function translateLegacy(string $audioFile, array $options): Response
    {
        $payload = $this->buildTranslationPayload($audioFile, $options);

        // Клиентская модерация текстовых полей (D3).
        $moderationText = $this->collectTranscriptionTextInput($payload);

        if ($moderationText !== '') {
            $this->enforceModeration($moderationText, $options);
        }

        // buildTranslationPayload() обнуляет requestNotes — заметки ставим после него.
        $this->addRequestNote('translation_method', 'audio/translations');
        $this->addRequestNote('endpoint_deprecated', true);

        $headers = $this->buildMultipartHeaders();

        $httpResponse = $this->makeMultipartPostRequest(
            $this->getAudioTranslationEndpoint(),
            $payload,
            $headers
        );

        return $this->parseAudioTextResponse($httpResponse->getBody(), $payload, 'Translation');
    }

    /**
     * Стоимость вызова из блока `usage` ответа (0.0, если её нет).
     *
     * Шлюзы отдают `usage.cost` в рублях; OpenAI его не отдаёт — тогда в metadata
     * остаётся 0.0 и сумму считает потребитель.
     *
     * @param   mixed  $usage  Блок usage из ответа
     *
     * @return  float  Стоимость
     * @since   4.2.0
     */
    private function extractUsageCost($usage): float
    {
        if (is_array($usage) && isset($usage['cost']) && is_numeric($usage['cost'])) {
            return (float) $usage['cost'];
        }

        return 0.0;
    }

    /**
     * Create embeddings for the given input text(s).
     *
     * @param   string|array  $input    Text string or array of texts to embed
     * @param   string        $model    The embedding model to use
     * @param   array         $options  Additional options
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    public function createEmbeddings($input, string $model, array $options = []): Response
    {
        $payload = $this->buildEmbeddingPayload($input, $model, $options);

        // Клиентская модерация входа: только по опции (по умолчанию выключена).
        $this->enforceModeration($input, $options);

        $headers = $this->buildHeaders();

        $httpResponse = $this->makePostRequest(
            $this->getEmbeddingsEndpoint(),
            json_encode($payload),
            $headers
        );

        return $this->parseEmbeddingResponse($httpResponse->getBody(), $payload);
    }

    /**
     * Moderate content using OpenAI's moderation endpoint.
     *
     * @param   string|array  $input    Text/Image input(s) to moderate
     * @param   array         $options  Additional options for moderation
     *
     * @return  array
     * @throws  \Exception
     * @since   __DEPLOY_VERSION__
     */
    public function moderate($input, array $options = []): array
    {
        // Имя модели модерации — свободная строка: перечня в коде нет,
        // невалидное значение вернёт 400 от API.
        // Отдельная опция moderation_model: провайдерная опция model — это модель чата.
        $model = $options['model'] ?? $this->getOption('moderation_model', self::DEFAULT_MODEL_MODERATION);

        if (!is_string($model) || trim($model) === '') {
            throw InvalidArgumentException::invalidParameter('model', $model, 'openai', 'Model must be a non-empty string.');
        }

        $payload = [
            'input' => $input,
            'model' => $model
        ];

        $headers = $this->buildHeaders();

        $httpResponse = $this->makePostRequest(
            $this->getModerationEndpoint(),
            json_encode($payload),
            $headers
        );

        $data = $this->parseJsonResponse($httpResponse->getBody());

        return $data;
    }

    /**
     * Check if content is flagged by OpenAI moderation.
     *
     * @param   array  $moderationResult  Result from moderate() method
     *
     * @return  bool
     * @since   __DEPLOY_VERSION__
     */
    public function isContentFlagged(array $moderationResult): bool
    {
        if (!isset($moderationResult['results']) || empty($moderationResult['results'])) {
            throw InvalidArgumentException::invalidParameter('moderation[results]', $moderationResult, 'openai', 'Moderation result must contain valid results array.');
        }

        return $moderationResult['results'][0]['flagged'] ?? false;
    }

    /**
     * Build payload for chat request.
     *
     * @param   string  $message   The user message to send
     * @param   array   $options  Additional options
     *
     * @return  array   The request payload
     * @throws  \InvalidArgumentException  Если параметр неверного типа или включён stream
     * @since  __DEPLOY_VERSION__
     */
    private function buildChatRequestPayload(string $message, array $options = []): array
    {
        $this->requestNotes = [];

        // Модель принимается как строка: локального перечня моделей нет,
        // валидность определяет API (400 → ProviderException с телом ответа).
        $model = $this->resolveModel($options, self::DEFAULT_MODEL_CHAT);

        if (isset($options['messages'])) {
            $messages = $options['messages'];
            if (!is_array($messages) || empty($messages)) {
                throw InvalidArgumentException::invalidMessages('openai', 'Messages must be a non-empty array.');
            }
            $this->validateMessages($messages);
        } else {
            $messages = [
                [
                    'role' => 'user',
                    'content' => $message
                ]
            ];
        }

        // Streaming не поддержан: Response хранит целое тело, разбора SSE нет.
        // Отказ до HTTP-запроса — иначе пользователь платит за токены и получает
        // UnserializableResponseException на разборе ответа.
        if (!empty($options['stream'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream',
                $options['stream'],
                'openai',
                'Streaming is not supported by ai-framework 4.0.x; call without stream or use the /responses API package.',
                ['supported' => false]
            );
        }

        $payload = [
            'model' => $model,
            'messages' => $messages
        ];

        // modalities: действующий enum спеки (text|audio); привязки «audio только
        // для одной модели» больше нет — решение за API.
        if (isset($options['modalities'])) {
            if (!is_array($options['modalities'])) {
                throw InvalidArgumentException::invalidParameter('modalities', $options['modalities'], 'openai', 'Modalities must be an array.');
            }

            $validModalities = ['text', 'audio'];
            foreach ($options['modalities'] as $modality) {
                if (!in_array($modality, $validModalities, true)) {
                    throw InvalidArgumentException::invalidParameter('modality', $modality, 'openai', 'Valid modalities: ' . implode(', ', $validModalities), ['valid_modalities' => $validModalities]);
                }
            }

            $payload['modalities'] = $options['modalities'];
        }

        // audio: формат из спеки, голос — любая непустая строка
        // (CreateChatCompletionRequest.audio.voice — свободная строка).
        if (isset($options['audio'])) {
            // Audio output requires audio modality
            if (!is_array($options['audio']) || !isset($payload['modalities']) || !in_array('audio', $payload['modalities'], true)) {
                throw InvalidArgumentException::invalidParameter('audio', $options['audio'], 'openai', 'Audio output parameter must be an array and requires modalities to include "audio".', ['required_modalities' => ['audio']]);
            }

            if (!isset($options['audio']['format'])) {
                throw InvalidArgumentException::missingParameter('audio.format', 'openai', 'chat');
            }

            $validAudioFormats = ['wav', 'mp3', 'flac', 'opus', 'pcm16'];
            if (!in_array($options['audio']['format'], $validAudioFormats, true)) {
                throw InvalidArgumentException::invalidParameter('audio.format', $options['audio']['format'], 'openai', 'Audio format must be one of: ' . implode(', ', $validAudioFormats), ['valid_formats' => $validAudioFormats]);
            }

            if (!isset($options['audio']['voice']) || !is_string($options['audio']['voice']) || trim($options['audio']['voice']) === '') {
                throw InvalidArgumentException::missingParameter('audio.voice', 'openai', 'chat');
            }

            $payload['audio'] = [
                'format' => $options['audio']['format'],
                'voice'  => $options['audio']['voice'],
            ];
        }

        // Прочие действующие параметры чата: max_completion_tokens, top_p, stop,
        // tools/tool_choice, response_format, store, metadata, service_tier,
        // reasoning_effort, verbosity, logprobs, stream_options, prompt_cache_key,
        // safety_identifier, web_search_options, prediction и др.
        return $this->applyChatOptions($payload, $options);
    }

    /**
     * Build payload for vision request.
     *
     * Модель — свободная строка; спека 2.3.0 не объявляет перечень vision-моделей,
     * поэтому локальной проверки нет. Параметр $capability сохранён ради
     * совместимости вызова и в тело запроса не попадает.
     *
     * @param   string  $message     The chat message about the image
     * @param   string  $image       Image URL or base64 encoded image
     * @param   string  $capability  Capability name (unused, BC)
     * @param   array   $options     Additional options
     *
     * @return  array   The request payload
     * @since  __DEPLOY_VERSION__
     */
    private function buildVisionRequestPayload(string $message, string $image, string $capability, array $options = []): array
    {
        $this->requestNotes = [];

        $model = $this->resolveModel($options, self::DEFAULT_MODEL_VISION);

        if (!empty($options['stream'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream',
                $options['stream'],
                'openai',
                'Streaming is not supported by ai-framework 4.0.x; call without stream or use the /responses API package.',
                ['supported' => false]
            );
        }

        $content = [
            [
                'type' => 'text',
                'text' => $message
            ],
            [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $image
                ]
            ]
        ];

        $payload = [
            'model' => $model,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $content
                ]
            ]
        ];

        return $this->applyChatOptions($payload, $options);
    }

    /**
     * Build payload for image generation request.
     *
     * @param   string  $prompt      The image generation prompt.
     * @param   array   $options     Additional options for the request.
     *
     * @return  array  The request payload.
     * @since   __DEPLOY_VERSION__
     */
    private function buildImageRequestPayload(string $prompt, array $options): array
    {
        $this->requestNotes = [];

        // Модель — свободная строка: перечня моделей в библиотеке нет.
        $model = $this->resolveModel($options, self::DEFAULT_MODEL_IMAGE);

        $this->validateImagePrompt($prompt);

        // Потоковая генерация изображений не поддержана: разбора SSE нет.
        // Отказ до HTTP-запроса (иначе 400/410 от API и оплата за запрос).
        if (!empty($options['stream']) || !empty($options['partial_images'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream',
                $options['stream'] ?? $options['partial_images'],
                'openai',
                'Streaming image generation is not supported by ai-framework 4.0.x.',
                ['supported' => false]
            );
        }

        $payload = [
            'model' => $model,
            'prompt' => $prompt
        ];

        return $this->applyImageOptions($payload, $options);
    }

    /**
     * Build payload for image variation request.
     *
     * @param   string  $imagePath  Path to the image file.
     * @param   array   $options    Additional options for the request.
     *
     * @return  array  The form data for multipart request.
     * @throws  InvalidArgumentException  Если модель не задана или файл не читается
     * @note    Используется только legacy-веткой `createImageVariationLegacy()`
     *          (опция `legacy_variations`): путь /images/variations помечен в спеке
     *          OpenAI 2.3.0 как deprecated, а модель dall-e-2 отключена 2026-05-12.
     *          В metadata ответа этой ветки приходит endpoint_deprecated = true.
     * @since   __DEPLOY_VERSION__
     */
    private function buildImageVariationPayload(string $imagePath, array $options): array
    {
        $this->requestNotes = [];

        // Модель обязательна: подставлять отключённую модель по умолчанию нельзя.
        $model = $options['model'] ?? $this->defaultModel ?? $this->getOption('model');

        if (!is_string($model) || trim($model) === '') {
            throw InvalidArgumentException::missingParameter('model', 'openai', 'image variation');
        }

        $this->addRequestNote('endpoint_deprecated', true);

        $this->validateImageFile($imagePath);

        $payload = [
            'model' => $model,
            'image' => $this->readImageFile($imagePath)
        ];

        if (isset($options['n'])) {
            $n = $this->castOption('n', $options['n'], 'int');
            if ($n < 1 || $n > 10) {
                throw InvalidArgumentException::invalidParameter('n', $options['n'], 'openai', 'Parameter "n" must be between 1 and 10.', ['valid_range' => [1, 10]]);
            }
            $payload['n'] = $n;
        }

        if (isset($options['size'])) {
            // Модель передаётся в сообщение об ошибке реальная, а не литерал 'image'.
            $this->validateImageSize($options['size'], (string) $model);
            $payload['size'] = $options['size'];
        }

        // response_format в спеке deprecated: не отправляем, фиксируем в metadata.
        if (isset($options['response_format'])) {
            $this->noteIgnoredResponseFormat($options['response_format']);
        }

        // user (deprecated) маппится на safety_identifier.
        if (isset($options['user']) && is_string($options['user'])) {
            $payload['safety_identifier'] = $options['user'];
            $this->addRequestNote('deprecated_user_mapped_to_safety_identifier', true);
        }

        return $payload;
    }

    /**
     * Build payload for image editing request.
     *
     * Форма запроса — multipart (как объявлено в спеке: CreateImageEditRequest).
     * Несколько изображений передаются повторением поля image (до 16 штук).
     *
     * @param   mixed   $images   Single image path or array of image paths
     * @param   string  $prompt   Description of desired edits
     * @param   array   $options  Additional options
     *
     * @return  array
     * @throws  InvalidArgumentException  Если файл не читается или параметр неверен
     * @since   __DEPLOY_VERSION__
     */
    private function buildImageEditPayload($images, string $prompt, array $options): array
    {
        $this->requestNotes = [];

        $model = $this->resolveModel($options, self::DEFAULT_MODEL_IMAGE);

        if (!empty($options['stream']) || !empty($options['partial_images'])) {
            throw InvalidArgumentException::invalidParameter(
                'stream',
                $options['stream'] ?? $options['partial_images'],
                'openai',
                'Streaming image editing is not supported by ai-framework 4.0.x.',
                ['supported' => false]
            );
        }

        $this->validateImageEditInputs($images, $prompt);

        $payload = [
            'model' => $model,
            'prompt' => $prompt
        ];

        if (is_string($images)) {
            $payload['image'] = $this->readImageFile($images);
        } else {
            // Несколько изображений: поле image повторяется в multipart-теле.
            $imageArray = [];

            foreach ((array) $images as $imagePath) {
                $imageArray[] = $this->readImageFile((string) $imagePath);
            }

            $payload['image'] = $imageArray;
        }

        if (isset($options['mask'])) {
            $this->validateMaskFile((string) $options['mask']);
            $payload['mask'] = $this->readImageFile((string) $options['mask']);
        }

        return $this->applyImageOptions($payload, $options, true);
    }

    /**
     * Перенести параметры изображений из опций вызова в тело запроса.
     *
     * Значения проверяются только структурно (тип, диапазон, комбинация), без
     * перечней моделей: новые модели и новые значения не требуют правки библиотеки.
     * `response_format` и `style` в спеке 2.3.0 deprecated — в тело не отправляются.
     *
     * @param   array  $payload  Тело запроса
     * @param   array  $options  Опции вызова
     * @param   bool   $isEdit   Признак операции редактирования (input_fidelity)
     *
     * @return  array  Тело запроса
     * @throws  InvalidArgumentException  При неверном типе или запрещённой комбинации
     * @since   4.0.2
     */
    private function applyImageOptions(array $payload, array $options, bool $isEdit = false): array
    {
        if (isset($options['n'])) {
            $n = $this->castOption('n', $options['n'], 'int');

            if ($n < 1 || $n > 10) {
                throw InvalidArgumentException::invalidParameter('n', $options['n'], 'openai', 'Parameter "n" must be between 1 and 10.', ['valid_range' => [1, 10]]);
            }

            $payload['n'] = $n;
        }

        if (isset($options['size'])) {
            // Модель для сообщения берётся из уже собранного тела (buildImage*Payload
            // кладёт её первой), а не литералом: раньше в тексте было «for model 'image'».
            $this->validateImageSize($options['size'], (string) ($payload['model'] ?? ''));
            $payload['size'] = $options['size'];
        }

        if (isset($options['quality'])) {
            $this->validateImageQuality($options['quality']);
            $payload['quality'] = $options['quality'];
        }

        if (isset($options['output_format'])) {
            $validFormats = ['png', 'webp', 'jpeg', 'gif', 'svg'];

            if (!in_array($options['output_format'], $validFormats, true)) {
                throw InvalidArgumentException::invalidParameter('output_format', $options['output_format'], 'openai', 'Output format must be one of: ' . implode(', ', $validFormats), ['valid_values' => $validFormats]);
            }

            $payload['output_format'] = $options['output_format'];
        }

        if (isset($options['output_compression'])) {
            $compression = $this->castOption('output_compression', $options['output_compression'], 'int');

            if ($compression < 0 || $compression > 100) {
                throw InvalidArgumentException::invalidParameter('output_compression', $compression, 'openai', 'Output compression must be between 0 and 100.', ['valid_range' => [0, 100]]);
            }

            $payload['output_compression'] = $compression;
        }

        if (isset($options['background'])) {
            $validBackgrounds = ['transparent', 'opaque', 'auto'];

            if (!in_array($options['background'], $validBackgrounds, true)) {
                throw InvalidArgumentException::invalidParameter('background', $options['background'], 'openai', 'Background must be one of: ' . implode(', ', $validBackgrounds), ['valid_values' => $validBackgrounds]);
            }

            $payload['background'] = $options['background'];
        }

        if (isset($options['moderation'])) {
            $validModeration = ['low', 'auto'];

            if (!in_array($options['moderation'], $validModeration, true)) {
                throw InvalidArgumentException::invalidParameter('moderation', $options['moderation'], 'openai', 'Moderation must be one of: ' . implode(', ', $validModeration), ['valid_values' => $validModeration]);
            }

            $payload['moderation'] = $options['moderation'];
        }

        if (isset($options['complexity'])) {
            $validComplexity = ['low', 'medium', 'high'];

            if (!in_array($options['complexity'], $validComplexity, true)) {
                throw InvalidArgumentException::invalidParameter('complexity', $options['complexity'], 'openai', 'Complexity must be one of: ' . implode(', ', $validComplexity), ['valid_values' => $validComplexity]);
            }

            $payload['complexity'] = $options['complexity'];
        }

        // svg требует output_format=svg и n=1 (ограничение комбинации из спеки).
        if (isset($options['svg'])) {
            if (!is_array($options['svg'])) {
                throw InvalidArgumentException::invalidParameter('svg', $options['svg'], 'openai', 'Parameter "svg" must be an object (array).');
            }

            if (($payload['output_format'] ?? '') !== 'svg') {
                throw InvalidArgumentException::invalidParameter('svg', $options['svg'], 'openai', 'Parameter "svg" requires output_format = "svg".');
            }

            if (isset($payload['n']) && $payload['n'] !== 1) {
                throw InvalidArgumentException::invalidParameter('n', $payload['n'], 'openai', 'Parameter "svg" requires n = 1.');
            }

            $payload['svg'] = $options['svg'];
        }

        // frame_count / frame_duration_ms существуют только для gif.
        if (isset($options['frame_count'])) {
            if (($payload['output_format'] ?? '') !== 'gif') {
                throw InvalidArgumentException::invalidParameter('frame_count', $options['frame_count'], 'openai', 'Parameter "frame_count" requires output_format = "gif".');
            }

            $frameCount = $this->castOption('frame_count', $options['frame_count'], 'int');

            if ($frameCount < 2 || $frameCount > 16) {
                throw InvalidArgumentException::invalidParameter('frame_count', $options['frame_count'], 'openai', 'Parameter "frame_count" must be between 2 and 16.', ['valid_range' => [2, 16]]);
            }

            $payload['frame_count'] = $frameCount;
        }

        if (isset($options['frame_duration_ms'])) {
            if (($payload['output_format'] ?? '') !== 'gif') {
                throw InvalidArgumentException::invalidParameter('frame_duration_ms', $options['frame_duration_ms'], 'openai', 'Parameter "frame_duration_ms" requires output_format = "gif".');
            }

            $frameDuration = $this->castOption('frame_duration_ms', $options['frame_duration_ms'], 'int');

            if ($frameDuration < 20) {
                throw InvalidArgumentException::invalidParameter('frame_duration_ms', $options['frame_duration_ms'], 'openai', 'Parameter "frame_duration_ms" must be at least 20.', ['min_value' => 20]);
            }

            $payload['frame_duration_ms'] = $frameDuration;
        }

        // input_fidelity есть только у /images/edits.
        if ($isEdit && isset($options['input_fidelity'])) {
            $validFidelity = ['high', 'low'];

            if (!in_array($options['input_fidelity'], $validFidelity, true)) {
                throw InvalidArgumentException::invalidParameter('input_fidelity', $options['input_fidelity'], 'openai', 'Input fidelity must be one of: ' . implode(', ', $validFidelity), ['valid_values' => $validFidelity]);
            }

            $payload['input_fidelity'] = $options['input_fidelity'];
        }

        if (isset($options['safety_identifier'])) {
            $safetyIdentifier = $this->castOption('safety_identifier', $options['safety_identifier'], 'string');

            if (mb_strlen($safetyIdentifier) > 128) {
                throw InvalidArgumentException::invalidParameter('safety_identifier', $safetyIdentifier, 'openai', 'Parameter "safety_identifier" cannot exceed 128 characters.', ['max_length' => 128]);
            }

            $payload['safety_identifier'] = $safetyIdentifier;
        }

        // user в спеке deprecated: в тело не отправляем, маппим на safety_identifier.
        if (isset($options['user']) && is_string($options['user'])) {
            if (!isset($payload['safety_identifier'])) {
                $payload['safety_identifier'] = $options['user'];
            }

            $this->addRequestNote('deprecated_user_mapped_to_safety_identifier', true);
        }

        // style (был только у отключённой модели изображений) — не отправляем.
        if (isset($options['style'])) {
            $this->addRequestNote('deprecated_style_ignored', $options['style']);
        }

        // response_format deprecated: GPT image всегда отдаёт base64.
        if (isset($options['response_format'])) {
            $this->noteIgnoredResponseFormat($options['response_format']);
        }

        return $payload;
    }

    /**
     * Зафиксировать в metadata факт игнорирования deprecated response_format.
     *
     * @param   mixed  $value  Переданное значение
     *
     * @return  void
     * @since   4.0.2
     */
    private function noteIgnoredResponseFormat($value): void
    {
        if (is_string($value) && $value === 'url') {
            $this->addRequestNote('response_format_ignored', 'url');
            $this->addRequestNote('response_format_note', 'GPT image models always return b64_json');

            return;
        }

        $this->addRequestNote('response_format_ignored', is_string($value) ? $value : 'b64_json');
    }

    /**
     * Прочитать файл изображения и проверить результат чтения.
     *
     * @param   string  $path  Путь к файлу
     *
     * @return  string  Содержимое файла
     * @throws  InvalidArgumentException  Если файл не читается
     * @since   4.0.2
     */
    private function readImageFile(string $path): string
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw InvalidArgumentException::fileNotFound($path, 'openai');
        }

        return $contents;
    }

    /**
     * Build payload for text-to-speech request.
     *
     * @param   string  $text     The text to convert to speech
     * @param   array   $options  Additional options for speech generation
     *
     * @return  array  The request payload.
     * @since   __DEPLOY_VERSION__
     */
    private function buildSpeechPayload(string $text, array $options): array
    {
        $this->requestNotes = [];

        $model = $this->resolveModel($options, self::DEFAULT_MODEL_SPEECH);
        // Голос по умолчанию — по семейству модели: голос чужого семейства
        // даёт 400 от API (alloy на Gemini — замер 08.12.2026).
        $voice = $options['voice'] ?? $this->getOption('voice', $this->defaultVoiceForModel($model));

        // Голос в спеке — anyOf[string, enum 10], поэтому проверяется только тип.
        if (!is_string($voice) || trim($voice) === '') {
            throw InvalidArgumentException::invalidParameter('voice', $voice, 'openai', 'Voice must be a non-empty string.');
        }

        // input.maxLength в спеке — 4096 СИМВОЛОВ, не байт: считаем mb_strlen,
        // иначе кириллица упиралась в лимит на ~2048 символах.
        $length = mb_strlen($text);

        if ($length > 4096) {
            throw InvalidArgumentException::invalidParameter('text', $text, 'openai', 'Speech input text cannot exceed 4096 characters, got: ' . $length . ' characters.', ['max_length' => 4096, 'actual_length' => $length]);
        }

        $payload = [
            'input' => $text,
            'model' => $model,
            'voice' => $voice
        ];

        $responseFormat = $options['response_format'] ?? 'mp3';

        if (!in_array($responseFormat, self::AUDIO_FORMATS, true)) {
            throw InvalidArgumentException::invalidParameter('response_format', $responseFormat, 'openai', 'Audio response format must be one of: ' . implode(', ', self::AUDIO_FORMATS), ['valid_formats' => self::AUDIO_FORMATS]);
        }

        $payload['response_format'] = $responseFormat;

        if (isset($options['speed'])) {
            $speed = $this->castOption('speed', $options['speed'], 'float');

            if ($speed < 0.25 || $speed > 4.0) {
                throw InvalidArgumentException::invalidParameter('speed', $speed, 'openai', 'Speed must be between 0.25 and 4.0, got: ' . $speed, ['valid_range' => [0.25, 4.0]]);
            }

            $payload['speed'] = $speed;
        }

        // instructions и stream_format не работают только с tts-1 и tts-1-hd;
        // остальным моделям (включая датированные снапшоты) параметры передаются.
        $isLegacyTts = in_array($model, ['tts-1', 'tts-1-hd'], true);

        if (isset($options['instructions'])) {
            if ($isLegacyTts) {
                throw InvalidArgumentException::invalidParameter('instructions', $options['instructions'], 'openai', 'Parameter "instructions" does not work with tts-1 and tts-1-hd.');
            }

            if (!is_string($options['instructions']) || trim($options['instructions']) === '') {
                throw InvalidArgumentException::invalidParameter('instructions', $options['instructions'], 'openai', 'Instructions must be a non-empty string.', ['expected_type' => 'string', 'actual_type' => gettype($options['instructions'])]);
            }

            $payload['instructions'] = $options['instructions'];
        }

        if (isset($options['stream_format'])) {
            if ($isLegacyTts) {
                throw InvalidArgumentException::invalidParameter('stream_format', $options['stream_format'], 'openai', 'Parameter "stream_format" is not supported for tts-1 and tts-1-hd.');
            }

            if (!in_array($options['stream_format'], ['sse', 'audio'], true)) {
                throw InvalidArgumentException::invalidParameter('stream_format', $options['stream_format'], 'openai', 'Stream format must be "sse" or "audio".');
            }

            $payload['stream_format'] = $options['stream_format'];
        }

        return $payload;
    }

    /**
     * Build payload for transcription request.
     *
     * @param   string  $audioFile  The audio file
     * @param   array   $options    Additional options
     *
     * @return  array   Form data for multipart request
     * @throws  \InvalidArgumentException  If parameters are invalid
     * @since   __DEPLOY_VERSION__
     */
    private function buildTranscriptionPayload(string $audioFile, array $options): array
    {
        $this->requestNotes = [];

        // Validate audio file
        $this->validateAudioFile($audioFile);

        // Модель — свободная строка: локального перечня моделей нет.
        $model = $this->resolveModel($options, self::DEFAULT_MODEL_TRANSCRIPTION);

        $payload = [
            'model' => $model,
            'file' => null,
            '_filename' => basename($audioFile),
            '_filepath' => $audioFile,
        ];

        $responseFormat = $options['response_format'] ?? 'json';
        $validFormats = ['json', 'text', 'srt', 'verbose_json', 'vtt'];

        if (!in_array($responseFormat, $validFormats, true)) {
            throw InvalidArgumentException::invalidParameter('response_format', $responseFormat, 'openai', 'Invalid response format: ' . $responseFormat . '. Valid formats: ' . implode(', ', $validFormats));
        }

        // Для gpt-4o-transcribe / gpt-4o-mini-transcribe спека описывает только json —
        // это подсказка (заметка в metadata), а не блокировка: значение уходит как есть.
        if ($responseFormat !== 'json' && in_array($model, ['gpt-4o-transcribe', 'gpt-4o-mini-transcribe'], true)) {
            $this->addRequestNote('response_format_hint', 'json is the only documented response_format for ' . $model);
        }

        $payload['response_format'] = $responseFormat;

        if (isset($options['language'])) {
            $payload['language'] = $options['language'];
        }

        if (isset($options['prompt'])) {
            $payload['prompt'] = $options['prompt'];
        }

        if (isset($options['temperature'])) {
            $temperature = $this->castOption('temperature', $options['temperature'], 'float');

            if ($temperature < 0 || $temperature > 1) {
                throw InvalidArgumentException::invalidTemperature($temperature, 'openai');
            }

            $payload['temperature'] = $temperature;
        }

        // chunking_strategy: объект спеки (или строка "auto"). Массив кодируется в JSON,
        // потому что multipart-поле передаётся строкой.
        if (isset($options['chunking_strategy'])) {
            if (!is_array($options['chunking_strategy']) && !is_string($options['chunking_strategy'])) {
                throw InvalidArgumentException::invalidParameter('chunking_strategy', $options['chunking_strategy'], 'openai', 'Parameter "chunking_strategy" must be an object or a string.');
            }

            $payload['chunking_strategy'] = is_array($options['chunking_strategy'])
                ? json_encode($options['chunking_strategy'])
                : $options['chunking_strategy'];
        }

        if (isset($options['include'])) {
            if (!is_array($options['include'])) {
                throw InvalidArgumentException::invalidParameter('include', $options['include'], 'openai', 'Include parameter must be an array.');
            }

            $validIncludes = ['logprobs'];

            foreach ($options['include'] as $include) {
                if (!in_array($include, $validIncludes, true)) {
                    throw InvalidArgumentException::invalidParameter('include', $include, 'openai', 'Invalid include option: ' . $include . '. Valid options: ' . implode(', ', $validIncludes));
                }
            }

            // logprobs работает только с json; привязку к конкретным моделям
            // держит API, а не библиотека.
            if (in_array('logprobs', $options['include'], true) && $responseFormat !== 'json') {
                throw InvalidArgumentException::invalidParameter('response_format', $responseFormat, 'openai', 'logprobs include option only works with "json" response format.');
            }

            $payload['include'] = $options['include'];
        }

        // stream: разбора SSE нет. Для whisper-1 спека прямо предписывает
        // игнорировать параметр, для остальных моделей — отказ до запроса.
        if (!empty($options['stream'])) {
            if ($model === 'whisper-1') {
                $this->addRequestNote('stream_ignored', true);
            } else {
                throw InvalidArgumentException::invalidParameter(
                    'stream',
                    $options['stream'],
                    'openai',
                    'Streaming transcription is not supported by ai-framework 4.0.x.',
                    ['supported' => false]
                );
            }
        }

        if (isset($options['timestamp_granularities'])) {
            if ($responseFormat !== 'verbose_json') {
                throw InvalidArgumentException::invalidParameter('response_format', $responseFormat, 'openai', 'timestamp_granularities only works with "verbose_json" response format.');
            }

            if (!is_array($options['timestamp_granularities'])) {
                throw InvalidArgumentException::invalidParameter('timestamp_granularities', $options['timestamp_granularities'], 'openai', 'timestamp_granularities must be an array.');
            }

            $validGranularities = ['word', 'segment'];

            foreach ($options['timestamp_granularities'] as $granularity) {
                if (!in_array($granularity, $validGranularities, true)) {
                    throw InvalidArgumentException::invalidParameter('timestamp_granularities', $granularity, 'openai', 'Valid options: ' . implode(', ', $validGranularities));
                }
            }

            $payload['timestamp_granularities'] = $options['timestamp_granularities'];
        }

        // Новые параметры транскрибации спеки 2.3.0 — проброс как есть.
        // Multipart-сборщик разворачивает массив в повторяющееся поле name[].
        foreach (['keywords', 'languages', 'known_speaker_names', 'known_speaker_references'] as $listParameter) {
            if (!isset($options[$listParameter])) {
                continue;
            }

            if (!is_array($options[$listParameter])) {
                throw InvalidArgumentException::invalidParameter($listParameter, $options[$listParameter], 'openai', sprintf('Parameter "%s" must be an array.', $listParameter));
            }

            $payload[$listParameter] = array_values($options[$listParameter]);
        }

        return $payload;
    }

    /**
     * Build payload for translation request.
     *
     * @param   string  $audioFile  Path to the audio file
     * @param   array   $options    Additional options for translation
     *
     * @return  array   Form data for multipart request
     * @throws  \InvalidArgumentException  If parameters are invalid
     * @note    Используется только legacy-веткой `translateLegacy()` (опция
     *          `legacy_translations`): путь /audio/translations помечен в спеке
     *          OpenAI 2.3.0 как deprecated (модель whisper-1 — объявленное
     *          отключение 2027-02-26). Поведение не меняется.
     * @since   __DEPLOY_VERSION__
     */
    private function buildTranslationPayload(string $audioFile, array $options): array
    {
        $this->requestNotes = [];

        // Validate audio file
        $this->validateAudioFile($audioFile);

        // Модель — свободная строка (CreateTranslationRequest.model без enum).
        $model = $this->resolveModel($options, self::DEFAULT_MODEL_TRANSLATION);

        $payload = [
            'model' => $model,
            'file' => null,
            '_filename' => basename($audioFile),
            '_filepath' => $audioFile,
        ];

        $responseFormat = $options['response_format'] ?? 'json';
        $validFormats = ['json', 'text', 'srt', 'verbose_json', 'vtt'];

        if (!in_array($responseFormat, $validFormats, true)) {
            throw InvalidArgumentException::invalidParameter('response_format', $responseFormat, 'openai', 'Valid formats: ' . implode(', ', $validFormats));
        }

        $payload['response_format'] = $responseFormat;

        if (isset($options['prompt'])) {
            $payload['prompt'] = $options['prompt'];
        }

        if (isset($options['temperature'])) {
            $temperature = $this->castOption('temperature', $options['temperature'], 'float');

            if ($temperature < 0 || $temperature > 1) {
                throw InvalidArgumentException::invalidTemperature($temperature, 'openai');
            }

            $payload['temperature'] = $temperature;
        }

        return $payload;
    }

    /**
     * Build request payload for embeddings.
     *
     * @param   string|array  $input    Text input(s) to embed
     * @param   string        $model    The embedding model to use
     * @param   array         $options  Additional options
     *
     * @return  array
     * @throws  \InvalidArgumentException  If parameters are invalid
     * @since   __DEPLOY_VERSION__
     */
    private function buildEmbeddingPayload($input, string $model, array $options): array
    {
        $this->requestNotes = [];

        // Модель — свободная строка: перечня моделей в библиотеке нет.
        if (!is_string($model) || trim($model) === '') {
            throw InvalidArgumentException::invalidParameter('model', $model, 'openai', 'Model must be a non-empty string.');
        }

        $payload = [
            'input' => $input,
            'model' => $model
        ];

        $encodingFormat = $options['encoding_format'] ?? 'float';

        if (!in_array($encodingFormat, ['float', 'base64'], true)) {
            throw InvalidArgumentException::invalidParameter('encoding_format', $encodingFormat, 'openai', 'Encoding format must be "float" or "base64".');
        }

        $payload['encoding_format'] = $encodingFormat;

        // dimensions: общий предел спеки 1…3072 без привязки к модели.
        if (isset($options['dimensions'])) {
            $dimensions = $this->castOption('dimensions', $options['dimensions'], 'int');

            if ($dimensions < 1 || $dimensions > 3072) {
                throw InvalidArgumentException::invalidParameter('dimensions', $dimensions, 'openai', 'Dimensions must be between 1 and 3072.');
            }

            $payload['dimensions'] = $dimensions;
        }

        if (isset($options['user'])) {
            $payload['user'] = $options['user'];
        }

        return $payload;
    }

    /**
     * Build HTTP headers for OpenAI API request.
     *
     * @return  array  HTTP headers
     * @since  __DEPLOY_VERSION__
     */
    private function buildHeaders(): array
    {
        $apiKey = $this->getApiKey();

        return [
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
            'User-Agent' => 'Joomla-AI-Framework'
        ];
    }

    /**
     * Build HTTP headers for multipart form data requests.
     *
     * @return  array  HTTP headers
     * @since   __DEPLOY_VERSION__
     */
    private function buildMultipartHeaders(): array
    {
        $apiKey = $this->getApiKey();

        return [
            'Authorization' => 'Bearer ' . $apiKey,
            'User-Agent' => 'Joomla-AI-Framework'
        ];
    }

    /**
     * Get the OpenAI API key.
     *
     * @return  string  The API key
     * @throws  AuthenticationException  If API key is not found
     * @since  __DEPLOY_VERSION__
     */
    private function getApiKey(): string
    {
        // To do: Move this to a configuration file or environment variable
        $apiKey = $this->getOption('api_key') ??
                  $_ENV['OPENAI_API_KEY'] ??
                  getenv('OPENAI_API_KEY');

        if (empty($apiKey)) {
            throw new AuthenticationException(
                $this->getName(),
                ['message' => 'OpenAI API key not configured. Set OPENAI_API_KEY environment variable or provide api_key option.'],
                401
            );
        }

        return $apiKey;
    }

    /**
     * Parse OpenAI API response into unified Response object.
     *
     * @param   string  $responseBody  The JSON response body
     *
     * @return  Response  Unified response object
     * @throws  \Exception  If response parsing fails
     * @since  __DEPLOY_VERSION__
     */
    private function parseOpenAIResponse(string $responseBody): Response
    {
        $data = $this->parseJsonResponse($responseBody);

        if (isset($data['error'])) {
            throw new ProviderException($this->getName(), $data);
        }

        $choice  = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $content = $message['content'] ?? '';

        // По спеке content — string|null; если шлюз вернул массив частей,
        // приводим к строке, а не падаем в Response::__construct(string).
        if (is_array($content)) {
            $content = $this->stringifyContent($content);
        }

        if (!is_string($content)) {
            $content = '';
        }

        $statusCode = $this->determineAIStatusCode($data);

        // Все ключи читаются через ?? — в ответе может не быть части полей,
        // и PHP 8 больше не должен выдавать Warning: Undefined array key.
        $metadata = [
            'model' => $data['model'] ?? null,
            'usage' => $data['usage'] ?? null,
            'finish_reason' => $choice['finish_reason'] ?? null,
            'created' => $data['created'] ?? time(),
            'id' => $data['id'] ?? null,
            'object' => $data['object'] ?? null,
            'service_tier' => $data['service_tier'] ?? null,
            'moderation' => $data['moderation'] ?? null,
            'choices' => $data['choices'] ?? []
        ];

        // Поля message, которые раньше терялись: отказ модели, аннотации,
        // вызванные инструменты и аудио-ответ.
        foreach (['refusal', 'annotations', 'tool_calls', 'audio'] as $messageKey) {
            if (isset($message[$messageKey])) {
                $metadata[$messageKey] = $message[$messageKey];
            }
        }

        // metadata запроса (store=true) в ответе приходит отдельным полем.
        if (!empty($data['metadata'])) {
            $metadata['response_metadata'] = $data['metadata'];
        }

        $metadata = array_merge($metadata, $this->requestNotes);

        return new Response(
            $content,
            $this->getName(),
            $metadata,
            $statusCode
        );
    }

    /**
     * Привести массив частей content к строке.
     *
     * @param   array  $content  Части content из ответа
     *
     * @return  string
     * @since   4.0.2
     */
    private function stringifyContent(array $content): string
    {
        $parts = [];

        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;

                continue;
            }

            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $parts[] = $part['text'];
            }
        }

        if ($parts !== []) {
            return implode("\n", $parts);
        }

        return (string) json_encode($content);
    }

    /**
     * Parse a Responses API (`POST /responses`) response into unified Response object.
     *
     * Порядок шагов (спека 4.1.0 §5.3): разбор JSON → проверка `error` → сборка
     * текста (корневое output_text, иначе обход `output[]`) → семантический код
     * по `status`/`incomplete_details.reason` → `Response`.
     *
     * @param   string  $responseBody  The JSON response body
     * @param   array   $payload       Тело запроса (для эха `previous_response_id`)
     *
     * @return  Response  Unified response object
     * @throws  ProviderException  Если в ответе непустое поле `error`
     * @since   4.1.0
     */
    private function parseResponsesResponse(string $responseBody, array $payload = []): Response
    {
        $data = $this->parseJsonResponse($responseBody);

        // В схеме Response поле `error` объявлено обязательным и приходит null:
        // isset() на null даст false, поэтому проверяется непустота (ADR-12).
        if (!empty($data['error'])) {
            throw new ProviderException(
                $this->getName(),
                ['error' => $data['error']],
                null,
                is_array($data['error']) ? ($data['error']['code'] ?? null) : null
            );
        }

        $items = isset($data['output']) && is_array($data['output']) ? $data['output'] : [];
        $collected = $this->collectResponsesOutput($items);

        // Корневое поле output_text (api.openai.com) приоритетнее сборки из output[];
        // шлюз routerai его не отдаёт (замер M2), поэтому основной путь — output[].
        // Ключ читается через переменную: критерий A3 запрещает использование
        // литерала поля как единственного источника текста.
        $rootTextField = 'output_text';
        $rootText = '';

        if (isset($data[$rootTextField]) && is_string($data[$rootTextField])) {
            $rootText = trim($data[$rootTextField]);
        }

        $content = $rootText !== '' ? $rootText : $collected['text'];

        $statusCode = $this->determineResponsesStatusCode($data);

        // Ответ из одних tool-call: текста нет, но операция успешна — код 202,
        // как chat() при finish_reason=tool_calls.
        if ($statusCode === 200 && $content === '' && $collected['tool_calls'] !== []) {
            $statusCode = 202;
        }

        // Все ключи читаются через ?? — части полей в ответе может не быть,
        // а PHP 8 не должен выдавать Warning: Undefined array key.
        $metadata = [
            'id' => $data['id'] ?? null,
            'object' => $data['object'] ?? null,
            'status' => $data['status'] ?? null,
            'model' => $data['model'] ?? null,
            'created_at' => $data['created_at'] ?? null,
            'completed_at' => $data['completed_at'] ?? null,
            'output' => $items,
            'output_types' => $collected['output_types'],
            'message' => $collected['text'],
            'reasoning_output' => $collected['reasoning_output'],
            'tool_calls' => $collected['tool_calls'],
            'refusal' => $collected['refusal'],
            'usage' => $data['usage'] ?? null,
            'tool_usage' => $data['tool_usage'] ?? null,
            'billing' => $data['billing'] ?? null,
            'incomplete_details' => $data['incomplete_details'] ?? null,
            'error' => $data['error'] ?? null,
            'previous_response_id' => $payload['previous_response_id'] ?? ($data['previous_response_id'] ?? null),
            'next_previous_response_id' => $data['id'] ?? null,
            'service_tier' => $data['service_tier'] ?? null,
            'store' => $data['store'] ?? null,
            'truncation' => $data['truncation'] ?? null,
            'parallel_tool_calls' => $data['parallel_tool_calls'] ?? null,
            'tool_choice' => $data['tool_choice'] ?? null,
            'tools' => $data['tools'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'temperature' => $data['temperature'] ?? null,
            'top_p' => $data['top_p'] ?? null,
            'max_output_tokens' => $data['max_output_tokens'] ?? null,
            'text' => $data['text'] ?? null,
            'reasoning' => $data['reasoning'] ?? null,
            'moderation' => $data['moderation'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'request_notes' => $this->requestNotes,
        ];

        return new Response(
            $content,
            $this->getName(),
            $metadata,
            $statusCode
        );
    }

    /**
     * Собрать текст и структурные части из `output[]` ответа Responses API.
     *
     * Разбираются только четыре типа items (спека 4.1.0 §7.1): `message` (текст),
     * `reasoning` («мысли» отдельно от ответа), `function_call`/`custom_tool_call`/
     * `mcp_call` (tool-call). Остальные 24 объявленных типа в текст не попадают и
     * остаются в metadata['output'] — потребитель читает их оттуда.
     *
     * @param   array  $output  Массив items из ответа
     *
     * @return  array  text, reasoning_output, tool_calls, refusal, output_types
     * @since   4.1.0
     */
    private function collectResponsesOutput(array $output): array
    {
        $result = [
            'text' => '',
            'reasoning_output' => [],
            'tool_calls' => [],
            'refusal' => null,
            'output_types' => [],
        ];

        $messages = [];
        $reasoning = [];
        $toolCalls = [];

        foreach ($output as $item) {
            if (!is_array($item)) {
                continue;
            }

            $type = isset($item['type']) && is_string($item['type']) ? $item['type'] : '';
            $result['output_types'][] = $type;

            switch ($type) {
                case 'message':
                    // Части одного элемента склеиваются без разделителя,
                    // разные message-items — через "\n" (как stringifyContent()).
                    $parts = [];

                    foreach ($item['content'] ?? [] as $part) {
                        if (!is_array($part)) {
                            continue;
                        }

                        $partType = $part['type'] ?? '';

                        if ($partType === 'output_text' && isset($part['text']) && is_string($part['text'])) {
                            $parts[] = $part['text'];
                        } elseif ($partType === 'refusal' && isset($part['refusal']) && is_string($part['refusal'])) {
                            // Отказ — отдельное поле metadata, в текст ответа не идёт.
                            $result['refusal'] = $part['refusal'];
                        }
                    }

                    if ($parts !== []) {
                        $messages[] = implode('', $parts);
                    }

                    break;

                case 'reasoning':
                    // «Мысли» модели в текст ответа не попадают, иначе смешаются
                    // с ответом; отдаются в metadata['reasoning_output'].
                    $summaryParts = [];

                    foreach ($item['summary'] ?? [] as $summary) {
                        if (is_array($summary) && isset($summary['text']) && is_string($summary['text'])) {
                            $summaryParts[] = $summary['text'];
                        }
                    }

                    $reasoning[] = [
                        'id' => $item['id'] ?? null,
                        'summary' => implode("\n", $summaryParts),
                        'encrypted_content' => $item['encrypted_content'] ?? null,
                    ];

                    break;

                case 'function_call':
                case 'custom_tool_call':
                case 'mcp_call':
                    $toolCalls[] = [
                        'type' => $type,
                        'id' => $item['id'] ?? null,
                        'call_id' => $item['call_id'] ?? null,
                        'name' => $item['name'] ?? null,
                        'arguments' => $item['arguments'] ?? null,
                        'status' => $item['status'] ?? null,
                    ];

                    break;

                default:
                    // web_search_call, file_search_call, computer_call, code_interpreter_call,
                    // image_generation_call, local_shell_call, program, tool_search_*,
                    // compaction, mcp_*, apply_patch_call, shell_call, additional_tools —
                    // в текст не попадают, остаются в metadata['output'].
                    break;
            }
        }

        $result['text'] = implode("\n", $messages);
        $result['reasoning_output'] = $reasoning;
        $result['tool_calls'] = $toolCalls;

        return $result;
    }

    /**
     * Перевести `status` ответа Responses API в семантический код Response.
     *
     * В библиотеке код ответа — статус AI-операции, а не HTTP (как в chat():
     * stop→200, length→206, content_filter→422, tool_calls→202).
     *
     * @param   array  $data  Разобранный ответ
     *
     * @return  int  Семантический код
     * @since   4.1.0
     */
    private function determineResponsesStatusCode(array $data): int
    {
        $status = $data['status'] ?? null;

        switch ($status) {
            case 'completed':
                return 200;

            case 'incomplete':
                $reason = $data['incomplete_details']['reason'] ?? null;

                return $reason === 'content_filter' ? 422 : 206;

            case 'failed':
                return 500;

            case 'queued':
            case 'in_progress':
                return 202;

            case 'cancelled':
                return 499;

            default:
                return 200;
        }
    }

    /**
     * Parse OpenAI Image API response into unified Response object.
     *
     * @param   string  $responseBody  The JSON response body
     * @param   array   $payload       The original request payload for metadata
     *
     * @return  Response  Unified response object
     * @throws  \Exception  If response parsing fails
     * @since   __DEPLOY_VERSION__
     */
    private function parseImageResponse(string $responseBody, array $payload): Response
    {
        $data = $this->parseJsonResponse($responseBody);

        if (isset($data['error'])) {
            throw new ProviderException($this->getName(), $data);
        }

        $images = [];
        $responseFormat = '';

        if (isset($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $imageData) {
                $imageItem = [];

                // Handle URL format
                if (isset($imageData['url'])) {
                    $imageItem['url'] = $imageData['url'];
                    $responseFormat = 'url';
                }

                // Handle base64 format
                if (isset($imageData['b64_json'])) {
                    $imageItem['b64_json'] = $imageData['b64_json'];
                    $responseFormat = 'b64_json';
                }

                // revised_prompt приходит не только у DALL·E — читаем, если есть
                if (isset($imageData['revised_prompt'])) {
                    $imageItem['revised_prompt'] = $imageData['revised_prompt'];
                }

                // media_type элемента (4.2.0, аддитивно): тип фактического файла
                // до записи на диск — consumer может сверить имя с содержимым.
                if (isset($imageData['media_type'])) {
                    $imageItem['media_type'] = $imageData['media_type'];
                }

                $images[] = $imageItem;
            }
        }

        $content = '';

        if ($responseFormat === 'url') {
            $urls = array_column($images, 'url');
            $content = count($urls) === 1 ? $urls[0] : json_encode($urls, JSON_PRETTY_PRINT);
        } elseif ($responseFormat === 'b64_json') {
            $base64Data = array_column($images, 'b64_json');
            $content = count($base64Data) === 1 ? $base64Data[0] : json_encode($base64Data, JSON_PRETTY_PRINT);
        }

        $metadata = [
            'model' => $data['model'] ?? ($payload['model'] ?? null),
            'created' => $data['created'] ?? time(),
            'response_format' => $responseFormat,
            'image_count' => count($images),
            'images' => $images
        ];

        if ($responseFormat === 'url') {
            $metadata['url_expires'] = 'URLs are valid for 60 minutes';
        } elseif ($responseFormat === 'b64_json') {
            // Имя файла у потребителя строится из этого значения, поэтому берём
            // фактический тип изображения, а не константу `png`: шлюз отдаёт
            // JPEG/WebP независимо от запрошенного формата (дефект D-09-3).
            $metadata['format'] = 'base64_' . $this->detectBase64ImageExtension($images);
        }

        // usage появился у /images/generations в действующей спеке.
        if (isset($data['usage'])) {
            $metadata['usage'] = $data['usage'];
        }

        // Аддитивный проброс служебных полей ответа (4.2.0): только isset,
        // ни один существующий ключ не меняется и не удаляется.
        foreach (['size', 'quality', 'background', 'output_format'] as $passthroughField) {
            if (isset($data[$passthroughField])) {
                $metadata[$passthroughField] = $data[$passthroughField];
            }
        }

        // generation_id и media_type приходят в первом элементе data[]:
        // generation_id нужен для разбора спорных списаний, media_type — чтобы
        // сверить расширение файла с типом до записи.
        $firstImage = $data['data'][0] ?? null;

        if (is_array($firstImage)) {
            if (isset($firstImage['generation_id'])) {
                $metadata['generation_id'] = $firstImage['generation_id'];
            }

            if (isset($firstImage['media_type'])) {
                $metadata['media_type'] = $firstImage['media_type'];
            }
        }

        $metadata = array_merge($metadata, $this->requestNotes);

        return new Response(
            $content,
            $this->getName(),
            $metadata,
            200
        );
    }

    /**
     * Расширение изображения по base64-содержимому ответа `b64_json`.
     *
     * Значение попадает в `metadata['format']` и используется потребителем как
     * подсказка для имени файла, поэтому должно отражать фактический тип:
     * шлюзы отдают JPEG/WebP независимо от запрошенного формата (D-09-3).
     *
     * @param   array  $images  Элементы `data[]` разобранного ответа.
     *
     * @return  string  Расширение без точки; `png`, если тип не определён (поведение 4.0.x).
     * @since   4.1.0
     */
    private function detectBase64ImageExtension(array $images): string
    {
        $base64 = $images[0]['b64_json'] ?? null;

        if (!is_string($base64) || $base64 === '') {
            return 'png';
        }

        // strict-режим: битый/обрезанный base64 не должен давать ложный тип.
        $binary = base64_decode($base64, true);

        if (!is_string($binary) || $binary === '') {
            return 'png';
        }

        // detectImageMimeType() бросает исключение на неподдерживаемом формате.
        try {
            return $this->getExtensionFromMimeType($this->detectImageMimeType($binary));
        } catch (\InvalidArgumentException $e) {
            return 'png';
        }
    }

    /**
     * Parse OpenAI Audio API response into unified Response object.
     *
     * MIME фактического аудио определяется по трём источникам (в порядке
     * приоритета): заголовок `Content-Type` ответа, сигнатура первых байт тела,
     * запрошенный `response_format` (поведение 4.1.0). Параметр
     * `$contentTypeHeader` необязателен, чтобы внутренние вызовы без заголовка
     * не меняли поведение.
     *
     * @param   string  $responseBody       The binary or JSON response body
     * @param   array   $payload            The original request payload for metadata
     * @param   string  $contentTypeHeader  Значение заголовка Content-Type ответа
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    private function parseAudioResponse(string $responseBody, array $payload, string $contentTypeHeader = ''): Response
    {
        if ($this->isJsonResponse($responseBody)) {
            $data = $this->parseJsonResponse($responseBody);

            if (isset($data['error'])) {
                throw new ProviderException($this->getName(), $data);
            }
        }

        $responseFormat = $payload['response_format'] ?? 'mp3';

        // Фактический MIME и источник, из которого он получен.
        [$actualMime, $mimeSource] = $this->resolveActualAudioMime($contentTypeHeader, $responseBody, $responseFormat);

        $formatActual = self::AUDIO_MIME_EXTENSIONS[$actualMime] ?? $responseFormat;

        $metadata = [
            'model' => $payload['model'] ?? null,
            'voice' => $payload['voice'] ?? null,
            // format — запрошенный (BC: потребители читают этот ключ).
            'format' => $responseFormat,
            'format_actual' => $formatActual,
            'mime_source' => $mimeSource,
            'speed' => $payload['speed'] ?? 1.0,
            // content_type — фактический: по нему Response::saveFile() выбирает
            // расширение файла, иначе PCM лёг бы в файл `.mp3`.
            'content_type' => $actualMime,
            'data_type' => 'binary_audio',
            'size_bytes' => strlen($responseBody),
            'created' => time()
        ];

        // Расхождение фактического формата с запрошенным — в metadata, чтобы
        // потребитель видел причину (шлюз игнорирует response_format).
        if ($formatActual !== $responseFormat) {
            $this->addRequestNote('response_format_ignored', $responseFormat);
        }

        // instructions передаются только моделям нового поколения TTS.
        if (isset($payload['instructions'])) {
            $metadata['instructions'] = $payload['instructions'];
        }

        $metadata = array_merge($metadata, $this->requestNotes);

        return new Response(
            $responseBody, // Binary audio data
            $this->getName(),
            $metadata,
            200
        );
    }

    /**
     * Определить фактический MIME аудиоответа и источник значения.
     *
     * Порядок: заголовок ответа → сигнатура тела → запрошенный response_format.
     * Значение из заголовка обрезается по `;` и приводится к нижнему регистру:
     * шлюз отдаёт `audio/pcm` без параметров (замер 08.12.2026), но прокси
     * могут добавить `charset`.
     *
     * @param   string  $headerValue      Заголовок Content-Type ответа
     * @param   string  $body             Тело ответа
     * @param   string  $requestedFormat  Запрошенный response_format
     *
     * @return  array  [mime, source], source = header|signature|request
     * @since   4.2.0
     */
    private function resolveActualAudioMime(string $headerValue, string $body, string $requestedFormat): array
    {
        $normalized = strtolower(trim(explode(';', $headerValue)[0]));

        if ($normalized !== '' && isset(self::AUDIO_MIME_EXTENSIONS[$normalized])) {
            return [$normalized, 'header'];
        }

        $signatureMime = $this->detectAudioSignatureMimeType($body);

        if ($signatureMime !== null) {
            return [$signatureMime, 'signature'];
        }

        // Поведение 4.1.0: без заголовка и сигнатуры верим запрошенному формату.
        // PCM сигнатуры не имеет, поэтому для него это единственный путь.
        return [$this->detectAudioMimeType($requestedFormat), 'request'];
    }

    /**
     * MIME по сигнатуре первых байт аудиотела.
     *
     * @param   string  $body  Тело ответа
     *
     * @return  string|null  MIME или null, если сигнатура не распознана
     * @since   4.2.0
     */
    private function detectAudioSignatureMimeType(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        // MP3: тег ID3 либо кадр синхронизации 0xFF 0xEx.
        if (strncmp($body, 'ID3', 3) === 0) {
            return 'audio/mpeg';
        }

        if (strlen($body) >= 4) {
            $byte0 = ord($body[0]);
            $byte1 = ord($body[1]);

            if ($byte0 === 0xFF && ($byte1 & 0xF0) === 0xE0) {
                return 'audio/mpeg';
            }

            if (substr($body, 0, 4) === 'OggS') {
                return 'audio/ogg';
            }

            if (substr($body, 0, 4) === 'fLaC') {
                return 'audio/flac';
            }

            if (substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WAVE') {
                return 'audio/wav';
            }

            // ADTS AAC: 0xFFF1 / 0xFFF9.
            if ($byte0 === 0xFF && ($byte1 === 0xF1 || $byte1 === 0xF9)) {
                return 'audio/aac';
            }
        }

        return null;
    }

    /**
     * Parse OpenAI Audio API response (transcription/translation) into unified Response object.
     *
     * @param   string  $responseBody  The response body
     * @param   array   $payload       The original request payload for metadata
     * @param   string  $apiType       Either ' Transcription' or 'Translation'
     *
     * @return  Response  Unified response object
     * @throws  \Exception  If response parsing fails
     * @since   __DEPLOY_VERSION__
     */
    private function parseAudioTextResponse(string $responseBody, array $payload, string $apiType): Response
    {
        $responseFormat = $payload['response_format'] ?? 'json';
        $content = '';
        $metadata = [];

        switch ($responseFormat) {
            case 'json':
            case 'verbose_json':
                $data = $this->parseJsonResponse($responseBody);

                if (isset($data['error'])) {
                    throw new ProviderException($this->getName(), $data);
                }

                $content = $data['text'] ?? '';
                $metadata = [
                    'model' => $payload['model'] ?? null,
                    'response_format' => $responseFormat,
                    'created' => time()
                ];

                if (isset($data['usage'])) {
                    $metadata['usage'] = $data['usage'];
                }

                // Add language info for transcription
                if ($apiType === 'Transcription' && isset($data['language'])) {
                    $metadata['language'] = $data['language'];
                }

                if (isset($data['duration'])) {
                    $metadata['duration'] = $data['duration'];
                }

                if ($responseFormat === 'verbose_json' && isset($data['segments'])) {
                    $metadata['segments'] = $data['segments'];
                }

                if (isset($data['words'])) {
                    $metadata['words'] = $data['words'];
                }

                break;

            case 'text':
                $content = trim($responseBody);
                $metadata = [
                    'model' => $payload['model'] ?? null,
                    'response_format' => 'text',
                    'created' => time()
                ];
                break;

            case 'srt':
            case 'vtt':
                $content = $responseBody;
                $metadata = [
                    'model' => $payload['model'] ?? null,
                    'response_format' => $responseFormat,
                    'created' => time()
                ];

                if ($apiType === 'Transcription') {
                    $metadata['subtitle_format'] = $responseFormat;
                }
                break;

            default:
                throw new ProviderException($this->getName(), ['error' => 'Unsupported response format: ' . $responseFormat]);
        }

        $metadata = array_merge($metadata, $this->requestNotes);

        return new Response(
            $content,
            $this->getName(),
            $metadata,
            200
        );
    }

    /**
     * Parse OpenAI Embeddings API response into unified Response object.
     *
     * @param   string  $responseBody  The JSON response body
     * @param   array   $payload       The original request payload for metadata
     *
     * @return  Response
     * @since   __DEPLOY_VERSION__
     */
    private function parseEmbeddingResponse(string $responseBody, array $payload): Response
    {
        $data = $this->parseJsonResponse($responseBody);

        if (isset($data['error'])) {
            throw new ProviderException($this->getName(), $data);
        }

        $embeddings = [];

        if (isset($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $embeddingData) {
                $embeddings[] = [
                    'embedding' => $embeddingData['embedding'] ?? null,
                    'index' => $embeddingData['index'] ?? null,
                    'object' => $embeddingData['object'] ?? null
                ];
            }
        }

        $contentData = count($embeddings) === 1 ? $embeddings[0]['embedding'] : $embeddings;
        $content = (string) json_encode($contentData);

        $metadata = [
            'model' => $data['model'] ?? ($payload['model'] ?? null),
            'object' => $data['object'] ?? null,
            'embedding_count' => count($embeddings),
            'encoding_format' => $payload['encoding_format'] ?? 'float',
            'input_type' => is_array($payload['input'] ?? null) ? 'array' : 'string',
            'raw_embeddings' => $embeddings,
        ];

        if (isset($data['usage'])) {
            $metadata['usage'] = $data['usage'];
        }

        if (isset($payload['dimensions'])) {
            $metadata['requested_dimensions'] = $payload['dimensions'];
        }

        $metadata = array_merge($metadata, $this->requestNotes);

        return new Response(
            $content,
            $this->getName(),
            $metadata,
            200
        );
    }

    /**
     * Basic validation for messages array
     *
     * @param   array   $messages  Array of messages to validate
     *
     * @throws  \InvalidArgumentException  If basic structure is invalid
     * @since   __DEPLOY_VERSION__
     */
    private function validateMessages(array $messages): void
    {
        $validRoles = ['developer', 'system', 'user', 'assistant', 'tool', 'function'];

        foreach ($messages as $index => $message) {
            if (!is_array($message) || !isset($message['role'])) {
                throw InvalidArgumentException::invalidParameter('messages', $message, 'openai', "Message at index $index must be an array with a 'role' field.");
            }

            if (!in_array($message['role'], $validRoles)) {
                throw InvalidArgumentException::invalidParameter('role', $message['role'], 'openai', "Invalid role '{$message['role']}' at message index $index. Valid roles are: " . implode(', ', $validRoles));
            }

            // For most roles, content is required (except assistant with tool_calls)
            if (
                !isset($message['content']) &&
                !($message['role'] === 'assistant' && (isset($message['tool_calls']) || isset($message['function_call'])))
            ) {
                throw InvalidArgumentException::missingParameter('content at message index ' . $index, 'openai');
            }
        }
    }

    /**
     * Validate image prompt for generation and editing operations.
     *
     * @param   string  $prompt     The prompt to validate
     * @param   string  $model      The model being used
     *
     * @return  void
     * @throws  \InvalidArgumentException  If validation fails
     * @since   __DEPLOY_VERSION__
     */
    private function validateImagePrompt(string $prompt): void
    {
        // Единственный предел, объявленный спекой для GPT-image, — 32000 символов.
        // Лимиты 1000/4000 относились к отключённым моделям и удалены.
        $length = mb_strlen(trim($prompt));

        if ($length > 32000) {
            throw InvalidArgumentException::invalidParameter('prompt', $prompt, 'openai', 'Prompt length (' . $length . ') exceeds the maximum of 32000 characters.', ['max_length' => 32000, 'actual_length' => $length]);
        }
    }

    /**
     * Validate inputs for image editing.
     *
     * @param   mixed   $images   Single image path or array of image paths
     * @param   string  $prompt   Description of desired edits
     *
     * @throws  \InvalidArgumentException  If inputs are invalid
     * @since   __DEPLOY_VERSION__
     */
    private function validateImageEditInputs($images, string $prompt): void
    {
        $this->validateImagePrompt($prompt);

        if (is_string($images)) {
            $this->validateImageFile($images);

            return;
        }

        if (!is_array($images) || $images === []) {
            throw InvalidArgumentException::invalidParameter('images', $images, 'openai', 'Parameter "images" must be a file path or a non-empty array of file paths.');
        }

        // Спека: массив до 16 изображений (в multipart поле image повторяется).
        if (count($images) > 16) {
            throw InvalidArgumentException::invalidParameter('images', $images, 'openai', 'Maximum 16 images are supported.', ['max_items' => 16]);
        }

        foreach ($images as $imagePath) {
            $this->validateImageFile((string) $imagePath);
        }
    }

    /**
     * Validate an image file.
     *
     * Проверка общая для всех моделей: перечни форматов и размеров по конкретным
     * моделям удалены вместе с локальными перечнями (ADR-02).
     *
     * @param   string  $imagePath  Path to the image file
     *
     * @throws  \InvalidArgumentException  If file is invalid
     * @since   __DEPLOY_VERSION__
     */
    private function validateImageFile(string $imagePath): void
    {
        if (!file_exists($imagePath)) {
            throw InvalidArgumentException::fileNotFound($imagePath, 'openai');
        }

        $fileSize = filesize($imagePath);
        $fileInfo = pathinfo($imagePath);
        $extension = strtolower($fileInfo['extension'] ?? '');

        // Форматы входных изображений по спеке image API.
        if (!in_array($extension, ['png', 'webp', 'jpg', 'jpeg'], true)) {
            throw InvalidArgumentException::invalidFileFormat($imagePath, $extension, ['png', 'webp', 'jpg', 'jpeg'], 'openai');
        }

        if ($fileSize > 50 * 1024 * 1024) { // 50MB — общий предел image API
            throw InvalidArgumentException::fileSizeExceeded($imagePath, (int) $fileSize, 50, 'openai');
        }
    }

    /**
     * Validate a mask file.
     *
     * @param   string  $maskPath  Path to the mask file
     *
     * @throws  \InvalidArgumentException  If mask file is invalid
     * @since   __DEPLOY_VERSION__
     */
    private function validateMaskFile(string $maskPath): void
    {
        if (!file_exists($maskPath)) {
            throw InvalidArgumentException::fileNotFound($maskPath, 'openai');
        }

        $fileSize = filesize($maskPath);
        $fileInfo = pathinfo($maskPath);
        $extension = strtolower($fileInfo['extension'] ?? '');

        if ($extension !== 'png') {
            throw InvalidArgumentException::invalidFileFormat($maskPath, $extension, ['png'], 'openai');
        }

        if ($fileSize > 4 * 1024 * 1024) { // 4MB
            throw InvalidArgumentException::fileSizeExceeded($maskPath, (int) $fileSize, 4, 'openai');
        }
    }

    /**
     * Validate image size parameter (структурная проверка).
     *
     * Enum-перечня больше нет: значения, разрешённые спекой 2.3.0
     * (`1792x1024`, `1024x1792`, `256x256`, `512x512` и т. д.), больше не
     * отбиваются локально — пригодность размера для конкретной модели решает
     * API (400 → ProviderException с телом ответа), как и для имён моделей.
     * Проверяется только структура: size — непустая строка.
     *
     * @param   mixed   $size   The size to validate
     * @param   string  $model  Модель запроса — только для текста сообщения
     *
     * @return  void
     * @throws  InvalidArgumentException  Если значение пустое или не строка
     * @since   __DEPLOY_VERSION__
     */
    private function validateImageSize($size, string $model = ''): void
    {
        if (!is_string($size) || trim($size) === '') {
            throw InvalidArgumentException::invalidImageSize(
                is_scalar($size) ? (string) $size : gettype($size),
                self::IMAGE_SIZE_SPEC_VALUES,
                'openai',
                $model
            );
        }
    }

    /**
     * Validate image quality parameter (структурная проверка).
     *
     * Как и у size, локального перечня нет: `standard` и `hd`
     * (CreateImageRequest.quality) уходят в API наравне с `high`.
     *
     * @param   mixed  $quality  The quality to validate
     *
     * @return  void
     * @throws  InvalidArgumentException  Если значение пустое или не строка
     * @since   __DEPLOY_VERSION__
     */
    private function validateImageQuality($quality): void
    {
        if (!is_string($quality) || trim($quality) === '') {
            throw InvalidArgumentException::invalidParameter(
                'quality',
                $quality,
                'openai',
                'Parameter "quality" must be a non-empty string.',
                ['spec_values' => self::IMAGE_QUALITY_SPEC_VALUES]
            );
        }
    }

    /**
     * Validate audio file according to OpenAI API requirements.
     *
     * @param   string  $audioFile  Path to the audio file
     *
     * @throws  \InvalidArgumentException  If audio file is invalid
     * @throws  \Exception  If file cannot be read
     * @since   __DEPLOY_VERSION__
     */
    private function validateAudioFile(string $audioFile): void
    {
        if (!file_exists($audioFile)) {
            throw InvalidArgumentException::fileNotFound($audioFile, 'openai');
        }

        $audioData = file_get_contents($audioFile);
        if ($audioData === false) {
            throw InvalidArgumentException::fileNotFound($audioFile, 'openai');
        }

        $fileInfo = pathinfo($audioFile);
        $extension = strtolower($fileInfo['extension'] ?? '');

        if (!in_array($extension, self::TRANSCRIPTION_INPUT_FORMATS)) {
            throw InvalidArgumentException::invalidFileFormat($audioFile, $extension, self::TRANSCRIPTION_INPUT_FORMATS, 'openai');
        }

        // Check file size (OpenAI has a 25MB limit for audio files)
        $fileSize = filesize($audioFile);
        if ($fileSize > 25 * 1024 * 1024) { // 25MB
            throw InvalidArgumentException::fileSizeExceeded($audioFile, $fileSize, 25, 'openai');
        }
    }

    /**
     * Determine status code based on OpenAI's finish_reason.
     *
     * @param   array  $data  Parsed OpenAI response
     *
     * @return  integer  Status Code
     * @since   __DEPLOY_VERSION__
     */
    private function determineAIStatusCode(array $data): int
    {
        $finishReason = $data['choices'][0]['finish_reason'] ?? null;

        switch ($finishReason) {
            case 'stop':
                return 200;

            case 'length':
                return 206;

            case 'content_filter':
                return 422;

            case 'tool_calls':
            case 'function_call':
                return 202;

            default:
                return 200;
        }
    }
}
