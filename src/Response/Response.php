<?php

/**
 * Part of the Joomla Framework AI Package
 *
 * @copyright  (C) 2025 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE
 */

namespace Joomla\AI\Response;

use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;
use Joomla\Http\Response as HttpResponse;

/**
 * AI response data object class.
 *
 * @since  __DEPLOY_VERSION__
 */
class Response extends HttpResponse
{
    /**
     * Extensions of the image types recognised by content.
     *
     * @var    array
     * @since  4.1.0
     */
    private const IMAGE_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * Extensions of the audio types recognised by the response MIME type.
     *
     * @var    array
     * @since  4.1.0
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
     * Extensions of the audio types recognised by the requested response format.
     *
     * @var    array
     * @since  4.1.0
     */
    private const AUDIO_FORMAT_EXTENSIONS = [
        'mp3'  => 'mp3',
        'mpeg' => 'mp3',
        'mpga' => 'mp3',
        'opus' => 'opus',
        'ogg'  => 'ogg',
        'aac'  => 'aac',
        'flac' => 'flac',
        'wav'  => 'wav',
        'pcm'  => 'pcm',
        'm4a'  => 'm4a',
        'mp4'  => 'm4a',
        'webm' => 'webm',
    ];

    /**
     * The provider of the response.
     *
     * @var string
     * @since  __DEPLOY_VERSION__
     */
    private string $provider;

    /**
     * The metadata of the response.
     *
     * @var array
     * @since  __DEPLOY_VERSION__
     */
    private array $metadata;

    /**
     * Constructor.
     *
     * @param   string  $content   The content of the response.
     * @param   string  $provider  The provider of the response.
     * @param   array   $metadata  The metadata of the response.
     * @param   int     $status    The status code of the response.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function __construct(string $content, string $provider, array $metadata = [], int $status = 200)
    {
        parent::__construct('php://memory', $status);

        $body = $this->getBody();
        $body->write($content);
        $body->rewind();

        $this->provider = $provider;
        $this->metadata = $metadata;
    }

    /**
     * Get the content of the response.
     *
     * @return string
     * @since  __DEPLOY_VERSION__
     */
    public function getContent(): string
    {
        return (string) $this->getBody();
    }

    /**
     * Save the response content to file(s) based on response format.
     *
     * Расширение файла берётся из фактического содержимого, а не из
     * переданного имени: шлюзы отдают JPEG/WebP в ответ на запрос
     * `b64_json` независимо от того, как потребитель назвал файл.
     * Возвращаются фактические пути сохранённых файлов.
     *
     * @param string $filename  The base filename.
     *
     * @return  array|bool  Сохранённые пути либо false, если запись не удалась.
     * @throws \RuntimeException
     * @since  __DEPLOY_VERSION__
     */
    public function saveFile(string $filename)
    {
        // Create directory if it doesn't exist
        $dir = dirname($filename);
        if (!is_dir($dir)) {
            if (!Folder::create($dir)) {
                throw new \RuntimeException('Failed to create directory: ' . $dir);
            }
        }

        $metadata = $this->getMetadata();
        $format   = $metadata['response_format'] ?? null;
        $content  = $this->getContent();

        // Handle images with base64 data
        if ($format === 'b64_json') {
            $savedFiles = [];
            $imageCount = $metadata['image_count'] ?? 1;
            $dir = Path::clean(dirname($filename));
            $baseName = pathinfo($filename, PATHINFO_FILENAME);
            $ext = pathinfo($filename, PATHINFO_EXTENSION) ?: 'png';

            if ($imageCount === 1) {
                $decodedContent = base64_decode($content);
                $file = $this->applyImageExtension($filename, $decodedContent);

                if (File::write($file, $decodedContent)) {
                    $savedFiles[] = $file;
                }
            } else {
                $data = json_decode($content, true);
                foreach ($data as $index => $b64) {
                    $file = Path::clean($dir . '/' . $baseName . '_' . ($index + 1) . '.' . $ext);
                    $decodedContent = base64_decode($b64);
                    $file = $this->applyImageExtension($file, $decodedContent);

                    if (File::write($file, $decodedContent)) {
                        $savedFiles[] = $file;
                    }
                }
            }
            return $savedFiles;
        }

        // Handle images with URLs
        if ($format === 'url') {
            $imageCount = $metadata['image_count'] ?? 1;
            $data = json_decode($content, true);

            $lines = [];
            if ($imageCount === 1) {
                $lines[] = "  Image URL: " . $content;
            } elseif (is_array($data)) {
                foreach ($data as $index => $url) {
                    if (is_array($url) && isset($url['url'])) {
                        $url = $url['url'];
                    }
                    $lines[] = "  Image " . ($index + 1) . ": " . $url;
                }
            }

            if (!empty($lines)) {
                if (File::write($filename, implode(PHP_EOL, $lines))) {
                    return [$filename];
                }
            }
        }

        // For binary content (like audio files)
        if (isset($metadata['data_type']) && $metadata['data_type'] === 'binary_audio') {
            // Аудио-поток (mp3/opus/pcm) сигнатуры не даёт — расширение
            // берётся из MIME ответа (content_type) либо из запрошенного формата.
            $file = $this->applyAudioExtension($filename, $metadata);

            if (File::write($file, $content)) {
                return [$file];
            }
        }

        // For all other content
        if ($content !== '') {
            if (File::write($filename, $content)) {
                return [$filename];
            }
        }

        return false;
    }

    /**
     * Get the metadata of the response.
     *
     * @return  array  The metadata of the response.
     * @since  __DEPLOY_VERSION__
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Get the provider of the response.
     *
     * @return  string  The provider of the response.
     * @since  __DEPLOY_VERSION__
     */
    public function getProvider(): string
    {
        return $this->provider;
    }

    /**
     * Подставить расширение изображения по фактическому содержимому.
     *
     * Если тип определить не удалось, имя возвращается без изменения —
     * прежнее поведение «расширение как в имени» сохраняется.
     *
     * @param   string  $filename  Имя файла, предложенное потребителем.
     * @param   string  $data      Бинарное содержимое файла.
     *
     * @return  string  Имя файла с верным расширением либо исходное имя.
     * @since   4.1.0
     */
    private function applyImageExtension(string $filename, string $data): string
    {
        if ($data === '') {
            return $filename;
        }

        $mimeType = $this->detectImageMimeType($data);

        if ($mimeType === null) {
            return $filename;
        }

        return $this->setExtension($filename, self::IMAGE_EXTENSIONS[$mimeType]);
    }

    /**
     * Подставить расширение аудио по MIME из ответа либо по запрошенному формату.
     *
     * @param   string  $filename  Имя файла, предложенное потребителем.
     * @param   array   $metadata  Метаданные ответа.
     *
     * @return  string  Имя файла с верным расширением либо исходное имя.
     * @since   4.1.0
     */
    private function applyAudioExtension(string $filename, array $metadata): string
    {
        $extension   = null;
        $contentType = $metadata['content_type'] ?? null;

        if (is_string($contentType) && isset(self::AUDIO_MIME_EXTENSIONS[$contentType])) {
            $extension = self::AUDIO_MIME_EXTENSIONS[$contentType];
        }

        if ($extension === null && isset($metadata['format']) && is_string($metadata['format'])) {
            $extension = self::AUDIO_FORMAT_EXTENSIONS[strtolower($metadata['format'])] ?? null;
        }

        if ($extension === null) {
            return $filename;
        }

        return $this->setExtension($filename, $extension);
    }

    /**
     * Определить MIME-тип изображения по его бинарному содержимому.
     *
     * Сначала проверяются сигнатуры основных форматов (дешево и не зависит
     * от наличия расширения fileinfo), затем fileinfo — для остальных типов,
     * но только тех, для которых есть расширение в IMAGE_EXTENSIONS.
     *
     * @param   string  $data  Бинарное содержимое.
     *
     * @return  string|null  MIME-тип либо null, если тип не определён.
     * @since   4.1.0
     */
    private function detectImageMimeType(string $data): ?string
    {
        $header = substr($data, 0, 16);

        if (strncmp($header, "\x89PNG\r\n\x1a\n", 8) === 0) {
            return 'image/png';
        }

        if (strncmp($header, "\xFF\xD8", 2) === 0) {
            return 'image/jpeg';
        }

        if (strncmp($header, 'GIF87a', 6) === 0 || strncmp($header, 'GIF89a', 6) === 0) {
            return 'image/gif';
        }

        if (strncmp($header, 'RIFF', 4) === 0 && substr($header, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        if (class_exists('finfo')) {
            $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);

            if (is_string($mimeType) && isset(self::IMAGE_EXTENSIONS[$mimeType])) {
                return $mimeType;
            }
        }

        return null;
    }

    /**
     * Заменить расширение в имени файла.
     *
     * @param   string  $filename   Имя файла.
     * @param   string  $extension  Новое расширение без точки.
     *
     * @return  string  Имя файла с новым расширением.
     * @since   4.1.0
     */
    private function setExtension(string $filename, string $extension): string
    {
        $current = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        // Уже верное расширение (в том числе `.jpeg` для JPEG) — имя не трогаем.
        if ($current === $extension || ($extension === 'jpg' && $current === 'jpeg')) {
            return $filename;
        }

        $baseName = pathinfo($filename, PATHINFO_FILENAME);
        $dir      = dirname($filename);

        if ($dir === '' || $dir === '.') {
            return $baseName . '.' . $extension;
        }

        return $dir . '/' . $baseName . '.' . $extension;
    }
}
