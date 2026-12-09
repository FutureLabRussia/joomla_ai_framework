## Overview

The AI package provides an abstraction layer to access the services of several AI providers. It provides a unified, provider-agnostic interface for integrating multiple AI services into your applications. Instead of learning different SDKs and handling varying response formats, you write code once and switch providers by changing configuration.

Official provider API references:
- OpenAI: https://platform.openai.com/docs/api-reference
- Anthropic: https://docs.anthropic.com/claude/docs
- Ollama: https://github.com/ollama/ollama/blob/main/docs/api.md

## Supported Providers

| Provider | Chat | Vision | Images | Audio | Embeddings | Moderation | Models |
|----------|------|--------|---------|-------|------------|------------|---------|
| **OpenAI** | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| **Anthropic** | ✓ | ✓ | - | - | - | - | ✓ |
| **Ollama** | ✓ | - | - | - | - | - | ✓ |
| **GigaChat** (cloud.ru) | ✓ | - | - | - | - | - | ✓ |

GigaChat supports chat only. Its `vision()` is inherited from the previous implementation and is not
verified against cloud.ru; the image, audio and embedding methods are stubs that raise
`ProviderException` `501` `CAPABILITY_NOT_SUPPORTED` without an HTTP request.

## Architecture

### Core Components

**Interfaces** (`/src/Interface/`)
Define the interfaces that providers implement:
- [`ProviderInterface`](../src/Interface/ProviderInterface.php) - Base provider contract
- [`ChatInterface`](../src/Interface/ChatInterface.php) - Text conversation
- [`ImageInterface`](../src/Interface/ImageInterface.php) - Image generation, editing, variations
- [`AudioInterface`](../src/Interface/AudioInterface.php) - Speech synthesis, transcription, translation
- [`EmbeddingInterface`](../src/Interface/EmbeddingInterface.php) - Vector embeddings
- [`ModelInterface`](../src/Interface/ModelInterface.php) - Model management and capabilities
- [`ModerationInterface`](../src/Interface/ModerationInterface.php) - Content safety

**Abstract Provider** (`/src/AbstractProvider.php`)
Centralizes common functionality:
- HTTP client management (GET, POST, DELETE, multipart)
- Error mapping (401→Auth, 429→RateLimit/Quota, etc.)
- JSON response parsing

**AI Factory** (`/src/AIFactory.php`)
Centralized provider instantiation and management:
- `getAI($provider, $options)` - Creates provider instances by name
- Provider registry with the names `openai`, `anthropic`, `ollama`, `lmstudio`, `gigachat`
  (`getAvailableProviders()` returns them in this order)
- `isProviderAvailable($provider)` - Checks a name without instantiating the provider
- Simplifies provider switching and configuration management

`lmstudio` is a chat-only provider. `gigachat` talks to the OpenAI-compatible endpoint of
cloud.ru Foundation Models (`https://foundation-models.api.cloud.ru/v1`, key `CLOUD_RU_API_KEY`);
the native GigaChat OAuth flow of Sber is not implemented in 4.2.0. See the
[GigaChat provider page](providers/gigachat.md).

**AI Class** (`/src/AI.php`)
- Wrapper providing access to all AI capabilities.
- `__call()` proxies any public method of the provider, so `$ai->respond()` reaches
  `OpenAIProvider::respond()` (`POST /responses`, 4.1.0). The method exists only in that provider —
  check `method_exists($ai->getProvider(), 'respond')` when the provider is configurable.

**Response Object** (`/src/Response/Response.php`)
Unified response wrapper that extends Joomla's HttpResponse:
- `getContent()` - Primary result (text, base64 image, binary audio)
- `getMetadata()` - Normalized provider details (model, usage, formats)
- `getProvider()` - Provider name ("OpenAI", "Anthropic", "Ollama")
- `saveFile($path)` - Method to save the generated output

**Providers** (`/src/Provider/`)
- [`OpenAIProvider`](../src/Provider/OpenAIProvider.php) - Implements methods related to OpenAI
- [`AnthropicProvider`](../src/Provider/AnthropicProvider.php) - Implements methods related to Anthropic
- [`OllamaProvider`](../src/Provider/OllamaProvider.php) - Implements methods related to Ollama
- [`LmstudioProvider`](../src/Provider/LmstudioProvider.php) - Chat against a local LM Studio server
- [`GigaChatProvider`](../src/Provider/GigaChatProvider.php) - Chat through the OpenAI-compatible
  cloud.ru Foundation Models endpoint; image, audio and embedding methods are `501` stubs

### Exception Hierarchy

All exceptions inherit from [`AIException`](../src/Exception/AIException.php):
- [`AuthenticationException`](../src/Exception/AuthenticationException.php)
- [`RateLimitException`](../src/Exception/RateLimitException.php)
- [`QuotaExceededException`](../src/Exception/QuotaExceededException.php)
- [`ProviderException`](../src/Exception/ProviderException.php)
- [`InvalidArgumentException`](../src/Exception/InvalidArgumentException.php)
- [`UnserializableResponseException`](../src/Exception/UnserializableResponseException.php)

## Key Design Principles

### Provider Abstraction
```php
// Same interface, different providers
$openai = AIFactory::getAI('openai', ['api_key' => $key]);
$anthropic = AIFactory::getAI('anthropic', ['api_key' => $anthropic_key]);

// Identical usage
$response1 = $openai->chat("Hello!");
$response2 = $anthropic->chat("Hello!");
```

### Unified Response Format
```php
$response = $provider->chat("Hello!");
echo $response->getContent();      // "Hello! How can I help you today?"
echo $response->getProvider();     // "OpenAI"
$metadata = $response->getMetadata();
echo $metadata['model'];           // "gpt-6.2-sol"

```

### Default Model Management
Flexible precedence system for model selection with four levels of fallback:

1. **Per-call `options['model']`** - Highest priority
2. **Provider default via `setDefaultModel()`** - Session-level default
3. **Constructor option `'model'`** - Provider-level configuration
4. **Method-specific fallback** - Built-in defaults per capability

In 4.2.0 the OpenAI provider defaults are `gpt-6.2-sol` (chat and vision),
`gpt-image-2.5-sunburst` (image generation, editing and variation),
`google/gemini-2.5-flash-tts` (speech), `gpt-transcribe` (transcription and step 1 of `translate()`),
`gpt-6.2-sol` (step 2 of `translate()`) and `omni-moderation-latest` (moderation). Embeddings have no
applied default: `createEmbeddings()` takes the model as a required argument, and `whisper-1` remains
the default of the legacy `/audio/translations` path only. See
[the OpenAI provider reference](providers/openai.md#default-models) for the full table.

### File Handling
Streamlined output persistence:
```php
// Images
$image = $provider->generateImage("A sunset");
$image->saveFile('sunset.png');

// Audio
$audio = $provider->speech("Hello world");
$audio->saveFile('greeting.mp3');
```

## Next Steps

- **[Getting Started](getting-started.md)** - Installation and first requests
- **[Provider Guides](providers/)** - Provider-specific documentation
