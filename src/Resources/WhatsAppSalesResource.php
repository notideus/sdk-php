<?php

declare(strict_types=1);

namespace Notideus\Resources;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Notideus\Http\ApiClient;

final class WhatsAppSalesResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Records what someone bought, so that the results show what each campaign
     * brings in.
     *
     * - `reference` is your order number: the same one is recorded only once, so
     *   the request is safe to repeat.
     * - `sold_at` is an RFC 3339 string or any DateTimeInterface, within the last
     *   12 months; now when omitted.
     * - `campaign_id` is the campaign behind the sale. When omitted, the last one
     *   the person received in the week before gets the credit; '' credits none.
     *
     * `sale` is null when the buyer is not in your WhatsApp audience: nothing is
     * kept. `created` is also false when the reference was already recorded.
     *
     * @param array{
     *     to: string,
     *     amount: float|int,
     *     currency: string,
     *     reference?: string,
     *     note?: string,
     *     sold_at?: string|DateTimeInterface,
     *     campaign_id?: string
     * } $params
     * @return array{
     *     sale: array{
     *         id: string,
     *         amount: float|int,
     *         currency: string,
     *         reference: string,
     *         note: string,
     *         person_id: string|null,
     *         campaign_id: string|null,
     *         sold_at: string
     *     }|null,
     *     created: bool
     * }
     */
    public function record(array $params): array
    {
        $soldAt = $params['sold_at'] ?? null;
        if ($soldAt instanceof DateTimeInterface) {
            $params['sold_at'] = DateTimeImmutable::createFromInterface($soldAt)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }
        /**
         * @var array{
         *     sale: array{
         *         id: string,
         *         amount: float|int,
         *         currency: string,
         *         reference: string,
         *         note: string,
         *         person_id: string|null,
         *         campaign_id: string|null,
         *         sold_at: string
         *     }|null,
         *     created: bool
         * } $result
         */
        $result = $this->api->request('POST', '/v1/whatsapp/sales', [
            'body' => $params,
            'idempotent' => trim($params['reference'] ?? '') !== '',
        ]);

        return $result;
    }
}
