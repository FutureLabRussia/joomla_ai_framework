# AI-Framework for Joomla — `ai-framework` library 4.2.1

Project: **joomla_ai_framework** — https://github.com/FutureLabRussia/joomla_ai_framework
Team's internal repository (GitLab): `hermes/ext-lib_ai-framework`; the installable Joomla extension is
the `ai-framework` library (namespace `Joomla\AI`).

The library gives Joomla components and modules one interface to several LLM providers
(OpenAI, GigaChat through cloud.ru, Anthropic, Ollama, LM Studio) with no composer and no per-vendor
SDK. You call `$ai->chat(...)` once and switch providers by changing the configuration.

The version in this tree is **4.2.1** (`<version>` in `ai-framework.xml`). What changed since
4.1.0 is summarised in [What changed in 4.2.0](#what-changed-in-420); the full history, including
the 4.1.0 and 4.0.2 changes, is in `CHANGELOG.md` in the build repository (that file is not part of
the extension package: `ai-framework.xml` does not list it).

## Requirements

- Joomla 5.x (verified on Joomla 5.4.12)
- PHP 8.1 or later — the minimum for Joomla 5; the library files were checked with `php -l` on PHP 8.4.28
- An OpenAI API key for the `openai` provider
- A cloud.ru API key (`CLOUD_RU_API_KEY`) for the `gigachat` provider

## Installation

The library installs as a regular Joomla extension of type `library`, from an archive, without composer.
There is no `composer.json` in the distribution, so `composer require` does not apply to this package.

1. In the administrator panel open **System → Install → Extensions**.
2. On the **Upload Package File** tab select the 4.2.1 zip archive and click **Upload & Install**.
3. Joomla unpacks the files into `libraries/ai-framework` (the directory name comes from
   `<libraryname>ai-framework</libraryname>`) and registers the `Joomla\AI` namespace
   (the manifest declares `<namespace path="src">Joomla\AI</namespace>`).
4. Verify: **System → Manage → Extensions**, find `AI-Framework`, type `Library`; the version
   must be `4.2.1`.

Updating over a previous build uses the same path: `element` (`ai-framework`), `libraryname` and
the namespace did not change, so Joomla updates the existing library record instead of creating
a second one.

The documentation shipped with the package is in `libraries/ai-framework/docs/`.

Menu paths follow Joomla 5. The installation was not executed on the customer stand in this task:
the steps are described from the manifest (`<type>library</type>`, `<libraryname>`, `<namespace>`)
and from the Joomla 5 installer behaviour, but were not verified on a live site.

## Instantiating a provider

The key is passed as a provider option — in Joomla that is a normal field of a component or plugin
setting. Environment variables are read as well, but options are the main channel on a site.

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', [
    'api_key'  => $params->get('openai_api_key'),
    // Optional defaults:
    // 'model'    => 'gpt-6.2-sol',
    // 'base_url' => 'https://api.openai.com/v1',
    // 'voice'    => 'alloy',
    // 'moderate' => false,
]);
```

`AIFactory::getAI()` accepts `openai`, `anthropic`, `ollama`, `lmstudio`, `gigachat`
(see `AIFactory::getAvailableProviders()`). Since 4.1.0 the `gigachat` provider talks to the
**cloud.ru Foundation Models** OpenAI-compatible gateway — see
[The `gigachat` provider](#the-gigachat-provider-cloudru).

Model selection order for every method: the per-call `model` option → `setDefaultModel()` →
the provider `model` option → the per-capability default (table below).

## What the `openai` provider supports

| Capability | Method | Default model | Endpoint |
|---|---|---|---|
| Chat | `chat()` | `gpt-6.2-sol` | `POST /chat/completions` |
| Responses API | `respond()` | `gpt-6.2-sol` | `POST /responses` |
| Image analysis | `vision()` | `gpt-6.2-sol` | `POST /chat/completions` |
| Image generation | `generateImage()` | `gpt-image-2.5-sunburst` | `POST /images/generations` |
| Image editing | `editImage()` | `gpt-image-2.5-sunburst` | `POST /images/edits` |
| Image variations | `createImageVariation()` | `gpt-image-2.5-sunburst` | `POST /images/edits` (the old `/images/variations` path is behind `legacy_variations`) |
| Text-to-speech | `speech()` | `google/gemini-2.5-flash-tts` | `POST /audio/speech` |
| Transcription | `transcribe()` | `gpt-transcribe` | `POST /audio/transcriptions` |
| Audio translation | `translate()` | `gpt-transcribe` (step 1) + `gpt-6.2-sol` (step 2) | `POST /audio/transcriptions` + `POST /chat/completions` |
| Embeddings | `createEmbeddings()` | model is a required argument | `POST /embeddings` |
| Moderation | `moderate()`, `isContentFlagged()` | `omni-moderation-latest` | `POST /moderations` |
| Model list | `getAvailableModels()` and the hint methods | — | `GET /models` |

The model in any method is a free-form string. The library no longer keeps a local list of allowed
models: an unknown or retired name returns an API error (`400`/`404`, a `ProviderException` carrying
the response body) instead of a local refusal.

## The `gigachat` provider (cloud.ru)

Since 4.1.0 `gigachat` talks to the OpenAI-compatible gateway of **cloud.ru Foundation Models**:
`POST https://foundation-models.api.cloud.ru/v1/chat/completions`. The provider name and the class
(`GigaChatProvider`) did not change, so `AIFactory::getAI('gigachat', …)` works as before.

```php
use Joomla\AI\AIFactory;

$giga = AIFactory::getAI('gigachat', [
    'api_key' => $params->get('cloud_ru_api_key'),   // or the CLOUD_RU_API_KEY environment variable
    // 'base_url' => 'https://foundation-models.api.cloud.ru/v1',   // default
    // 'model'    => 'GigaChat/GigaChat-4-708B-A41',                // default
]);

echo $giga->chat('Explain the Joomla ACL model briefly', [
    'max_completion_tokens' => 512,
    'temperature'           => 0.3,
])->getContent();
```

| Item | Value in 4.2.1 |
|---|---|
| default `base_url` | `https://foundation-models.api.cloud.ru/v1` (a trailing `/` is trimmed) |
| default model | `GigaChat/GigaChat-4-708B-A41` |
| key | the `api_key` option → `$_ENV['CLOUD_RU_API_KEY']` → `getenv('CLOUD_RU_API_KEY')` |
| no key | `AuthenticationException` (`401`), no HTTP request |
| endpoint | `POST /chat/completions` only |

**Supported:** chat only. The request body carries `model`, `messages`, `n` (1…128),
`max_completion_tokens` (the `max_tokens` alias) and `temperature`. The other chat options
(`top_p`, `reasoning_effort`, `response_format`, `tools`, `store`, `metadata` and the rest) are
**not forwarded** by this provider in 4.2.0.

**Not supported:** images, audio, embeddings. `generateImage()`, `editImage()`,
`createImageVariation()`, `speech()`, `transcribe()`, `translate()` and `createEmbeddings()` are
stubs: `ProviderException` with the code `CAPABILITY_NOT_SUPPORTED` and HTTP status `501`, no API
request is made.

```php
use Joomla\AI\Exception\ProviderException;

try {
    $giga->generateImage('A Joomla logo');
} catch (ProviderException $e) {
    echo $e->getHttpStatusCode();      // 501
    echo $e->getProviderErrorCode();   // CAPABILITY_NOT_SUPPORTED
}
```

**Difference from the native Sber OAuth flow:** the GigaChat OAuth flow (`ngw.devices.sberbank.ru`,
НУЦ certificates) is not implemented in 4.2.0 — there is no access and no test stand. The only
working path is the cloud.ru gateway with the key in the `Authorization: Bearer` header.

**Token budget:** `GigaChat-4-708B-A41` is a reasoning model and spends part of the budget on
reasoning: with `max_completion_tokens` ≤ 64 the answer can come back with an empty `content` and
`finish_reason = "length"` (`Response::getStatusCode()` = 206). For a short answer set the limit
explicitly — **512** tokens or more. Measurements, how to check the answer and the `vision()`
caveat are in [`docs/providers/gigachat.md`](docs/providers/gigachat.md).

## Examples

### Chat

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

$response = $ai->chat('List three ways to speed up a Joomla site', [
    'model'                 => 'gpt-6.2-sol',
    'max_completion_tokens' => 600,
    'reasoning_effort'      => 'medium',
    'verbosity'             => 'low',
]);

echo $response->getContent();
$meta = $response->getMetadata();      // model, usage, finish_reason, id, object, service_tier, choices
```

Conversation history goes into `messages`; the first argument is then unused:

```php
$response = $ai->chat('', [
    'messages' => [
        ['role' => 'system',    'content' => 'You are a Joomla developer.'],
        ['role' => 'user',      'content' => 'How do I create a custom form field?'],
        ['role' => 'assistant', 'content' => 'First describe the field type...'],
        ['role' => 'user',      'content' => 'And how do I register it?'],
    ],
]);
```

### Answers through the Responses API (`respond()`)

`respond()` sends `POST /responses` — a second, newer way to get an answer — and returns the same
`Response` object. `chat()` is unchanged: both methods live side by side. The method exists **only**
in the `openai` provider, so check `method_exists($ai->getProvider(), 'respond')` when the provider
comes from configuration.

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

$response = $ai->respond('List three ways to speed up a Joomla site', [
    'model'             => 'gpt-6.2-sol',
    'instructions'      => 'You are a Joomla developer. Answer in short bullet points.',
    'max_output_tokens' => 400,                        // minimum 16
    'reasoning'         => ['effort' => 'medium'],
    'text'              => ['verbosity' => 'low'],
    'store'             => false,                      // do not keep the response on the server
]);

echo $response->getContent();
```

Pass an items array instead of a string when you need roles or structured parts:

```php
$response = $ai->respond([
    ['type' => 'message', 'role' => 'developer', 'content' => [['type' => 'input_text', 'text' => 'Answer briefly.']]],
    ['type' => 'message', 'role' => 'user',      'content' => [['type' => 'input_text', 'text' => 'What is the Joomla ACL?']]],
], ['max_output_tokens' => 300]);
```

**Read the answer from `output[]`, not from `output_text`.** The specification declares an
`output_text` field at the root of the response, but a gateway may omit it; the text then lives in
`output[0].content[*].text` (measured on `routerai.ru` on 2026-12-08 — the field was absent). The
library handles both: a non-empty root field wins, otherwise the text is assembled from `output[]`.

| Key in `getMetadata()` | Content |
|---|---|
| `output` | the whole `output[]` array — the only source of structured data |
| `message` | the assembled text, the same as `getContent()` |
| `reasoning_output` | the model's reasoning — never mixed into the answer text |
| `tool_calls` | tool calls (`call_id`, `name`, `arguments`) — not in the text either |
| `usage` | token counters; a gateway may add `cost` |
| `incomplete_details` | why the answer was cut (`max_output_tokens`, `content_filter`, …) |
| `next_previous_response_id` | the id to pass into the next call |

Continue a dialogue with `previous_response_id`; the library keeps no state between calls:

```php
$session = Joomla\CMS\Factory::getApplication()->getSession();

$first = $ai->respond('First question', ['max_output_tokens' => 200]);
$session->set('ai.last_response_id', $first->getMetadata()['next_previous_response_id']);

$second = $ai->respond('Second question', [
    'previous_response_id' => $session->get('ai.last_response_id'),
    'max_output_tokens'    => 200,
]);
```

Know before the first call:

- **`store => false` for sensitive content.** The library adds no default, so the server treats the
  response as stored. With `store => false` the `previous_response_id` chain finds no context —
  choose privacy or a chain.
- **`stream` is not supported.** `stream: true` or a non-empty `stream_options` raises
  `InvalidArgumentException` before the HTTP request, so nothing is billed.
- **Images are not saved through `/responses`:** the base64 payload sits inside `output[]`, so
  `saveFile()` does not apply — use `generateImage()` for images.
- The full option list, the status codes and the `output[]` layout are in
  [`docs/providers/openai.md`](docs/providers/openai.md#responses-api-respond).

### Image analysis

```php
$response = $ai->vision(
    'What is in this screenshot? Describe the interface.',
    'https://example.com/screenshot.png',      // a URL or data:image/...;base64,...
    ['model' => 'gpt-6.2-sol']
);

echo $response->getContent();
```

`vision()` is the same `POST /chat/completions` with two content parts: text and `image_url`.
The OpenAI 2.3.0 specification declares no vision model list, so the library does not check
whether a model accepts images — the API decides.

### Image generation

```php
$image = $ai->generateImage('A minimalist cover for a Joomla article', [
    'model'              => 'gpt-image-2.5-sunburst',
    'size'               => '1536x1024',
    'quality'            => 'high',
    'output_format'      => 'webp',
    'output_compression' => 80,
]);

$image->saveFile('cover.webp');
```

`response_format` is never sent: GPT Image models always return `b64_json`. If you pass
`response_format => 'url'`, the value is ignored and the metadata carries
`response_format_ignored: 'url'` plus `response_format_note`.

### Image editing

```php
$edited = $ai->editImage(
    ['photo1.png', 'photo2.png'],               // a path or an array of paths, up to 16 files
    'Combine these photos into one collage',
    [
        'model'          => 'gpt-image-2.5-sunburst',
        'mask'           => 'mask.png',         // optional
        'input_fidelity' => 'high',
        'quality'        => 'high',
    ]
);

$edited->saveFile('collage.png');
```

### Image variation

```php
$variation = $ai->createImageVariation('source.png', [
    'prompt' => 'Same subject, another camera angle',   // optional: the method has a default prompt
    'size'   => '1024x1024',
    'n'      => 1,
]);

$variation->saveFile('variation.png');
```

The method posts to `POST /images/edits` through the same builder as `editImage()`, so it accepts the
same options: `size`, `quality`, `output_format`, `background`, `input_fidelity`, `n` (1…10) and the
rest. The default model is `gpt-image-2.5-sunburst`. The metadata carries
`variation_method = 'images/edits'`, `variation_prompt`, `source_image` (`name`, `bytes`, `sha256`)
and `source_model` when you pass it. A variation is billed as an image generation: the measurement of
08.12.2026 for 1024×1024 with `n = 1` was **1.5354 ₽**, and `n > 1` multiplies it. The old
`/images/variations` path is reachable only with `legacy_variations => true`.

### Text-to-speech

```php
$audio = $ai->speech('Welcome to our Joomla site!', [
    'voice'           => 'Kore',        // a Gemini voice; also the default
    'response_format' => 'mp3',         // requested — see below for the actual format
]);

$audio->saveFile('welcome.mp3');        // the file is saved as welcome.pcm
```

The default model is `google/gemini-2.5-flash-tts`. It is a model of an OpenAI-compatible gateway: it
is not in the `api.openai.com` catalogue, so pass `model` explicitly there. The default voice follows
the model family — `Kore` for Gemini, `alloy` for everything else; a voice of the other family is
rejected by the API (`400`). Voice hints: `getSuggestedVoices()` returns 30 Gemini names,
`getSuggestedVoices('gpt-4o-mini-tts')` returns 13 OpenAI names, `getAvailableVoices()` returns the
same 30 Gemini names.

The input is limited to 4096 **characters** (not bytes). With `tts-1` and `tts-1-hd` the
`instructions` and `stream_format` parameters do not work: the library raises
`InvalidArgumentException` before the request.

`response_format` is sent, but it no longer decides the type of the answer: the library takes the MIME
from the `Content-Type` header, then from the signature of the first bytes, and only then trusts the
requested format. The gateway answered `audio/pcm` to every request in the measurements of 08.12.2026
and ignored both `mp3` and `wav`, so the file gets the honest extension `.pcm`:

| Metadata key | Meaning |
|---|---|
| `format` | the requested format (`mp3`), kept for backward compatibility |
| `content_type` | the actual MIME of the response (`audio/pcm`) |
| `format_actual` | the extension for the actual MIME (`pcm`) |
| `mime_source` | where the MIME came from: `header`, `signature` or `request` |
| `response_format_ignored` | the requested format, when the actual one differs |

The library does not convert audio. If you need a playable MP3, convert the file after the call or use
a provider that honours `response_format`.

### Audio translation

```php
$translation = $ai->translate('interview.mp3', [
    'language'        => 'ru',        // language of the recording, step 1
    'target_language' => 'English',   // what to translate into, step 2
]);

echo $translation->getContent();                                   // the translation
echo $translation->getMetadata()['source_text'];                   // the transcript
```

Translation runs in two steps: `transcribe()` (audio → text) and `chat()` (text → the target language,
`temperature = 0`). The old single-request path `POST /audio/translations` is available with
`legacy_translations => true`; there is no automatic fallback.

- `getContent()` is the translation only; the source text is in `metadata['source_text']`.
- An empty transcript (silence, noise) is not an exception but a **204** response: step 2 is not
  called, `metadata['translation_skipped'] = 'empty_transcription'` and `getContent()` is an empty
  string.
- The cost is two paid requests: per-second transcription (1-second minimum) plus chat. Measurement of
  09.12.2026 on a 4-second recording: 0.0409 ₽ + 0.0285 ₽ = **0.0694 ₽**.
- Step 1 has the limits of `transcribe()`: the formats `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`,
  `ogg`, `wav`, `webm` (no `pcm`) and a 25 MB file limit.

### Transcription

```php
$text = $ai->transcribe('meeting.mp3', [
    'model'           => 'gpt-transcribe',
    'language'        => 'en',
    'response_format' => 'json',
    'keywords'        => ['Joomla', 'extension'],
]);

echo $text->getContent();
```

Accepted file formats: `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`, `ogg`, `wav`, `webm`.
`response_format` is `json` (default), `text`, `srt`, `verbose_json` or `vtt`.
`timestamp_granularities` works only with `verbose_json`, `include: ['logprobs']` only with `json`.

### Embeddings

```php
$embeddings = $ai->createEmbeddings(
    ['Joomla is a content management system', 'Joomla is a CMS'],
    'text-embedding-3-small',
    ['dimensions' => 512, 'encoding_format' => 'float']
);

// One input: getContent() is the JSON of the vector itself.
// Several inputs: a JSON list of {embedding, index, object} records.
$vectors = json_decode($embeddings->getContent(), true);
$meta    = $embeddings->getMetadata();   // embedding_count, encoding_format, usage, requested_dimensions
```

`dimensions` is 1 to 3072 (the general specification limit, not tied to a model).
`encoding_format` is `float` (default) or `base64`.

### Moderation

```php
$result = $ai->moderate('Text to check');

if ($ai->isContentFlagged($result)) {
    echo 'Flagged: ' . implode(', ', array_keys(array_filter($result['results'][0]['categories'])));
}
```

`moderate()` returns the raw API response as an array; `isContentFlagged()` reads
`results[0].flagged`.

## Input moderation: off by default

In 4.0.0 `chat()`, `vision()`, `generateImage()`, `editImage()`, `speech()` and `createEmbeddings()`
sent an extra request to `/moderations` before every call. Since 4.0.2 client-side moderation is off
by default.

Enable it with a per-call option or a provider option:

```php
$ai = AIFactory::getAI('openai', [
    'api_key'  => $params->get('openai_api_key'),
    'moderate' => true,          // moderate every call
]);

$ai->chat('Text', ['moderate' => true]);   // or a single call only
```

When enabled, the behaviour is fail-closed: if `/moderations` returns an error, an exception is
raised and the main call does not run. Blocked content raises
`Content flagged by moderation system and blocked.`

If the server-side `moderation` parameter is set on a chat request (moderation on the OpenAI side),
the client-side request is not duplicated.

## Models: what is being shut down and when

Dates come from the OpenAI 2.3.0 specification (`x-openai-enum-deprecations`) and
<https://developers.openai.com/api/docs/deprecations>. Checked on 2026-12-08.

| Model / path | Status | What to do |
|---|---|---|
| the OpenAI `/audio/speech` models (`tts-1`, `tts-1-hd`, `gpt-4o-mini-tts`, `gpt-4o-mini-tts-2025-12-15`) | announced shutdown **2027-01-06** | the 2.3.0 specification names no replacement; the 4.2.0 default is the gateway model `google/gemini-2.5-flash-tts` — watch the deprecations page |
| `whisper-1`, `gpt-4o-transcribe`, `gpt-4o-mini-transcribe`, `gpt-4o-transcribe-diarize` | announced shutdown **2027-02-26** | for transcription use `gpt-transcribe` already |
| `gpt-4o`, `gpt-4o-mini` | announced shutdown **2027-01-14** | not defaults in 4.2.0; if you set them explicitly, plan a replacement |
| the `/audio/translations` path | marked `deprecated`, `whisper-1` shuts down on 2027-02-26 | not used by default: `translate()` = `transcribe()` + `chat()`; the old path is behind `legacy_translations` |
| the `/images/variations` path | marked `deprecated`, the model `dall-e-2` was retired on 2026-05-12 | not used by default: `createImageVariation()` posts to `/images/edits`; the old path is behind `legacy_variations` |

In 4.1.0 `translate()` and `createImageVariation()` carried a `@deprecated 4.1.0` marker (docblock
only, the behaviour did not change). In 4.2.0 the marker is **removed**: neither method depends on a
dead path or model any more, and the 4.1.0 behaviour is kept behind `legacy_translations` and
`legacy_variations`.

## What changed in 4.2.0

- **The default text-to-speech model is `google/gemini-2.5-flash-tts`** instead of
  `gpt-4o-mini-tts`: the OpenAI model is not in the gateway catalogue, and every OpenAI TTS model has
  an announced shutdown on 2027-01-06. The default voice follows the model family (`Kore` for Gemini,
  `alloy` for the rest), and `getSuggestedVoices()` was added — 30 Gemini names, 13 OpenAI names.
- **The actual audio format wins over the requested one**: `response_format` is still sent, but the
  MIME comes from the response header, then from the signature of the first bytes, and only then from
  the requested format. `content_type` in the metadata is now the actual one, `format_actual` and
  `mime_source` were added, and a mismatch is reported as `response_format_ignored`. The file is saved
  with the honest extension (`.pcm`), not as `.mp3` holding PCM bytes.
- **`translate()` = `transcribe()` + `chat()`**: two steps, `translation_method =
  'transcriptions+chat'`. The transcript is available in `metadata['source_text']`, and an empty
  transcript returns **204** without the second paid request. The old path is behind
  `legacy_translations => true`.
- **`createImageVariation()` = `POST /images/edits`**: `variation_method = 'images/edits'`, a default
  prompt, the same options as `editImage()`, and `variation_prompt`, `source_image`, `source_model` in
  the metadata. The old path is behind `legacy_variations => true`.
- **`@deprecated` removed** from `translate()` and `createImageVariation()`: both methods run on live
  paths and models and stay in the public API.
- **Image metadata**: `size`, `quality`, `background`, `output_format`, `generation_id` and
  `media_type` are passed through additively (`generation_id` and `media_type` come from `data[0]`).
- The 4.1.0 defaults (`chat()`, `respond()`, image generation and editing, embeddings, moderation) did
  not change; the full history is in `CHANGELOG.md`.

## What changed in 4.1.0

- **New `respond()` method** — `POST /responses` (Responses API), next to an unchanged `chat()`.
  Options of the `CreateResponse` schema of the 2.3.0 specification are forwarded as they are and
  the answer is read from `output[]`; there is no interface for the method in 4.1.0 — check it with
  `method_exists()`.
- **`GigaChatProvider` rewritten onto cloud.ru Foundation Models** — the OpenAI-compatible endpoint
  `https://foundation-models.api.cloud.ru/v1`, model `GigaChat/GigaChat-4-708B-A41`, key
  `CLOUD_RU_API_KEY` (or the `api_key` option). Chat only; images, audio and embeddings are
  `501 CAPABILITY_NOT_SUPPORTED` stubs.
- **Two methods marked `@deprecated 4.1.0`:** `translate()` and `createImageVariation()` — the paths
  `/audio/translations` and `/images/variations` are deprecated in the specification, the behaviour
  is unchanged. (The marker was removed in 4.2.0: both methods moved to live paths.)
- **The 4.0.2 changes** (model lists removed, 27 chat parameters, new defaults, moderation off by
  default) still apply and are described in `CHANGELOG.md` and
  [`docs/providers/openai.md`](docs/providers/openai.md).

## Not available in 4.2.0

| What | Why |
|---|---|
| `/videos` | every operation is marked `deprecated` in the specification |
| `/audio/voices` | custom voice management is outside the library's scope; the voice lists are hints only (`getSuggestedVoices()`) |
| `GET /chat/completions`, `GET`/`DELETE /models/{model}` | reading stored responses and deleting models are not needed by the library |
| Streaming responses (`stream`) in `chat()`, `vision()`, `respond()` | `Response` has no streaming contract; a call with `stream: true` is refused before the HTTP request |
| Image streaming (`stream`, `partial_images`) | same reason |
| Audio conversion (PCM → WAV/MP3) | the library saves the response as it came; the PCM sample rate cannot be recovered from the response |
| An automatic fallback of `translate()` to `/audio/translations` | a second hidden paid call and irreproducible metadata; the path is enabled by the `legacy_translations` flag |
| The native GigaChat OAuth flow (Sber, НУЦ certificates) | not implemented; the provider works through cloud.ru |

## Metadata: what the library reports about your options

When the library transforms a parameter, the fact is written to `getMetadata()`:

| Key | Appears when |
|---|---|
| `deprecated_user_mapped_to_safety_identifier` | `user` was passed |
| `deprecated_parameter_ignored` | `prompt_cache_retention`, `function_call` or `functions` was passed |
| `deprecated_style_ignored` | `style` was passed in an image request |
| `response_format_ignored`, `response_format_note` | `response_format` was passed in an image request |
| `response_format_ignored` (audio) | the actual `speech()` format differs from the requested one |
| `format_actual`, `mime_source` | always in the `speech()` metadata: the extension by the actual MIME and the MIME source (`header`, `signature`, `request`) |
| `variation_method`, `variation_prompt`, `source_image`, `source_model` | `createImageVariation()` was called |
| `translation_method`, `source_text`, `source_text_length`, `steps` | `translate()` was called: the transcript, its length and the number of steps |
| `translation_skipped` | `translate()` got an empty transcript (status 204) |
| `model_mapped_to_transcription_model` | in `translate()` the model was passed with the old `model` key |
| `response_format_ignored_in_two_step` | in `translate()` a `response_format` was passed (the two-step path always returns text) |
| `endpoint_deprecated` | a legacy path was called: `createImageVariation()` with `legacy_variations` or `translate()` with `legacy_translations` |
| `stream_ignored` | `stream: true` while transcribing with `whisper-1` (the specification requires ignoring it) |
| `response_format_hint` | a `response_format` other than `json` for `gpt-4o-transcribe`/`gpt-4o-mini-transcribe` |
| `max_tokens_mapped_to_max_output_tokens` | `max_tokens` was passed to `respond()` instead of `max_output_tokens` |
| `deprecated_truncation_passed` | `truncation` was passed to `respond()` (the field is deprecated in `CreateResponse`) |

## Errors

Exceptions inherit from `Joomla\AI\Exception\AIException`:

| Situation | Exception |
|---|---|
| `401`, `403` | `AuthenticationException` |
| `429` with a quota/billing message | `QuotaExceededException` |
| `429` with a rate-limit message | `RateLimitException` |
| other HTTP errors, including `400` for a model | `ProviderException` |
| wrong parameter type or range | `InvalidArgumentException` |
| the response is not valid JSON | `UnserializableResponseException` |

```php
use Joomla\AI\Exception\AuthenticationException;
use Joomla\AI\Exception\ProviderException;

try {
    $response = $ai->chat('Hello');
} catch (AuthenticationException $e) {
    // the key is wrong or revoked
} catch (ProviderException $e) {
    // API error: the response body is in the exception
}
```

## Documentation

- `docs/overview.md` — architecture and library layout
- `docs/getting-started.md` — installation and the first request
- `docs/providers/openai.md` — OpenAI provider reference: methods, parameters, `respond()`, limits
- `docs/providers/gigachat.md` — the GigaChat provider through cloud.ru Foundation Models
- `CHANGELOG.md` in the build repository — version history

## License

GNU General Public License version 2 or later — see `LICENSE`.
