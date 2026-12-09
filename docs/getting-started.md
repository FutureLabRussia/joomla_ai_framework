# Getting Started

This guide installs the AI-Framework library in Joomla and makes the first request.
It documents version 4.2.0.

## Requirements

- Joomla 5.x
- PHP 8.1 or later (the minimum for Joomla 5); the library was checked with `php -l` on PHP 8.4.28
- An API key for the provider you want to use

## Installation

The library is a Joomla extension of type `library` and installs from an archive. There is no
`composer.json` in the distribution, so `composer require` does not apply to this package.

1. Open **System → Install → Extensions** in the administrator panel.
2. On the **Upload Package File** tab choose the zip archive of the build and click
   **Upload & Install**.
3. Joomla unpacks the files into `libraries/ai-framework` (`<libraryname>ai-framework</libraryname>`)
   and registers the `Joomla\AI` namespace declared in the manifest.
4. Open **System → Manage → Extensions** and check that `AI-Framework`, type `Library`, shows
   version `4.2.0`.

Updating an earlier build uses the same steps: the element name, library name and namespace did
not change, so Joomla replaces the existing library instead of adding a second one.

## API keys

- **OpenAI**: <https://platform.openai.com/api-keys>
- **Anthropic**: <https://console.anthropic.com/>
- **GigaChat** (cloud.ru Foundation Models): a key from the cloud.ru console, read from
  `CLOUD_RU_API_KEY` or from the provider option `api_key`
- **Ollama**: runs locally, no key needed

Store keys in the extension options or in environment variables. Never commit a key to version
control.

## Your first request

Inside Joomla the library is autoloaded through its namespace; there is no `require` line:

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', [
    'api_key' => $params->get('openai_api_key'),
]);

$response = $ai->chat('Tell me about Joomla in one sentence.');

echo $response->getContent();
echo $response->getMetadata()['model'];
echo $response->getProvider();          // "OpenAI"
```

`$params` is the settings object of your component, module or plugin; in a plugin it is
`$this->params`. Any option can be overridden per call:

```php
$response = $ai->chat('Write a haiku about Joomla.', [
    'model'                 => 'gpt-6.2-sol',
    'max_completion_tokens' => 200,
    'temperature'           => 0.7,
]);
```

### The Responses API

`$ai->respond()` sends `POST /responses` and returns the same `Response` object. It exists only in the
`openai` provider — check with `method_exists($ai->getProvider(), 'respond')` before calling it when
the provider comes from configuration.

```php
$answer = $ai->respond('Что такое Joomla ACL?', [
    'max_output_tokens' => 300,
    'store'             => false,        // do not keep the response on the server
]);

echo $answer->getContent();              // text is assembled from the output[] array
```

Read the answer from `getContent()` or from `getMetadata()['output']`; do not rely on the root
`output_text` field, gateways may omit it. `getMetadata()['next_previous_response_id']` holds the id
for the next step of a dialogue. Streaming is refused before the request. Full parameter list:
[OpenAI provider reference](providers/openai.md#responses-api-respond).

### Switching providers

```php
use Joomla\AI\AIFactory;

$providers = [
    'openai'    => AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]),
    'anthropic' => AIFactory::getAI('anthropic', ['api_key' => $params->get('anthropic_api_key')]),
    'ollama'    => AIFactory::getAI('ollama', []),   // local server, no key
];

foreach ($providers as $name => $provider) {
    try {
        echo "\n=== {$name} ===\n";
        echo $provider->chat('What is Joomla?')->getContent() . "\n";
    } catch (\Throwable $e) {
        echo "{$name}: error - " . $e->getMessage() . "\n";
    }
}
```

## Other capabilities

### Image generation

```php
use Joomla\AI\AIFactory;

$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

$image = $ai->generateImage('A sunset over the mountains, flat illustration', [
    'model'         => 'gpt-image-2.5-sunburst',
    'size'          => '1024x1024',
    'output_format' => 'png',
]);

$image->saveFile('sunset.png');
```

Image requests do not take `response_format`: GPT Image models always return base64 and the
library writes the decoded file.

### Text-to-speech

```php
$audio = $ai->speech('Welcome to Joomla! This is a text-to-speech demo.', [
    'voice'           => 'Kore',        // Gemini voice; the default model is a Gemini TTS model
    'response_format' => 'mp3',
]);

$audio->saveFile('welcome.mp3');        // a gateway that answers PCM saves the file as welcome.pcm
```

The default model is `google/gemini-2.5-flash-tts`, a model of an OpenAI-compatible gateway; against
`api.openai.com` pass `model` explicitly. The text limit is 4096 characters. `response_format` is
advisory: the library names the file by the actual content type and reports the difference in
`format_actual` and the `response_format_ignored` note. The OpenAI `/audio/speech` models carry an
announced shutdown on 2027-01-06 in the OpenAI specification.

### Vision

```php
$answer = $ai->vision(
    'What do you see in this image?',
    'https://example.com/your-image.jpg'
);

echo $answer->getContent();
```

## Setting default models

```php
$ai = AIFactory::getAI('openai', ['api_key' => $params->get('openai_api_key')]);

// Session-level default
$ai->setDefaultModel('gpt-6.2-sol');

$response1 = $ai->chat('Hello!');
$response2 = $ai->chat('How are you?');

// Override for a single request
$response3 = $ai->chat('Complex task', ['model' => 'gpt-6.2-sol']);

// Clear the default
$ai->unsetDefaultModel();
```

Precedence: the per-call `model` option, then `setDefaultModel()`, then the provider `model`
option, then the per-capability default of the provider.

## Error handling

Every exception inherits from `Joomla\AI\Exception\AIException`:

```php
use Joomla\AI\Exception\AuthenticationException;
use Joomla\AI\Exception\InvalidArgumentException;
use Joomla\AI\Exception\ProviderException;
use Joomla\AI\Exception\QuotaExceededException;
use Joomla\AI\Exception\RateLimitException;

try {
    $response = $ai->chat('Hello!');
    echo $response->getContent();
} catch (AuthenticationException $e) {
    echo "Authentication failed: check the API key\n";
} catch (RateLimitException $e) {
    echo "Rate limited: retry later\n";
} catch (QuotaExceededException $e) {
    echo "Quota exceeded: check billing\n";
} catch (InvalidArgumentException $e) {
    echo "Invalid parameter: " . $e->getMessage() . "\n";
} catch (ProviderException $e) {
    echo "Provider error: " . $e->getMessage() . "\n";
}
```

A wrong model name is not checked locally: the API returns `400`/`404` and the library raises
`ProviderException`. A request with `stream: true` raises `InvalidArgumentException` before the
HTTP call, because streaming is not supported in 4.1.x.

## Local development with Ollama

1. Install Ollama from <https://ollama.ai/>.
2. Pull a model: `ollama pull llama3`.
3. Call it:

```php
use Joomla\AI\AIFactory;

$ollama = AIFactory::getAI('ollama');

echo $ollama->chat('Hello!', ['model' => 'llama3'])->getContent();
```

## Response object

All methods return `Joomla\AI\Response\Response`:

```php
$response = $provider->chat('Hello!');

echo $response->getContent();       // primary content: text, base64 image, audio bytes
$metadata = $response->getMetadata();
print_r($metadata);                 // model, usage, finish_reason, id, notes about transformed options
echo $response->getProvider();      // "OpenAI", "Anthropic", "Ollama"
$response->saveFile('output.png');  // write the decoded content to a file
```

## Check that it works

After the first call you should see:

- `getContent()` returns text (for a chat) rather than an empty string;
- `getMetadata()['model']` equals the model you sent;
- `getMetadata()['usage']` contains token counters;
- no exception of the `Joomla\AI\Exception` family.

If instead you get `AuthenticationException`, the key is missing or rejected; if you get
`ProviderException` with `400`/`404`, the model name is unknown to the API.

## Next steps

- [OpenAI provider reference](providers/openai.md) — every parameter, default and limit
- [GigaChat provider](providers/gigachat.md) — chat through cloud.ru Foundation Models
- [Overview](overview.md) — architecture of the library

## Troubleshooting

**API key issues**

- Check that the key is passed as the `api_key` option or set as `OPENAI_API_KEY`
  (`CLOUD_RU_API_KEY` for the `gigachat` provider);
- restart the web server after changing environment variables;
- check that the key has credits and access to the model.

**Model issues**

- The library does not validate model names; check the exact id in the provider documentation;
- some models need special access or billing setup.
