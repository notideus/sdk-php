# notideus-php

Official PHP SDK for the [Notideus](https://notideus.io) email and WhatsApp API.
MIT licensed.

Requires PHP 8.2+. Built on Guzzle — responses are plain associative
arrays, so payloads from the [API reference](https://notideus.io/docs) work
verbatim.

## Install

```bash
composer require notideus/notideus-php
```

## Quickstart

```php
<?php

use Notideus\NotideusClient;

$notideus = new NotideusClient(getenv('NOTIDEUS_API_KEY'));

$email = $notideus->emails()->send([
    'from' => 'Acme Inc <noreply@acme.com>',
    'to' => ['jane@example.com'],
    'subject' => 'Welcome',
    'html' => '<p>Hi {{name}}</p>',
    'variables' => ['name' => 'Jane'],
    'tags' => ['welcome'],
    'idempotency_key' => 'req-123',
    // Opt into platform open/click tracking for this send:
    'track_opens' => true,
    'track_clicks' => true,
]);
```

## Configuration

```php
new NotideusClient(?string $apiKey = null, array $options = []);
```

| Option        | Type                           | Default                      | Notes                              |
| ------------- | ------------------------------ | ---------------------------- | ---------------------------------- |
| `apiKey`      | `?string` (1st constructor arg) | `null`                      | omit for unauthenticated resources |
| `base_url`    | `string`                       | `https://api.notideus.io`    | override for self-hosting          |
| `timeout`     | `float` (seconds)              | `30.0`                       | request timeout                    |
| `max_retries` | `int`                          | `2`                          | see Retry behavior below           |
| `handler`     | `callable`\|`HandlerStack`\|`null` | Guzzle default stack     | inject a custom Guzzle handler     |

The key is optional: `plans()` and `unsubscribe()` work without one. Calling
an authenticated resource without a key surfaces the API's 401 as a
`NotideusException`.

## Resources

Params and responses use snake_case exactly like the API.

### Emails

```php
$notideus->emails()->send(['from', 'to', 'subject', 'html?', 'text?', 'template_id?', 'variables?', 'tags?', 'headers?', 'reply_to?', 'attachments?', 'idempotency_key?', 'track_opens?', 'track_clicks?']);
$notideus->emails()->sendBatch([['from' => …, 'to' => …, …]]); // up to 100
```

Attach files with `attachments` — at most 10 per email, 10 MiB in total.
`content` is the file's base64; omit `content_type` to let the API derive it
from the filename extension:

```php
$notideus->emails()->send([
    'from' => 'Acme Inc <noreply@acme.com>',
    'to' => ['jane@example.com'],
    'subject' => 'Your invoice',
    'html' => '<p>Your invoice is attached.</p>',
    'attachments' => [
        [
            'filename' => 'facture.pdf',
            'content' => base64_encode(file_get_contents('facture.pdf')),
            'content_type' => 'application/pdf',
        ],
    ],
]);
```

A rejected attachment throws a 400 `NotideusException` whose
`getErrorCode()` (also in `getFields()['attachments']`) is `too_many`,
`too_large`, `empty`, `invalid_filename`, `blocked_type` or `invalid_content`.
When the error is about one file, `getFilename()` names it and `getIndex()` is
its position in `attachments` (both null otherwise).

### Automation events

Send a custom event to start every active automation that matches its name. Provide exactly one recipient: an `email` address or an existing `contact_id`. The `202 Accepted` response confirms asynchronous dispatch, not email delivery.

```php
$result = $notideus->events()->send([
    'event' => 'user.created',
    'email' => 'ada@example.com', // or: 'contact_id' => 'contact-uuid'
    'payload' => ['first_name' => 'Ada', 'plan' => 'Pro'],
    'idempotency_key' => 'signup-42',
]);
```

Top-level payload fields fill matching template variables; `{{email}}` and `{{event_name}}` are built in. Replaying an `idempotency_key` returns the same event with `created: false` and never creates a duplicate run.

### Contacts

Scopes: `contacts:read` for reads, `contacts:write` for changes.

```php
$notideus->contacts()->create(['email', 'properties?', 'list_ids?', 'topic_ids?']);
$notideus->contacts()->get('jane@example.com');
$notideus->contacts()->update('jane@example.com', ['properties' => ['plan' => 'pro']]);
$notideus->contacts()->delete('jane@example.com');
$notideus->contacts()->unsubscribe('jane@example.com');
$notideus->contacts()->resubscribe('jane@example.com');
$notideus->contacts()->bulk([['email', 'properties?', 'list_ids?'], …]); // up to 1000

$page = $notideus->contacts()->list(['limit' => 100, 'status' => 'subscribed']);
if (isset($page['next_cursor'])) {
    $next = $notideus->contacts()->list(['cursor' => $page['next_cursor']]);
}
```

Every contact carries `list_ids`, the [lists](#lists) it belongs to. Set them
from the contact side too:

```php
// create: adds the new contact to these lists
$notideus->contacts()->create(['email' => 'jane@example.com', 'list_ids' => [$betaId]]);

// update: list_ids REPLACES the memberships; [] takes the contact out of every list
$notideus->contacts()->update('jane@example.com', ['list_ids' => [$betaId, $vipId]]);
$notideus->contacts()->update('jane@example.com', ['list_ids' => []]);

// bulk: list_ids only ADDS memberships, it never removes a contact from a list
$notideus->contacts()->bulk([
    ['email' => 'jane@example.com', 'list_ids' => [$betaId]],
    ['email' => 'ada@example.com', 'properties' => ['plan' => 'pro'], 'list_ids' => [$betaId]],
]);
```

A `list_ids` entry that is not one of your lists is a 400 `list_not_found` (on
bulk, that item alone fails).

### Lists

A list is a set of contacts chosen one by one. Scopes: `contacts:read` for
reads, `contacts:write` for changes.

```php
$lists = $notideus->lists()->list();                  // every list (no pagination)
$beta = $notideus->lists()->create(['name' => 'Beta testers']); // 409 list_exists on a taken name
$notideus->lists()->get($beta['id']);                 // includes contact_count
$notideus->lists()->update($beta['id'], ['name' => 'Early access']);
$notideus->lists()->delete($beta['id']);              // the contacts are kept

// members, paginated like contacts()->list()
$page = $notideus->lists()->listContacts($beta['id'], ['limit' => 100, 'status' => 'subscribed']);

// add existing contacts by address (up to 1000), one result per address
$results = $notideus->lists()->addContacts($beta['id'], ['jane@example.com', 'nobody@example.com']);
// [['index' => 0, 'id' => '…'], ['index' => 1, 'error' => ['code' => 'contact_not_found', …]]]

$notideus->lists()->removeContact($beta['id'], 'jane@example.com'); // the contact is kept
```

### Segments

A segment is an audience defined by rules, evaluated live each time it is read
or a broadcast goes out. Scopes: `contacts:read` for reads, `contacts:write`
for changes.

```php
$segment = $notideus->segments()->create([
    'name' => 'Pro customers in France',
    'match' => 'all', // or 'any'; defaults to 'all'
    'conditions' => [ // 1 to 20
        ['field' => 'properties.plan', 'operator' => 'equals', 'value' => 'pro'],
        ['field' => 'properties.country', 'operator' => 'equals', 'value' => 'FR'],
        ['field' => 'lists', 'operator' => 'not_contains', 'value' => $betaId],
    ],
]);

$notideus->segments()->list();                 // every segment, without counts
$segment = $notideus->segments()->get($segment['id']);
$segment['contact_count'];                     // every matching contact, counted now
$segment['subscribed_count'];                  // those a broadcast would reach
$notideus->segments()->update($segment['id'], [ // replaces the whole definition
    'name' => 'Pro customers',
    'conditions' => [['field' => 'properties.plan', 'operator' => 'equals', 'value' => 'pro']],
]);
$notideus->segments()->listContacts($segment['id'], ['limit' => 100]); // matching now, any status
$notideus->segments()->delete($segment['id']);
```

`field` is `email`, `properties.<key>`, `status`, `created_at`, `lists` or
`topics`; `value` is always a string and is left out for `exists` /
`not_exists`. See the [Segments reference](https://notideus.io/docs/api-reference/segments)
for the operators each field takes. An invalid definition throws a 400
`invalid_segment` whose `getFields()` names the faulty part
(`['conditions[0].operator' => 'invalid']`).

### Broadcasts

A broadcast is a marketing email sent to any mix of lists, segments and topics.
Each contact gets it once, and only while `subscribed`. Three scopes split the
lifecycle:

| Scope              | Allows                                                                                   |
| ------------------ | ---------------------------------------------------------------------------------------- |
| `broadcasts:read`  | `list`, `get`, `stats`                                                                   |
| `broadcasts:write` | `create`, `update` and `delete` drafts                                                   |
| `broadcasts:send`  | `send`, `schedule` (and `create` with `scheduled_at`), `unschedule`, `cancel`, `test`; `update` or `delete` a scheduled broadcast |

```php
$page = $notideus->broadcasts()->list(['status' => 'draft', 'limit' => 20]); // { data, next_cursor? }
$draft = $notideus->broadcasts()->create([
    'subject' => 'What\'s new in December',
    'from' => 'Acme <news@acme.com>',
    'html' => '<p>Hi {{first_name}}</p><a href="{{unsubscribe_url}}">Unsubscribe</a>',
    'list_ids' => [$betaId],
    'segment_ids' => [$segment['id']],
]);
$notideus->broadcasts()->get($draft['id']);

// only the fields present change; null clears reply_to, html or template_id
$notideus->broadcasts()->update($draft['id'], ['reply_to' => null, 'segment_ids' => []]);

$notideus->broadcasts()->test($draft['id'], ['marketing@acme.com', 'ceo@acme.com']); // up to 5, 204
$notideus->broadcasts()->schedule($draft['id'], new DateTimeImmutable('2030-01-15 09:00', new DateTimeZone('UTC')));
$notideus->broadcasts()->unschedule($draft['id']); // back to draft
$notideus->broadcasts()->send($draft['id']);       // 202, status "sending"
$notideus->broadcasts()->cancel($otherId);         // a draft or scheduled broadcast
$notideus->broadcasts()->delete($otherId);         // a draft or scheduled broadcast
$stats = $notideus->broadcasts()->stats($draft['id']); // delivered, opens, clicks, open_rate, links, daily…
```

`schedule()` takes an RFC 3339 string or any `DateTimeInterface` (sent as UTC,
e.g. `2030-01-15T09:00:00Z`). The content is either `html` or a
`template_id`, never both, and must contain `{{unsubscribe_url}}`;
`{{<property key>}}` is replaced by the recipient's contact property.

Before a broadcast can leave (`send`, `schedule`, `create` with
`scheduled_at`, or editing a scheduled one), it needs a subject and a `from`
(422 `broadcast_incomplete`, see `getFields()`), then must pass the launch
check: a 422 `broadcast_not_ready` lists every failure in `getIssues()`:

| Issue                      | Fix                                                     |
| -------------------------- | ------------------------------------------------------- |
| `no_audience`              | target at least one list, segment or topic              |
| `sender_domain_unverified` | use a `from` on one of your verified domains            |
| `content_empty`            | set `html` or `template_id`                             |
| `missing_unsubscribe_link` | put `{{unsubscribe_url}}` in the content                |
| `template_deleted`         | the template can no longer be rendered, pick another    |

Sending, scheduling and test sends also need a verified account email (403
`email_not_verified`).

### End to end: from a list to a sent campaign

```php
use Notideus\NotideusClient;
use Notideus\NotideusException;

// A key with contacts:write and broadcasts:write + broadcasts:send.
$notideus = new NotideusClient(getenv('NOTIDEUS_API_KEY'));

// 1. A list for the beta programme.
$beta = $notideus->lists()->create(['name' => 'Beta testers']);

// 2. Upsert contacts straight into it (list_ids only adds memberships here).
$results = $notideus->contacts()->bulk([
    ['email' => 'jane@example.com', 'properties' => ['first_name' => 'Jane', 'plan' => 'pro'], 'list_ids' => [$beta['id']]],
    ['email' => 'john@example.com', 'properties' => ['first_name' => 'John', 'plan' => 'free'], 'list_ids' => [$beta['id']]],
]);
foreach ($results as $item) {
    if (isset($item['error'])) {
        error_log("contact {$item['index']}: {$item['error']['code']}");
    }
}

// 3. The pro-plan testers, as a live segment.
$proBeta = $notideus->segments()->create([
    'name' => 'Pro beta testers',
    'conditions' => [
        ['field' => 'lists', 'operator' => 'contains', 'value' => $beta['id']],
        ['field' => 'properties.plan', 'operator' => 'equals', 'value' => 'pro'],
    ],
]);
$reach = $notideus->segments()->get($proBeta['id'])['subscribed_count'];

// 4. A draft broadcast to that segment.
$broadcast = $notideus->broadcasts()->create([
    'name' => 'Pro beta: new dashboard',
    'subject' => 'Your new dashboard is ready',
    'from' => 'Acme <news@acme.com>',
    'html' => '<p>Hi {{first_name}},</p><p>Your new dashboard is live.</p>'
        . '<p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
    'segment_ids' => [$proBeta['id']],
]);
$notideus->broadcasts()->test($broadcast['id'], 'marketing@acme.com');

// 5. Send it, and explain why if it cannot leave yet.
try {
    $sending = $notideus->broadcasts()->send($broadcast['id']); // status: "sending"
} catch (NotideusException $e) {
    match ($e->getErrorCode()) {
        'broadcast_not_ready' => error_log('fix first: ' . implode(', ', $e->getIssues())),
        'broadcast_incomplete' => error_log('missing: ' . implode(', ', array_keys($e->getFields()))),
        default => throw $e,
    };
}

// Later: delivery and engagement.
$stats = $notideus->broadcasts()->stats($broadcast['id']);
```

### Webhooks

```php
$created = $notideus->webhooks()->create([
    'name' => 'Production API',
    'url' => 'https://example.com/hook',
    'events' => ['email.delivered'],
]);
// $created['secret'] — whsec_…, shown once
$notideus->webhooks()->update($created['endpoint']['id'], [
    'name' => 'Production API',
    'url' => 'https://example.com/hook',
    'events' => ['email.delivered'],
    'status' => 'disabled',
]);
$log = $notideus->webhooks()->deliveries()->list(['endpoint_id' => $created['endpoint']['id']]);
$notideus->webhooks()->deliveries()->redeliver($log['data'][0]['id']);
$events = $notideus->webhooks()->events();
```

### Inbound email

```php
$routes = $notideus->inbound()->routes()->list(); // { data, meta }
$notideus->inbound()->routes()->create(['domain_id' => $domainId, 'recipient' => 'support', 'store' => true]);
$inbox = $notideus->inbound()->messages()->list(['q' => 'billing']);
$raw = $notideus->inbound()->messages()->raw($inbox['data'][0]['id']); // ['contents', 'filename', 'content_type']
```

### WhatsApp

Messages go one at a time from a WhatsApp number connected to your workspace.
The key needs `whatsapp:send`, and `whatsapp:read` to open files.

```php
$messages = $notideus->whatsapp()->messages();

$message = $messages->send([
    'to' => '+33612345678',
    'template' => ['name' => 'order_shipped', 'language' => 'en', 'variables' => ['order_number' => '1042']],
    'idempotency_key' => 'order-1042-shipped', // sent as the Idempotency-Key header
]);
$messages->get($message['id'])['status']; // 'queued', 'sent', 'delivered', 'read', 'failed'…

// Within 24 hours of the person's last message:
$messages->send(['to' => $to, 'text' => 'Your parcel arrives tomorrow.']);
$messages->send(['to' => $to, 'document' => ['url' => 'https://acme.com/1042.pdf', 'filename' => 'Invoice 1042.pdf', 'caption' => 'Your invoice']]);
$messages->send(['to' => $to, 'image' => ['content' => base64_encode(file_get_contents('shoe.png'))]]);
$messages->send(['to' => $to, 'audio' => ['url' => 'https://acme.com/hello.ogg', 'voice' => true]]);
$messages->send(['to' => $to, 'text' => 'When do you want it?', 'buttons' => ['Today', 'Tomorrow']]);
$messages->send(['to' => $to, 'text' => 'Follow your parcel', 'link' => ['text' => 'Open', 'url' => 'https://acme.com/track/1042']]);
$messages->send(['to' => $to, 'location' => ['latitude' => 4.05, 'longitude' => 9.7, 'name' => 'Our shop']]);
$messages->send(['to' => $to, 'contacts' => [['name' => 'Ada Lovelace', 'phones' => ['+33611111111']]]]);
```

A message holds one thing to send: a `template`, a `text`, a file, a `location`
or `contacts`. Only a template can leave more than 24 hours after the person's
last message; anything else then fails with 409 `wa_window_closed`. The
[API reference](https://notideus.io/docs/api-reference/whatsapp-messages) lists
the fields, the files WhatsApp accepts and the error codes.

`id` in the `whatsapp.message.received` webhook lets you react to what a
customer sent, or open its file:

```php
$messages->react($id, '👍'); // '' takes the reaction back

try {
    $file = $messages->file($id); // ['contents', 'filename', 'content_type']
} catch (NotideusException $e) {
    if ($e->getErrorCode() === 'wa_media_pending') {
        // still on its way from WhatsApp: try again in $e->getRetryAfter() seconds
    }
}
```

Send your orders to see what each campaign brings in. `sale` is null when the
buyer is not in your WhatsApp audience, and a `reference` is recorded only once:

```php
$result = $notideus->whatsapp()->sales()->record([
    'to' => '+33612345678', 'amount' => 89.9, 'currency' => 'EUR', 'reference' => '1042',
]); // ['sale', 'created']
```

### Hosted unsubscribe (token-based, unauthenticated)

```php
$info = $notideus->unsubscribe()->info($token);
$notideus->unsubscribe()->unsubscribe($token);            // whole contact
$notideus->unsubscribe()->unsubscribe($token, [$topicId]); // specific topics
$notideus->unsubscribe()->preferences($token, [$topicId]); // desired subscribed set
```

### Plans (unauthenticated)

```php
$catalog = $notideus->plans()->list('fr'); // locale optional
```

## Error handling

Request-level failures throw `Notideus\NotideusException`:

```php
use Notideus\NotideusException;

try {
    $notideus->emails()->send([…]);
} catch (NotideusException $e) {
    if ($e->getErrorCode() === 'from_domain_not_verified') { … }
    if ($e->getErrorCode() === 'rate_limited') {
        $e->getRetryAfter(); // seconds to wait
    }
    $e->getStatus(); // HTTP status
    $e->getReason(); // optional admin note on account_suspended
    $e->getFields(); // ['field' => 'code'] on validation errors, e.g. invalid_segment, broadcast_incomplete
    $e->getIssues(); // failed launch checks on broadcast_not_ready, e.g. ['no_audience']
    $e->getDetails(); // anything else, by name: 'left', 'resets_at'… on wa_allowance_reached
}
```

`getFields()`, `getIssues()` and `getDetails()` return `[]` when the error
carries none.

Batch sends never throw per item — inspect the results instead:

```php
$results = $notideus->emails()->sendBatch([…]);
foreach ($results as $item) {
    if (isset($item['error'])) {
        error_log($item['index'] . ' ' . $item['error']['code'] . ' ' . $item['error']['message']);
    } else {
        error_log($item['index'] . ' ' . $item['id']);
    }
}
```

A whole-batch failure (401, 402 `quota_exceeded`, 400 `batch_too_large`)
still throws.

## Retry behavior

The SDK retries network errors, 5xx and 429 (honoring `Retry-After`) with
exponential backoff — but only idempotent requests: reads/writes other than
POST, sends that include an `idempotency_key` (matching the API's replay
semantics, so a retried send never double-sends), and WhatsApp sales that have a
`reference`. Set `max_retries: 0` to disable. Binary downloads (raw MIME,
attachments, WhatsApp files) are never retried.

## Self-hosting / local development

```php
$notideus = new NotideusClient(getenv('NOTIDEUS_API_KEY'), [
    'base_url' => 'http://localhost:8080',
]);
```

## Development

```bash
composer install
composer test    # phpunit — mocked Guzzle handler, no infra needed
composer lint    # phpcs
composer stan    # phpstan analyse
```

## Releasing

1. Update `version` in `composer.json` and merge to `main`.
2. Create a GitHub Release with tag `v<version>` — it must match
   `composer.json`, the `publish` workflow verifies this and fails otherwise.
3. The `publish` workflow runs the full gate (`composer install`, `lint`,
   `stan`, `test`). There is no publish step and **no secrets at all**:
   Packagist auto-updates the package from the release tag.
4. **One-time setup**: submit the repository on
   [packagist.org](https://packagist.org) (GitHub hook or manual "Update"
   enables auto-sync from tags). Unlike npm, Packagist has no
   registry-existence prerequisite — the very first release can go straight
   through the workflow.
