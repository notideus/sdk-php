<?php

declare(strict_types=1);

namespace Notideus\Resources;

use Notideus\Http\ApiClient;

/**
 * A file is `['url' => 'https://…']` or `['content' => base64_encode($bytes)]`,
 * with an optional `content_type` and `filename`. A request weighs 8 MB at
 * most: give a `url` for a file over 5 MB.
 *
 * @phpstan-type File array{url?: string, content?: string, content_type?: string, filename?: string}
 * @phpstan-type MediaFile array{
 *     url?: string, content?: string, content_type?: string, filename?: string, caption?: string
 * }
 * @phpstan-type AudioFile array{
 *     url?: string, content?: string, content_type?: string, filename?: string, voice?: bool
 * }
 * @phpstan-type Message array{
 *     id: string,
 *     conversation_id: string,
 *     status: string,
 *     type: string,
 *     created_at: string,
 *     delivered_at: string|null,
 *     read_at: string|null,
 *     error?: array{code: int, message: string}
 * }
 */
final class WhatsAppMessagesResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Queues one message, holding one thing to send: a `template`, a `text`, a
     * file, a `location` or `contacts`. Only a template can leave more than 24
     * hours after the person's last message.
     *
     * - `buttons`, `link`, `form_id` or `request_location` goes under a `text`.
     * - `image`, `video` or `document` goes alone, or above `buttons` (three at
     *   most) or a `link`; the message is then written in `text`, not `caption`.
     * - `idempotency_key` is sent as the `Idempotency-Key` header: the same key
     *   returns the first message and sends nothing, even if that one failed.
     *
     * @param array{
     *     to: string,
     *     from?: string,
     *     name?: string,
     *     reply_to?: string,
     *     template?: array{name: string, language?: string, variables?: array<string>, media?: File},
     *     text?: string,
     *     buttons?: list<string>,
     *     link?: array{text: string, url: string},
     *     form_id?: string,
     *     request_location?: bool,
     *     image?: MediaFile,
     *     video?: MediaFile,
     *     document?: MediaFile,
     *     audio?: AudioFile,
     *     sticker?: File,
     *     location?: array{latitude: float, longitude: float, name?: string, address?: string},
     *     contacts?: list<array{
     *         name: string, phones: list<string>, email?: string, company?: string, url?: string
     *     }>,
     *     idempotency_key?: string|null
     * } $params
     * @return Message
     */
    public function send(array $params): array
    {
        $key = $params['idempotency_key'] ?? null;
        unset($params['idempotency_key']);
        if (isset($params['template']['variables'])) {
            // An object even when empty, which PHP would write as a JSON list.
            $params['template']['variables'] = (object) $params['template']['variables'];
        }
        /** @var Message $result */
        $result = $this->api->request('POST', '/v1/whatsapp/messages', [
            'body' => $params,
            'idempotency_key' => $key,
        ]);

        return $result;
    }

    /**
     * A message the workspace sent, with its current status.
     *
     * @return Message
     */
    public function get(string $id): array
    {
        /** @var Message $result */
        $result = $this->api->request('GET', self::path($id));

        return $result;
    }

    /**
     * Puts an emoji on a message a customer sent; an empty string takes it back.
     *
     * @return array{id: string, emoji: string}
     */
    public function react(string $id, string $emoji): array
    {
        /** @var array{id: string, emoji: string} $result */
        $result = $this->api->request('POST', self::path($id) . '/react', ['body' => ['emoji' => $emoji]]);

        return $result;
    }

    /**
     * Downloads the photo, video, sound or document of a message (scope
     * `whatsapp:read`). A file that just arrived may throw a 409
     * `wa_media_pending`: call again after getRetryAfter() seconds.
     *
     * @return array{contents: string, filename: string, content_type: string}
     */
    public function file(string $id): array
    {
        return $this->api->requestBinary(self::path($id) . '/file');
    }

    private static function path(string $id): string
    {
        return '/v1/whatsapp/messages/' . rawurlencode($id);
    }
}
