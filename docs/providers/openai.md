# OpenAI provider

`Joomla\AI\Provider\OpenAIProvider` (source: `src/Provider/OpenAIProvider.php`) implements chat,
vision, the Responses API, image generation, editing and variation, speech, transcription,
translation, embeddings and moderation against the OpenAI API. This page documents the behaviour of
version **4.2.0**; every parameter and default below is taken from the provider source.

The library sends requests to these endpoints:

| Area | Method | Endpoint |
|---|---|---|
| Chat, vision | `chat()`, `vision()` | `POST /chat/completions` |
| Responses API | `respond()` | `POST /responses` |
| Images | `generateImage()` | `POST /images/generations` |
| Images | `editImage()`, `createImageVariation()` | `POST /images/edits` (multipart) |
| Images (legacy) | `createImageVariation()` with `legacy_variations` | `POST /images/variations` (multipart) |
| Audio | `speech()` | `POST /audio/speech` |
| Audio | `transcribe()` | `POST /audio/transcriptions` (multipart) |
| Audio | `translate()`, default path | `POST /audio/transcriptions` + `POST /chat/completions` |
| Audio (legacy) | `translate()` with `legacy_translations` | `POST /audio/translations` (multipart) |
| Embeddings | `createEmbeddings()` | `POST /embeddings` |
| Moderation | `moderate()` | `POST /moderations` |
| Models | `getAvailableModels()` | `GET /models` |

## Configuration

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', [
    'api_key'  => $params->get('openai_api_key'),   // required for requests
    'base_url' => 'https://api.openai.com/v1',      // default; a trailing slash is trimmed
    'model'    => 'gpt-6.2-sol',                    // optional provider default
    'voice'    => 'Kore',                           // optional default for speech(); must belong to the model family
    'moderate' => false,                            // optional client-side moderation switch
]);
```

Options are read from the array passed to `AIFactory::getAI()`. The API key is also read from
`$_ENV['OPENAI_API_KEY']` and `getenv('OPENAI_API_KEY')` when the option is absent.
`OpenAIProvider::isSupported()` returns `true` once the provider was constructed with an `api_key`
option, or when the environment variable is set; it is not a readiness check for a specific call.

## Default models

| Capability | Constant | Value |
|---|---|---|
| Chat | `DEFAULT_MODEL_CHAT` | `gpt-6.2-sol` |
| Vision | `DEFAULT_MODEL_VISION` | `gpt-6.2-sol` |
| Image generation, editing, variation | `DEFAULT_MODEL_IMAGE` | `gpt-image-2.5-sunburst` |
| Speech | `DEFAULT_MODEL_SPEECH` | `google/gemini-2.5-flash-tts` |
| Transcription | `DEFAULT_MODEL_TRANSCRIPTION` | `gpt-transcribe` |
| Translation, step 2 (`chat()`) | `DEFAULT_MODEL_CHAT` | `gpt-6.2-sol` |
| Translation, legacy path only | `DEFAULT_MODEL_TRANSLATION` | `whisper-1` |
| Embeddings | `DEFAULT_MODEL_EMBEDDING` | `text-embedding-3-small` — declared but never applied: `createEmbeddings()` takes the model as a required argument and does not fall back to this constant |
| Moderation | `DEFAULT_MODEL_MODERATION` | `omni-moderation-latest` |

The resolution order is: the per-call `model` option → `setDefaultModel()` → the provider `model`
option → the constant above. The value must be a non-empty string; anything else raises
`InvalidArgumentException` before the request. There is no local list of allowed models: the API
decides whether a name is valid, and a wrong name comes back as `400`/`404` in a
`ProviderException` that carries the response body.

`DEFAULT_MODEL_SPEECH` is a model of an OpenAI-compatible gateway
(`src/Provider/OpenAIProvider.php:106`). It is not in the `api.openai.com` catalogue, so against
`https://api.openai.com/v1` pass `model` explicitly — otherwise the API answers `404`.

Model availability at the time of writing (2026-12-08):

- chat and vision: `gpt-6.2-sol` is live and unmarked; `gpt-4o` and `gpt-4o-mini` carry an
  announced shutdown on 2027-01-14;
- images: `gpt-image-2`, `gpt-image-2.5-sunburst`, `gpt-image-2.5-flare`, `gpt-image-2.6-sunburst`,
  `gpt-image-2.6-flare` and `chatgpt-image-latest` are live; GPT Image 1 was shut down on
  2026-10-23; DALL·E 2 and DALL·E 3 were retired on 2026-05-12;
- speech: the default is the gateway model `google/gemini-2.5-flash-tts`; every OpenAI model of
  `/audio/speech` (`tts-1`, `tts-1-hd`, `gpt-4o-mini-tts`, `gpt-4o-mini-tts-2025-12-15`) has an
  announced shutdown on 2027-01-06, and the specification names no replacement;
- transcription: `gpt-transcribe` is the only model without a shutdown notice; `whisper-1` and the
  `gpt-4o-*-transcribe` family carry 2027-02-26;
- embeddings and moderation: no shutdown notices.

Source of dates: the OpenAI OpenAPI document, version 2.3.0 (`x-openai-enum-deprecations`), and
<https://developers.openai.com/api/docs/deprecations>.

## Chat

```php
$response = $ai->chat('Explain the Joomla ACL model', [
    'model'                 => 'gpt-6.2-sol',
    'max_completion_tokens' => 800,
    'reasoning_effort'      => 'medium',
    'verbosity'             => 'medium',
    'response_format'       => ['type' => 'json_object'],
    'store'                 => true,
]);

echo $response->getContent();
```

`chat(string $message, array $options = [])` builds `messages` from `$message` unless the `messages`
option is present. With `messages`, the first argument is ignored; the array must be non-empty and
every entry must have a `role` from `developer`, `system`, `user`, `assistant`, `tool`, `function`
and a `content` field (an `assistant` entry may carry `tool_calls` instead).

### Supported chat parameters

Values are forwarded to the request body as they are; the library checks structure (type, a few
ranges) and does not restrict enumerations, so a new model value does not require a library update.

| Option | Type | Request field | Notes |
|---|---|---|---|
| `model` | string | `model` | non-empty string |
| `messages` | array | `messages` | alternative to the first argument |
| `temperature` | float | `temperature` | type check only |
| `top_p` | float | `top_p` | type check only |
| `frequency_penalty` | float | `frequency_penalty` | type check only |
| `presence_penalty` | float | `presence_penalty` | type check only |
| `n` | int | `n` | 1…128, otherwise `InvalidArgumentException` |
| `stop` | string or array | `stop` | |
| `logprobs` | bool | `logprobs` | |
| `top_logprobs` | int | `top_logprobs` | type check only |
| `logit_bias` | object | `logit_bias` | |
| `parallel_tool_calls` | bool | `parallel_tool_calls` | |
| `seed` | int | `seed` | deprecated in the specification 2.3.0; forwarded for backward compatibility, do not build new code on it |
| `store` | bool | `store` | |
| `metadata` | object | `metadata` | |
| `service_tier` | string | `service_tier` | |
| `reasoning_effort` | string | `reasoning_effort` | type check only |
| `verbosity` | string | `verbosity` | type check only |
| `safety_identifier` | string | `safety_identifier` | image requests also cap it at 128 characters |
| `prompt_cache_key` | string | `prompt_cache_key` | |
| `prompt_cache_options` | object | `prompt_cache_options` | |
| `web_search_options` | object | `web_search_options` | |
| `prediction` | object | `prediction` | |
| `response_format` | object | `response_format` | |
| `tools` | array | `tools` | |
| `tool_choice` | string or object | `tool_choice` | |
| `stream_options` | object | `stream_options` | |
| `moderation` | object | `moderation` | server-side moderation; disables the client-side check for this call |
| `max_completion_tokens` | int | `max_completion_tokens` | |
| `max_tokens` | int | mapped to `max_completion_tokens` | `max_tokens` is deprecated, use `max_completion_tokens`; the legacy key never reaches the request body, both passed → `max_completion_tokens` wins and the metadata carries `max_tokens_mapped_to_max_completion_tokens` or `legacy_max_tokens_ignored` |
| `modalities` | array | `modalities` | only `text` and `audio` are accepted |
| `audio` | object | `audio` | requires `modalities` to contain `audio`; needs `format` (`wav`, `mp3`, `flac`, `opus`, `pcm16`) and `voice` (any non-empty string) |
| `user` | string | mapped to `safety_identifier` | deprecated in the specification; the key is not sent |
| `prompt_cache_retention`, `function_call`, `functions` | — | not sent | accepted and recorded in the metadata as ignored |

### Streaming

Streaming is not supported in 4.1.x: `Response` holds the whole body and there is no SSE parser.
A call with `stream: true` raises `InvalidArgumentException` **before** any HTTP request, so no
tokens are billed. The same applies to `partial_images` and to image requests.

### Audio answers in chat

`modalities: ['text', 'audio']` plus `audio: ['format' => 'wav', 'voice' => 'alloy']` asks for an
audio answer. Use a model that supports audio output, for example `gpt-audio-mini` (announced
shutdown 2027-01-20). The audio part of the answer arrives with the choices; the metadata exposes
the `message` fields `audio`, `refusal`, `annotations` and `tool_calls` when the API returns them.
This mode is documented from the specification and the code; it was not exercised against the live
API in this build.

## Responses API (`respond()`)

`respond()` sends `POST /responses` — the newer OpenAI answer API — and returns the same `Response`
object as the rest of the library. `chat()` is not affected: both methods live side by side.

```php
$response = $ai->respond('Summarise the Joomla ACL model in three bullet points', [
    'model'             => 'gpt-6.2-sol',
    'instructions'      => 'You are a Joomla developer. Answer in short bullet points.',
    'max_output_tokens' => 400,               // minimum 16
    'reasoning'         => ['effort' => 'medium'],
    'text'              => ['verbosity' => 'low'],
    'store'             => false,             // do not keep the response on the server
]);

echo $response->getContent();
$meta = $response->getMetadata();
```

The same call with an items array instead of a string:

```php
$response = $ai->respond([
    ['type' => 'message', 'role' => 'developer', 'content' => [['type' => 'input_text', 'text' => 'Answer briefly.']]],
    ['type' => 'message', 'role' => 'user',      'content' => [['type' => 'input_text', 'text' => 'Что такое Joomla ACL?']]],
], ['max_output_tokens' => 300]);
```

### Availability

`respond()` exists only in `OpenAIProvider`. The other providers (`anthropic`, `ollama`, `lmstudio`,
`gigachat`) do not have the method, and there is no interface for it in 4.2.0. Check before calling
when the provider comes from configuration:

```php
if (method_exists($ai->getProvider(), 'respond')) {
    $response = $ai->respond('Hello');
} else {
    $response = $ai->chat('Hello');   // every provider has chat()
}
```

Calling `$ai->respond()` on a provider without the method raises `ProviderException`
(`Method respond is not supported by <Provider>`), because `AI::__call()` proxies public methods.

### Options

`$input` is either a trimmed non-empty string or an array of items. Each item must be an object with
a `type` (string) or a `role` (`user`, `assistant`, `system`, `developer`); anything else raises
`InvalidArgumentException`. The shape of an item is not validated any further — the 2.3.0
specification declares `message`, `input_image`, `input_file`, `item_reference` and
`function_call_output`, and a malformed shape is rejected by the API.

| Option | Type | Request field | Notes |
|---|---|---|---|
| `model` | string | `model` | default `gpt-6.2-sol`; free-form, no local list check |
| `instructions` | string | `instructions` | system-level instruction for this response |
| `max_output_tokens` | int | `max_output_tokens` | minimum **16**, otherwise `InvalidArgumentException` before the request |
| `max_tokens` | int | mapped to `max_output_tokens` | deprecated alias; the note `max_tokens_mapped_to_max_output_tokens` appears in the metadata |
| `reasoning` | object | `reasoning` | forwarded as is: `effort` (`none`…`xhigh`, `max`), `mode`, `summary`, `context`; values are not validated locally |
| `text` | object | `text` | forwarded as is: `verbosity` (`low`, `medium`, `high`), `format.type` (`text`, `json_schema`, `json_object`) |
| `temperature` | float | `temperature` | cast to float |
| `top_p` | float | `top_p` | cast to float |
| `top_logprobs` | int | `top_logprobs` | cast to int |
| `tools` | array | `tools` | forwarded as is |
| `tool_choice` | string or object | `tool_choice` | `none`, `auto`, `required` or an object |
| `parallel_tool_calls` | bool | `parallel_tool_calls` | cast to bool |
| `include` | array | `include` | forwarded as is |
| `store` | bool | `store` | no default is added; the server treats the response as stored unless you pass `false` |
| `metadata` | object | `metadata` | at most 16 pairs, key up to 64 characters, value up to 512 characters (string); otherwise `InvalidArgumentException` |
| `previous_response_id` | string | `previous_response_id` | the `id` of a previous response, see below |
| `conversation` | string or object | `conversation` | forwarded as is; not the documented path in 4.2.0 |
| `service_tier` | string | `service_tier` | forwarded as is |
| `safety_identifier` | string | `safety_identifier` | forwarded as is |
| `prompt_cache_key` | string | `prompt_cache_key` | forwarded as is |
| `max_tool_calls` | int | `max_tool_calls` | cast to int |
| `background`, `background_options` | bool, object | same | forwarded as is |
| `moderation` | object | `moderation` | **server-side** moderation; it does not replace the client-side check |
| `prompt_cache_options`, `context_management`, `access_programs`, `storage_routing`, `image` | object/array | same | forwarded as is |
| `truncation` | string | `truncation` | sent, and reported in the metadata as `deprecated_truncation_passed` (the field is deprecated in `CreateResponse`) |
| `user` | string | mapped to `safety_identifier` | deprecated in the specification; the key is not sent; note `deprecated_user_mapped_to_safety_identifier` |
| `prompt`, `prompt_cache_retention` | — | not sent | accepted and reported as `deprecated_parameter_ignored` |
| `moderate` | bool | — | client-side moderation of a **string** input through `/moderations`; off by default, same switch as in `chat()` |
| `stream`, `stream_options` | — | refused | `InvalidArgumentException` before the HTTP request |

### Reading the answer

`getContent()` returns the answer text. Take the text from the `output[]` array — a `message` item
whose `content` parts of type `output_text` carry the text. Do **not** rely on the root
`output_text` field to read the answer: the specification declares it, but gateways may leave it out
(measured on `routerai.ru` on 2026-12-08 — the field was absent and the text was only in `output[]`).
The library handles both cases: a non-empty root `output_text` wins, otherwise the text is assembled
from `output[]`. Parts of one item are joined without a separator, different items with a newline.

Text-only reading is not enough for reasoning and tool calls — they are not mixed into the answer:

| Item type in `output[]` | Where it goes |
|---|---|
| `message` | `getContent()` and `metadata['message']`; refusals in `metadata['refusal']` |
| `reasoning` | `metadata['reasoning_output']` (`summary[].text`), never in the text |
| `function_call`, `custom_tool_call`, `mcp_call` | `metadata['tool_calls']` (`call_id`, `name`, `arguments`), never in the text |
| every other declared type (`web_search_call`, `image_generation_call`, …) | only in `metadata['output']` |

`getMetadata()` always contains these keys (the full list is 34 keys; the rest echo the request):

| Key | Content |
|---|---|
| `id` | response id |
| `status` | `completed`, `failed`, `incomplete`, `cancelled`, `queued`, `in_progress` |
| `model` | the model that answered; a gateway may drop the provider prefix (`openai/gpt-6.2-sol` comes back as `gpt-6.2-sol`), so do not compare it as a string |
| `output` | the whole `output[]` array — the only source of structured data |
| `output_types` | the list of item types, e.g. `['reasoning', 'message']` |
| `message` | the assembled text, the same string as `getContent()` |
| `usage` | `input_tokens`, `output_tokens`, `total_tokens` and the details objects; a gateway may add `cost` |
| `incomplete_details` | why the response is incomplete (`max_output_tokens`, `max_messages`, `content_filter`, `steered`) |
| `previous_response_id`, `next_previous_response_id` | the id passed in and the id to pass next |
| `request_notes` | what the library did with your options (see the metadata table above) |

`getStatusCode()` is the semantic status of the AI operation, not the HTTP code:

| `status` | `incomplete_details.reason` | Code |
|---|---|---|
| `completed` | — | `200` |
| `incomplete` | `max_output_tokens`, `max_messages`, `steered` | `206` |
| `incomplete` | `content_filter` | `422` |
| `failed` | — | `500` |
| `queued`, `in_progress` | — | `202` |
| `cancelled` | — | `499` |
| field absent | — | `200` |

A response that carries only tool calls has an empty text and code `202`. A response with a non-empty
`error` field raises `ProviderException` with that body instead of returning a `Response`.

### Multi-step dialogue with `previous_response_id`

```php
$session = Joomla\CMS\Factory::getApplication()->getSession();

$first = $ai->respond('Первый вопрос', ['max_output_tokens' => 200]);

$session->set(
    'ai.last_response_id',
    $first->getMetadata()['next_previous_response_id']
);

$second = $ai->respond('Второй вопрос', [
    'previous_response_id' => $session->get('ai.last_response_id'),
    'max_output_tokens'    => 200,
]);
```

The provider keeps no state between calls: store the id yourself (Joomla session, an article field, a
component table). The chain only works while the previous response is stored on the server. The
server default is to store; `['store' => false]` makes the request private but then
`previous_response_id` finds no context and the API answers with an error. Choose one: privacy or a
chain.

### Limits of `respond()` in 4.2.0

- **No streaming.** `stream: true` or a non-empty `stream_options` raises `InvalidArgumentException`
  before the request. There is no SSE parser in the library.
- **No image files.** An answer that contains `image_generation_call` items cannot be saved with
  `saveFile()`: the base64 payload sits inside `output[]`, not in `getContent()`. Read it from
  `getMetadata()['output']` yourself, or use `generateImage()` for images.
- **`output[]` is kept entirely in memory.** A large answer with reasoning and images grows the
  metadata array; `max_output_tokens` and `memory_limit` are your responsibility.
- **`moderate => true` covers string input only.** An items array is not sent to `/moderations`.
- **`respond()` has no interface.** Capability checks use `method_exists()`, and only the `openai`
  provider has the method.

Verified in 4.1.0 with stub HTTP tests (31 cases) and one live call through `routerai.ru` on
2026-12-08: `respond('ping', ['model' => 'openai/gpt-6.2-sol', 'max_output_tokens' => 16])`
returned `200`, `getContent()` = `pong` assembled from `output[]`, `status = completed`,
`usage.total_tokens = 12`. `respond()` was not touched in 4.2.0. The direct `api.openai.com`
endpoint was not called in this build.

## Vision

```php
$response = $ai->vision(
    'Describe the layout of this page',
    'data:image/jpeg;base64,' . base64_encode(file_get_contents('page.jpg')),
    ['model' => 'gpt-6.2-sol']
);
```

`vision(string $message, string $image, array $options = [])` sends a single user message with two
content parts: text and `image_url`. `$image` is a URL or a `data:` URI. The request accepts the
same options as `chat()`.

The 2.3.0 specification does not declare a list of vision-capable models, so neither the default
(`gpt-6.2-sol`) nor your own choice is checked locally. If a model does not accept images, the API
returns an error.

## Images

### Generation

```php
$image = $ai->generateImage('A flat illustration of a Joomla article page', [
    'model'              => 'gpt-image-2.5-sunburst',
    'size'               => '1536x1024',
    'quality'            => 'high',
    'output_format'      => 'webp',
    'output_compression' => 80,
    'background'         => 'auto',
]);

$image->saveFile('article.webp');
```

| Option | Type | Values / limit |
|---|---|---|
| `model` | string | free-form; default `gpt-image-2.5-sunburst` |
| `prompt` | string | up to 32000 characters (trimmed), otherwise `InvalidArgumentException` |
| `n` | int | 1…10 |
| `size` | string | `auto`, `1024x1024`, `1536x1024`, `1024x1536` |
| `quality` | string | `low`, `medium`, `high`, `xhigh`, `max`, `auto` |
| `output_format` | string | `png`, `webp`, `jpeg`, `gif`, `svg` |
| `output_compression` | int | 0…100 |
| `background` | string | `transparent`, `opaque`, `auto` |
| `moderation` | string | `low`, `auto` |
| `complexity` | string | `low`, `medium`, `high` |
| `safety_identifier` | string | up to 128 characters |
| `svg` | array | object from the specification; requires `output_format = "svg"` and `n = 1` |
| `frame_count` | int | 2…16; requires `output_format = "gif"` |
| `frame_duration_ms` | int | at least 20; requires `output_format = "gif"` |
| `response_format` | — | not sent: GPT Image models always return `b64_json`. The value is reported in the metadata as ignored |
| `style` | — | not sent (deprecated in the specification); reported as `deprecated_style_ignored` |
| `user` | string | mapped to `safety_identifier` |
| `stream`, `partial_images` | — | refused before the request |

The response content is the base64 payload (or a JSON list of them when `n` is greater than 1);
`saveFile()` writes the decoded image. `getMetadata()` carries `model`, `created`,
`response_format`, `image_count`, `images` and `usage` when the API returns it. Since 4.2.0 the
parser also passes through the service fields of the response — `size`, `quality`, `background` and
`output_format` when present, `generation_id` and `media_type` from `data[0]`, plus `media_type` in
each `images[i]`. Nothing is added when the field is absent, and no existing key changed.

### Editing

```php
$edited = $ai->editImage(
    ['input-1.png', 'input-2.png'],                  // a path or an array of paths, up to 16
    'Combine both photos into a single collage',
    [
        'model'          => 'gpt-image-2.5-sunburst',
        'mask'           => 'mask.png',
        'input_fidelity' => 'high',
        'quality'        => 'high',
    ]
);
```

`editImage($images, string $prompt, array $options = [])` sends a multipart request. Multiple
inputs repeat the `image` field. `mask` is optional and must be a readable file. All generation
options above apply; `input_fidelity` (`high` or `low`) exists only here.

### Variations

```php
$variation = $ai->createImageVariation('source.png', [
    'model'        => 'gpt-image-2.5-sunburst',
    'prompt'       => 'Same subject, another camera angle',
    'size'         => '1024x1024',
    'quality'      => 'high',
    'n'            => 1,
    'source_model' => 'gpt-image-2',   // optional, echoed to the metadata
]);

$variation->saveFile('variation.png');
```

`createImageVariation(string $imagePath, array $options = []): Response` sends a multipart request to
**`/images/edits`**: it reuses the `editImage()` builder (`buildImageEditPayload()`) and the same
option handling, so every edit parameter works here. `POST /images/variations` is marked
`deprecated` in the 2.3.0 specification, and its model `dall-e-2` was retired on 2026-05-12, so the
method no longer depends on that path.

| Option | Type | Values / limit |
|---|---|---|
| `prompt` | string | default `Create a variation of the given image: keep the subject, style and palette, vary composition and small details.` — overridden by the call option `prompt`, then by the provider option `variation_prompt` |
| `model` | string | free-form; default `gpt-image-2.5-sunburst` |
| `source_model` | string | optional; copied to the metadata so the record names the model behind the source image |
| `n` | int | 1…10 |
| `size`, `quality`, `output_format`, `output_compression`, `background`, `moderation`, `complexity`, `input_fidelity`, `safety_identifier` | — | handled exactly as in `editImage()` — see [Generation](#generation) |
| `response_format` | — | not sent: the image always comes back as base64; the value is reported as `response_format_ignored` |
| `stream`, `partial_images` | — | refused before the request |
| `legacy_variations` | bool | `true` switches to `POST /images/variations` |

`getContent()` is the base64 image. The metadata carries everything `parseImageResponse()` reports —
`model`, `created`, `response_format`, `image_count`, `images`, `format`, `usage` and the passthrough
keys described in [Generation](#generation) — plus:

| Key | Value |
|---|---|
| `variation_method` | `images/edits`; `images/variations` on the legacy path |
| `variation_prompt` | the prompt that was sent |
| `source_image` | `['name' => …, 'bytes' => …, 'sha256' => …]` of the input file |
| `source_model` | copied from the option, when given |
| `endpoint_deprecated` | `true` on the legacy path only |

A variation is billed as an image generation. The measurement of 08.12.2026 for a 1024×1024 request
with `n = 1`: 1047 input tokens (1024 image + 23 text) and 196 output tokens, **1.5354 ₽**; `n > 1`
multiplies the cost linearly.

**Legacy path.** With `legacy_variations => true` (call option or provider option) the method keeps
the 4.1.0 request: `model` is mandatory (`InvalidArgumentException::missingParameter('model', …)`
when neither the option, nor `setDefaultModel()`, nor the provider `model` option is set), and the
body carries `image`, `n` and `size` only. The metadata then reports
`variation_method = 'images/variations'` and `endpoint_deprecated = true`. Use this branch only for a
gateway that still serves `/images/variations` — the method itself is not deprecated any more:
4.2.0 removed the `@deprecated` marker from its docblock because the default path now runs on a live
endpoint.

## Audio

### Speech

```php
// The default model and a Gemini voice; the gateway answers with PCM audio
$audio = $ai->speech('Welcome to the site', [
    'voice'           => 'Kore',
    'response_format' => 'mp3',
]);

$audio->saveFile('welcome.mp3');   // the file is written as welcome.pcm — see below
```

| Option | Type | Values / limit |
|---|---|---|
| `model` | string | free-form; default `google/gemini-2.5-flash-tts`. Against `api.openai.com` pass the model explicitly: the default is a gateway model |
| text (first argument) | string | up to 4096 characters (`mb_strlen`), otherwise `InvalidArgumentException` |
| `voice` | string | any non-empty string. Default: `Kore` for a model whose name contains `gemini`, `alloy` for everything else. The provider option `voice` overrides that default |
| `response_format` | string | `mp3` (default), `opus`, `aac`, `flac`, `wav`, `pcm` — sent to the API, but advisory (see below) |
| `speed` | float | 0.25…4.0 |
| `instructions` | string | non-empty string; raises `InvalidArgumentException` for `tts-1` and `tts-1-hd` |
| `stream_format` | string | `sse` or `audio`; raises `InvalidArgumentException` for `tts-1` and `tts-1-hd` |

The default voice follows the family of the model, because a voice of the other family is rejected by
the API: `alloy` with a Gemini model returned `400 Request contains an invalid argument` in the
measurement of 08.12.2026, while the case of the voice name does not matter (`kore` and `Kore` both
work).

#### Suggested voices

Voice names are hints, not a whitelist: any non-empty string is sent as is, and the API decides.

```php
$ai->getSuggestedVoices();                            // 30 Gemini names — the default model family
$ai->getSuggestedVoices('gpt-4o-mini-tts');           // 13 OpenAI names
$ai->getSuggestedVoices('some-model');                // [] — unknown family, no exception
$ai->getAvailableVoices();                            // same as getSuggestedVoices() with the default model
```

- **Gemini (30):** `Zephyr`, `Puck`, `Charon`, `Kore`, `Fenrir`, `Leda`, `Orus`, `Aoede`,
  `Callirrhoe`, `Autonoe`, `Enceladus`, `Iapetus`, `Umbriel`, `Algieba`, `Despina`, `Erinome`,
  `Algenib`, `Rasalgethi`, `Laomedeia`, `Achernar`, `Alnilam`, `Schedar`, `Gacrux`, `Pulcherrima`,
  `Achird`, `Zubenelgenubi`, `Vindemiatrix`, `Sadachbia`, `Sadaltager`, `Sulafat`.
- **OpenAI (13):** `alloy`, `ash`, `ballad`, `coral`, `cedar`, `echo`, `fable`, `marin`, `nova`,
  `onyx`, `sage`, `shimmer`, `verse`.

The specification has no `GET` list of voices (`/audio/voices` supports `POST` and `DELETE` only), so
the lists are local and may lag behind the providers. Three Gemini voices — `Kore`, `Puck`, `Zephyr`
— were confirmed against the gateway on 08.12.2026.

#### Requested format versus actual format

`response_format` is still sent: the specification declares it and treats it as the requested audio
format. The library, however, no longer trusts it. The actual type of the returned audio is resolved in
three steps (`resolveActualAudioMime()`):

1. the `Content-Type` header of the response, cut at `;` and lowercased → `mime_source = "header"`;
2. the signature of the first bytes — `ID3` or `0xFF 0xEx` → MP3, `OggS` → Ogg, `fLaC` → FLAC,
   `RIFF…WAVE` → WAV, `0xFFF1`/`0xFFF9` → AAC → `mime_source = "signature"`;
3. the requested `response_format` (the 4.1.0 behaviour) → `mime_source = "request"`.

A PCM stream has no signature, so `audio/pcm` can only come from the header; when the header is absent
and `pcm` was requested, step 3 gives the same answer.

The routerai gateway returns `Content-Type: audio/pcm` for every request and ignores
`response_format` completely — both `mp3` and `wav` came back as PCM in the measurements of
08.12.2026. `Response::saveFile()` names the file by the actual `content_type`, so the audio is saved
as `.pcm` and not as `.mp3` with PCM bytes inside:

```php
$audio = $ai->speech('Привет', ['response_format' => 'mp3']);
$meta  = $audio->getMetadata();

$meta['format'];        // "mp3"  — requested
$meta['format_actual']; // "pcm"  — actual
$meta['mime_source'];   // "header"

$audio->saveFile('hello.mp3');   // writes hello.pcm, returns ['hello.pcm']
```

If the actual extension differs from the requested one, the metadata also carries the note
`response_format_ignored` with the requested format. To get a playable MP3, convert the file after the
call or request WAV from a provider that honours the parameter; the library does not convert audio.

#### Response metadata of `speech()`

| Key | Value |
|---|---|
| `model` | model from the request |
| `voice` | voice that was sent, after the default substitution |
| `format` | requested `response_format` — kept for backward compatibility |
| `content_type` | actual MIME of the body |
| `format_actual` | extension for the actual MIME (`pcm`, `mp3`, `wav`, …) |
| `mime_source` | `header`, `signature` or `request` |
| `size_bytes`, `data_type` (`binary_audio`), `created` | as in 4.1.0 |
| `speed` | `1.0` when the option was not passed |
| `instructions` | only when the option was passed |
| `response_format_ignored` | requested format, when the actual extension differs |

The status code is `200` whenever a body was received. `instructions` and `speed` are recorded as
**sent**, not as applied: the gateway accepts them silently for `gemini-2.5-flash-tts` (measured
08.12.2026), but whether it uses them is not observable from the response, and on `api.openai.com` an
unsupported combination arrives as a `400 ProviderException` with the response body.

Every OpenAI model of `/audio/speech` has an announced shutdown on **2027-01-06**; the 2.3.0
specification names no replacement. The 4.2.0 default avoids that date and, more importantly, exists
in the gateway catalogue — `gpt-4o-mini-tts` was not there at all, so `speech()` without an explicit
model failed on the gateway before 4.2.0.

### Transcription

```php
$text = $ai->transcribe('meeting.mp3', [
    'model'           => 'gpt-transcribe',
    'language'        => 'ru',
    'response_format' => 'json',
    'keywords'        => ['Joomla', 'extension'],
    'languages'       => ['ru', 'en'],
]);
```

| Option | Type | Values / limit |
|---|---|---|
| `model` | string | free-form; default `gpt-transcribe` |
| file (first argument) | string | path; `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`, `ogg`, `wav`, `webm` |
| `response_format` | string | `json` (default), `text`, `srt`, `verbose_json`, `vtt` |
| `language` | string | forwarded as is |
| `prompt` | string | forwarded as is |
| `temperature` | float | 0…1 |
| `include` | array | only `logprobs`, and only with `response_format = "json"` |
| `timestamp_granularities` | array | `word`, `segment`; only with `response_format = "verbose_json"` |
| `chunking_strategy` | array or string | forwarded as is (an array is JSON-encoded for multipart) |
| `keywords` | array | forwarded as is |
| `languages` | array | forwarded as is |
| `known_speaker_names` | array | forwarded as is |
| `known_speaker_references` | array | forwarded as is |
| `stream` | bool | with `model = "whisper-1"` the parameter is not sent and the metadata reports `stream_ignored`; with any other model it raises `InvalidArgumentException` |

For `gpt-4o-transcribe` and `gpt-4o-mini-transcribe` a `response_format` other than `json` is not
blocked: the value is sent and a hint is written to the metadata (`response_format_hint`).

### Translation

```php
$translation = $ai->translate('interview.mp3', [
    'language'        => 'ru',          // language of the recording, step 1
    'target_language' => 'English',     // what to translate into, step 2
]);

echo $translation->getContent();                                  // the translation
echo $translation->getMetadata()['source_text'];                  // the transcript
```

`translate(string $audioFile, array $options = []): Response` runs **two steps**:

1. `transcribe()` — audio → text (`POST /audio/transcriptions`);
2. `chat()` — text → `target_language` (`POST /chat/completions`, two messages: a system instruction
   and the transcript, `temperature = 0`).

`POST /audio/translations` is marked `deprecated` in the 2.3.0 specification and the model behind it,
`whisper-1`, has an announced shutdown on 2027-02-26 — so the method no longer depends on it. The
signature did not change, and `@deprecated` was removed from the docblock in 4.2.0.

| Option | Step | Rule |
|---|---|---|
| `model` | 1 | alias of the transcription model: goes to step 1, metadata note `model_mapped_to_transcription_model`. Old calls with `model => 'whisper-1'` stay valid and stay on the transcription endpoint |
| `transcription_model` | 1 | wins over `model`; then the provider option `transcription_model`; then `gpt-transcribe` |
| `language` | 1 | language **of the recording**, forwarded as is |
| `prompt`, `keywords`, `chunking_strategy` and the other transcription options | 1 | handled exactly as in `transcribe()` |
| `temperature` | 1 | 0…1, the audio parameter of step 1 (not the chat temperature) |
| `translation_model` | 2 | call option → provider option `translation_model` → `gpt-6.2-sol` |
| `target_language` | 2 | default `English`, the semantics of the old `/audio/translations` |
| `chat_temperature` | 2 | default `0.0` — deterministic translation |
| `max_completion_tokens` | 2 | forwarded as is; no default is substituted, the server decides |
| `response_format` | — | ignored: the two-step path always returns text. The requested value is reported as `response_format_ignored_in_two_step` |
| `moderate` | 1 | client-side moderation of the step 1 text fields, as before |
| `legacy_translations` | — | `true` switches to `POST /audio/translations` |

The instruction of step 2 is fixed; only the target language is substituted:
`You are a translation engine. Translate the user's message into {target_language}. Reply with the
translation only — no commentary, no quotes, no language labels.` The transcript is a separate `user`
message, so its text cannot blend into the instruction.

#### Metadata and status codes

| Key | Value |
|---|---|
| `translation_method` | `transcriptions+chat` |
| `steps` | `2`; `1` when the transcription was empty |
| `source_text`, `source_text_length` | the transcript and its length — the source text was not available at all before 4.2.0 |
| `transcription_model`, `transcription_usage` | from step 1 |
| `model`, `translation_model`, `target_language`, `translation_usage` | from step 2 |
| `language`, `duration` | from the transcription response, when present |
| `cost` | sum of the costs reported in both `usage` blocks, when the API returns them |
| `translation_skipped` | `empty_transcription` on the 204 path |
| `model_mapped_to_transcription_model` | the resolved step 1 model, when `model` was used as an alias |
| `response_format_ignored_in_two_step` | the requested format, when it was passed |

Codes: `200` — a translation was produced; **`204`** — step 1 returned an empty transcript (silence,
noise, synthetic tone). In the `204` case step 2 is **not called** (no chat charge), `getContent()` is
an empty string, `steps` is `1` and `cost` covers step 1 only. An empty result is a normal
recognition outcome, not an API failure, so the method does not throw — check the status code in batch
processing.

#### Cost

Two paid requests. Measurements of 08.12.2026: transcription is billed per second with a 1-second
minimum (≈ 0.0081 ₽ for the first second), the chat step ≈ 0.0145 ₽ for a short phrase; the design
matrix puts a short translation at ≈ 0.02 ₽. A live 4-second recording cost 0.0409 ₽ + 0.0285 ₽ =
0.0694 ₽. Latency is the sum of both calls, and for long recordings step 1 dominates.

Resources are those of `transcribe()`: input formats `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`,
`ogg`, `wav`, `webm` — PCM is **not** accepted — and a 25 MB file limit. A PCM file from `speech()`
has to be wrapped in WAV (with an explicit sample rate) before it can be translated.

#### Legacy path

`legacy_translations => true` (call option or provider option) sends one request to
`POST /audio/translations` with `file`, `model` (`whisper-1` by default), `response_format`, `prompt`
and `temperature` — the 4.1.0 behaviour. The metadata then reports
`translation_method = 'audio/translations'` and `endpoint_deprecated = true`.

There is **no automatic fallback**: if step 2 fails with `401`, `429` or `400`, the legacy request
would fail with the same error on the same host, so a fallback would only add a hidden second paid
call and make the metadata irreproducible. Choose the path with the flag, handle the exception, retry
as needed.

## Embeddings

```php
$embeddings = $ai->createEmbeddings(
    ['First text', 'Second text'],
    'text-embedding-3-small',
    ['encoding_format' => 'float', 'dimensions' => 512]
);
```

`createEmbeddings($input, string $model, array $options = [])` requires the model as the second
argument — there is no default applied there. `input` is a string or an array of strings.

| Option | Values / limit |
|---|---|
| `encoding_format` | `float` (default) or `base64` |
| `dimensions` | 1…3072 (general specification limit, not tied to a model) |
| `user` | forwarded to `/embeddings` as is |

`getContent()` returns the JSON of one vector for a single input, or a JSON list of
`{embedding, index, object}` records for several inputs. The metadata carries `model`, `object`,
`embedding_count`, `encoding_format`, `input_type`, `raw_embeddings`, `usage` and
`requested_dimensions`.

## Moderation

```php
$result = $ai->moderate('Text to check');
$flagged = $ai->isContentFlagged($result);
```

`moderate($input, array $options = [])` returns the raw `/moderations` response. The model comes
from the `model` call option, then the provider option `moderation_model`, then
`omni-moderation-latest`. Live models of the 2.3.0 specification: `omni-moderation-latest`,
`omni-moderation-2024-09-26`, `omni-moderation-csam-latest`, `text-moderation-latest`,
`text-moderation-stable`. `isContentFlagged()` reads `results[0].flagged` and raises
`InvalidArgumentException` when the array has no `results`.

Client-side moderation of inputs is off by default. Turn it on with `moderate => true`, as a call
option or as a provider option:

```php
$ai->chat('Text', ['moderate' => true, 'moderation_model' => 'omni-moderation-latest']);
```

When enabled, an error from `/moderations` is raised (fail-closed) and the main call is not sent;
flagged content raises an exception with the message
`Content flagged by moderation system and blocked.` A chat request that carries the server-side
`moderation` parameter is not moderated twice.

## Model hints

| Method | What it returns |
|---|---|
| `getAvailableModels()` | every id from `GET /models`; an API error raises an exception |
| `getChatModels()` | ids matching the chat pattern (`gpt-*` except image/audio/transcribe families, `chatgpt-*`, `o*`) |
| `getVisionModels()` | the same list as chat: the specification does not separate vision models |
| `getImageModels()` | ids matching `gpt-image-*`, `chatgpt-image-*`, `dall*` |
| `getTTSModels()` | ids matching `gpt-4o-mini-tts`, `gpt-4o-tts`, `tts-*` |
| `getTranscriptionModels()` | ids matching `gpt-transcribe`, `gpt-4o*-transcribe`, `whisper-*` |
| `getEmbeddingModels()` | ids matching `text-embedding-*` |
| `isModelSupported($model)` | `true` when the id is present in `GET /models` |
| `isModelCapable($model, $capability)` | `true` for a capability known to the library (`chat`, `vision`, `image`, `text-to-speech`, `transcription`, `embedding`); the model is not checked |
| `getAvailableVoices()` | 30 suggested Gemini voice names — the family of the default speech model |
| `getSuggestedVoices($model = null)` | suggested voices for the family of the given model: 30 Gemini names, 13 OpenAI names, `[]` for an unknown family |
| `getSupportedAudioFormats()` | `mp3`, `opus`, `aac`, `flac`, `wav`, `pcm` |
| `getSupportedTranscriptionFormats()` | `flac`, `mp3`, `mp4`, `mpeg`, `mpga`, `m4a`, `ogg`, `wav`, `webm` |

The list methods are hints for user interfaces, not gates: no call is blocked because of them.

## Deprecated in 4.2.0

4.2.0 removed the `@deprecated` markers from `translate()` and `createImageVariation()`: neither
method depends on a dead endpoint any more, and there is no replacement API for either of them. The
deprecation of the underlying models and paths still stands, and the library no longer calls them
unless you ask for the legacy branch.

| What | Status in the OpenAI API | What to do |
|---|---|---|
| the `/audio/translations` path | marked `deprecated`; the only model `whisper-1` has an announced shutdown on **2027-02-26** | not used by default: `translate()` runs `transcribe()` + `chat()`. The old path is one flag away (`legacy_translations => true`) |
| the `/images/variations` path | marked `deprecated`; its model `dall-e-2` was retired on **2026-05-12** | not used by default: `createImageVariation()` posts to `/images/edits`. The old path is one flag away (`legacy_variations => true`) |
| the OpenAI `/audio/speech` models (`tts-1`, `tts-1-hd`, `gpt-4o-mini-tts`, `gpt-4o-mini-tts-2025-12-15`) | all four carry an announced shutdown on **2027-01-06**; the 2.3.0 specification names no replacement | the default is `google/gemini-2.5-flash-tts`; keep watching <https://developers.openai.com/api/docs/deprecations> for the gateway models you use |
| `whisper-1` and the `gpt-4o-*-transcribe` family | announced shutdown **2027-02-26** | transcription already defaults to `gpt-transcribe`; `whisper-1` is reachable only through the legacy translation branch or an explicit `model` |

`tts-1` and `tts-1-hd` additionally reject `instructions` and `stream_format` with
`InvalidArgumentException` before the request.

## Limits and gaps in 4.2.0

- **No local model validation.** A wrong or retired model name is not rejected by the library;
  the API returns `400`/`404` and the library raises `ProviderException` with the response body.
- **No streaming.** Chat, vision, `respond()` and image requests with `stream: true` raise
  `InvalidArgumentException` before the HTTP request. Transcription with `whisper-1` drops the
  parameter instead, as the specification requires.
- **Audio is not converted.** `speech()` saves what the API returned, with the honest extension. A
  gateway that answers PCM gives a `.pcm` file; converting it to MP3/WAV needs an external tool, and
  the library has no PCM sample rate in the response to build a WAV header itself.
- **`translate()` spends two requests by default** and returns `204` when the transcript is empty.
  Code that expects `200` and a non-empty `getContent()` has to handle that branch (the 4.1.0
  behaviour is one flag away: `legacy_translations => true`).
- **Not implemented:** `/videos`, `/audio/voices` (voice management; the suggested lists are local),
  `GET /chat/completions`, `GET`/`DELETE /models/{model}`, the JSON form of `/images/edits`.
- **`respond()` has no interface.** `method_exists($ai->getProvider(), 'respond')` is the capability
  check; only `openai` implements it.
- **First choice only.** A chat answer is read from `choices[0]`; when `n` is greater than 1 the
  full array is available in the `choices` metadata key but `getContent()` returns the first one.
- **Model shutdown dates** (2026-12-08): the OpenAI `/audio/speech` models — 2027-01-06; `whisper-1`
  and the `gpt-4o-*-transcribe` family — 2027-02-26; `gpt-4o`/`gpt-4o-mini` — 2027-01-14;
  `gpt-audio-mini` — 2027-01-20. See <https://developers.openai.com/api/docs/deprecations>.
- **Live verification is partial.** In 4.2.0 the parameter handling was verified with a stub HTTP
  layer (90 checks, 0 failures) and `php -l` (23 files, PHP 8.4.28). Four live calls went through the
  `routerai.ru` gateway on 2026-12-09 — `speech()`, both steps of `translate()` and
  `createImageVariation()`; `api.openai.com` itself was not called from this build, so response
  payloads beyond the specification were not observed.

## Next steps

- [GigaChat provider](gigachat.md) — chat through cloud.ru Foundation Models
- [Anthropic provider](anthropic.md)
- [Ollama provider](ollama.md)
