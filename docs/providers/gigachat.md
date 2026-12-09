# GigaChat provider (cloud.ru Foundation Models)

`Joomla\AI\Provider\GigaChatProvider` (source: `src/Provider/GigaChatProvider.php`) talks to the
OpenAI-compatible endpoint of **cloud.ru Foundation Models** — `POST /chat/completions` — and returns
the same `Response` object as the OpenAI provider. The class name and the provider name stay
`gigachat`: `AIFactory::getAI('gigachat', [...])` returns `GigaChatProvider`, `getName()` returns
`GigaChat`.

Since 4.1.0 the provider sends requests to cloud.ru. It does **not** implement the native GigaChat
OAuth flow of Sber (`ngw.devices.sberbank.ru`, НУЦ certificates): that flow is not available in this
build (no access, no test stand), so the OpenAI-compatible gateway is the only supported path.

## Configuration

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('gigachat', [
    'api_key'  => $params->get('cloud_ru_api_key'),                  // required for requests
    'base_url' => 'https://foundation-models.api.cloud.ru/v1',       // default; a trailing slash is trimmed
    'model'    => 'GigaChat/GigaChat-4-708B-A41',                    // optional provider default
]);
```

| Option | Default | Notes |
|---|---|---|
| `api_key` | — | read first from this option, then from `CLOUD_RU_API_KEY` (`$_ENV` and `getenv`) |
| `base_url` | `https://foundation-models.api.cloud.ru/v1` | `rtrim('/')` is applied |
| `model` | `GigaChat/GigaChat-4-708B-A41` | constant `DEFAULT_MODEL_CHAT`; a per-call `model` wins |

The key lookup order is: the `api_key` option → `$_ENV['CLOUD_RU_API_KEY']` → `getenv('CLOUD_RU_API_KEY')`.
When none of them is set, the request raises `AuthenticationException` with HTTP status `401` and the
message `GigaChat API key not configured. Set CLOUD_RU_API_KEY environment variable or provide api_key option.`
No HTTP request is sent in that case.

`GigaChatProvider::isSupported()` returns `true` when the provider was constructed with a non-empty
`api_key` option or when `CLOUD_RU_API_KEY` is set. It reports configuration, not readiness: a wrong
key still fails on the first call with `401`.

Never commit the key to the repository or paste it into an article. In Joomla keep it in the
component or plugin settings; in a shell pass it as an environment variable:

```bash
export CLOUD_RU_API_KEY=YOUR_CLOUD_RU_KEY
```

## Chat

```php
$response = $ai->chat('Кратко объясни, что такое Joomla ACL', [
    'max_completion_tokens' => 512,
    'temperature'           => 0.3,
]);

echo $response->getContent();
$usage = $response->getMetadata()['usage'] ?? null;   // input/output/total tokens
```

`chat(string $message, array $options = [])` builds a single `user` message unless the `messages`
option is given. The request body carries **only** these fields:

| Option | Request field | Notes |
|---|---|---|
| `model` | `model` | free-form string, no local list check |
| `messages` | `messages` | alternative to the first argument; every entry needs `role` and `content` |
| `n` | `n` | 1…128, otherwise `InvalidArgumentException` |
| `max_completion_tokens` | `max_completion_tokens` | cast to int |
| `max_tokens` | `max_completion_tokens` | deprecated alias; the `max_tokens` key is never sent |
| `temperature` | `temperature` | cast to float |

Other OpenAI chat options — `top_p`, `reasoning_effort`, `verbosity`, `response_format`, `tools`,
`tool_choice`, `store`, `metadata`, `seed`, `logprobs` and the rest — are **not forwarded** by this
provider in 4.2.0 and are not reported in the metadata. If you need them, use the `openai` provider
with `base_url` pointing at the gateway.

A call with `stream: true` or a non-empty `stream_options` raises `InvalidArgumentException`
*before* the HTTP request: the library has no SSE parser, so a streamed answer would fail after it
was paid for.

`modalities` and `audio` raise `InvalidArgumentException` (`audio modality is not supported by
provider GigaChat.`): cloud.ru does not offer audio modality, and the OpenAI voice list has nothing
to do with GigaChat.

### Reasoning models and the token budget

`GigaChat-4-708B-A41` is a reasoning model: it spends part of `max_completion_tokens` on internal
reasoning before it writes the answer. The library passes your limit to the gateway unchanged —
`src/Provider/GigaChatProvider.php:752` casts the value to `int` and sends it as
`max_completion_tokens`; there is no local minimum and no correction. A budget that is too small is
consumed by reasoning, and the visible answer comes back empty with `finish_reason=length`.

Measured on cloud.ru on 2026-12-08 with the default model:

| `max_completion_tokens` | HTTP | `content` | `finish_reason` | `Response::getStatusCode()` |
|---|---|---|---|---|
| 16 | 200 | `""` | `length` | 206 |
| 32 | 200 | `""` | `length` | 206 |

At 32 tokens `usage` was `total_tokens = 41` (9 prompt + 32 completion): every completion token went
to reasoning. This is neither an error nor an outage — the provider answered `200`, and
`finish_reason = "length"` only says the budget ran out.

Treat any budget of 64 tokens or less as unusable for this model. For a short answer, set
`max_completion_tokens` explicitly to **512 tokens or more** and do not rely on a gateway default:

```php
$response = $ai->chat('Что такое Joomla ACL? Ответь одним предложением.', [
    'max_completion_tokens' => 512,
]);

if ($response->getContent() === '' && $response->getMetadata()['finish_reason'] === 'length') {
    // the whole budget went to reasoning — raise max_completion_tokens
}
```

A status `206` with a non-empty `content` is a truncated answer: the model started writing and ran
out of budget. Raise the limit and repeat the call. In both cases the gateway itself returns HTTP
`200`, so check `getContent()` and `getMetadata()['finish_reason']` rather than the HTTP status.

## Vision

`vision(string $message, string $image, array $options = [])` exists in the class, but it was
carried over from the previous implementation and was **not** verified against cloud.ru: cloud.ru
announces multimodal input as forthcoming. The method still checks a local list
(`gpt-4o`, `gpt-4o-mini`) and defaults to `gpt-4o-mini`, so a model name that works on cloud.ru will
be rejected locally. Do not build on `vision()` with this provider in 4.2.0.

## Capabilities the gateway does not serve

The class keeps `implements ImageInterface, AudioInterface, EmbeddingInterface` — the declared
contract did not change — but the methods are stubs. Every one of them throws
`ProviderException` with the semantic code `CAPABILITY_NOT_SUPPORTED` and HTTP status `501`, and
makes **no** HTTP request:

| Method | Capability | Result |
|---|---|---|
| `generateImage()` | image | `ProviderException` `501` `CAPABILITY_NOT_SUPPORTED` |
| `editImage()` | image | same |
| `createImageVariation()` | image | same |
| `speech()` | audio | same |
| `transcribe()` | audio | same |
| `translate()` | audio | same |
| `createEmbeddings()` | embeddings | same |

```php
use Joomla\AI\Exception\ProviderException;

try {
    $ai->generateImage('A Joomla logo');
} catch (ProviderException $e) {
    echo $e->getHttpStatusCode();      // 501
    echo $e->getProviderErrorCode();   // CAPABILITY_NOT_SUPPORTED
}
```

The exception carries the reason in its message, for example
`Image generation is not supported by provider GigaChat (cloud.ru Foundation Models: chat/completions only)`.
Use the `openai` provider (directly or through a gateway) for images, audio and embeddings.

## Model and capability hints

| Method | What it returns |
|---|---|
| `getAvailableModels()` | ids from `GET {base_url}/models`; an API error raises an exception |
| `getChatModels()`, `getVisionModels()`, `getImageModels()`, `getTTSModels()` | the `GET /models` answer filtered by lists inherited from the LM Studio copy of the class |
| `getTranscriptionModels()`, `getEmbeddingModels()` | fixed lists, no request |
| `isModelCapable($model, $capability)` | checks the same inherited lists; `chat` accepts `GigaChat/GigaChat-4-708B-A41` |
| `getAvailableVoices()`, `getSupportedAudioFormats()`, `getSupportedTranscriptionFormats()` | OpenAI lists; the audio methods are stubs here |

These methods are hints for user interfaces, not gates: `chat()` does not check the model against a
list. For images, audio and embeddings the hint can answer `true` while the call still throws
`CAPABILITY_NOT_SUPPORTED` — the stub is the authority.

## Errors

| Situation | Exception |
|---|---|
| no key in the option and in `CLOUD_RU_API_KEY` | `AuthenticationException` (`401`), no request |
| `401`/`403` from cloud.ru | `AuthenticationException` |
| `429` with a quota or billing message | `QuotaExceededException` |
| `429` with a rate-limit message | `RateLimitException` |
| `400`/`404`, e.g. an unknown model name | `ProviderException` with the response body |
| `stream`, `modalities`, `audio` in the options | `InvalidArgumentException`, before any request |
| image, audio or embeddings method | `ProviderException` `501` `CAPABILITY_NOT_SUPPORTED`, no request |

## Billing

`GigaChat/GigaChat-4-708B-A41` was listed as free of charge ("Бесплатно", 1000K context) in the
cloud.ru price list on 2026-12-08. Pricing can change — check the cloud.ru console before a large
run. A single live call through this provider on 2026-12-08 returned `usage.total_tokens = 25`.

## Next steps

- [OpenAI provider](openai.md) — images, audio, embeddings and the `/responses` API
- [Provider index](index.md)
