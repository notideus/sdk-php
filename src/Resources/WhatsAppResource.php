<?php

declare(strict_types=1);

namespace Notideus\Resources;

use Notideus\Http\ApiClient;

/**
 * WhatsApp messages and sales. The key needs the `whatsapp:send` scope, and
 * `whatsapp:read` to open the files of messages.
 */
final class WhatsAppResource
{
    private readonly WhatsAppMessagesResource $messages;
    private readonly WhatsAppSalesResource $sales;

    public function __construct(ApiClient $api)
    {
        $this->messages = new WhatsAppMessagesResource($api);
        $this->sales = new WhatsAppSalesResource($api);
    }

    public function messages(): WhatsAppMessagesResource
    {
        return $this->messages;
    }

    public function sales(): WhatsAppSalesResource
    {
        return $this->sales;
    }
}
