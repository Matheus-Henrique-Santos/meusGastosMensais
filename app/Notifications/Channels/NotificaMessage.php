<?php

namespace App\Notifications\Channels;

/** One message for notifica-api's POST /v1/messages. */
final readonly class NotificaMessage
{
    /**
     * @param  'email'|'whatsapp'  $channel
     * @param  array<string, scalar|null>  $data  template variables
     * @param  string  $dedupeKey  same key, same message: notifica-api delivers it once
     */
    public function __construct(
        public string $channel,
        public string $to,
        public string $template,
        public array $data,
        public string $dedupeKey,
    ) {}

    /** @return array{channel: string, to: string, template: string, data: array<string, scalar|null>, dedupe_key: string} */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel,
            'to' => $this->to,
            'template' => $this->template,
            'data' => $this->data,
            'dedupe_key' => $this->dedupeKey,
        ];
    }
}
