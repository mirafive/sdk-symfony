# MIRA FIVE for Symfony

[MIRA FIVE](https://mirafive.io) for Symfony 7.4 LTS and 8: revenue attribution and analytics by
Cloo GmbH, compliant with GDPR and TDDDG. One bundle for both sides of your app:

- **Server events:** inject `MiraFive\Mira` for events, revenue and touchpoints only your server
  knows. They are sent after the response (`kernel.terminate`), or handed to Messenger. In an outage
  they wait on your disk, and a later request sends them.
- **The browser SDK:** `{{ mirafive_script() }}` prints the script tag with your public key and the
  consent mode you choose.
- **Tests:** `mirafive.test: true` records instead of sending, with assertions.

It builds on [`mirafive/sdk-php`](https://github.com/mirafive/sdk-php); everything documented
there works here too. PHP 8.3 or newer.

## Install

```sh
composer require mirafive/sdk-symfony
```

Register the bundle in `config/bundles.php` if Flex did not:

```php
return [
    // …
    MiraFive\Symfony\MiraFiveBundle::class => ['all' => true],
];
```

Add the project's keys (MIRA FIVE dashboard, Settings, Sources) to `.env.local` or your secrets:

```dotenv
MIRAFIVE_SECRET_KEY=mira_sk_…
MIRAFIVE_PUBLIC_KEY=mira_pk_…
```

Then check them: the ingest answers whether the key works, and stores nothing.

```sh
bin/console mirafive:check
```

No configuration file is needed; the bundle reads the variables above.

## Quickstart

**1. The browser SDK.** In `templates/base.html.twig`, inside `<head>`:

```twig
{{ mirafive_script() }}
```

It follows your consent banner (CMP) by default and tracks page views, engagement, outbound
clicks, downloads and form submits on its own.

**2. Who the user is.** For example after login:

```php
use MiraFive\Mira;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

#[AsEventListener]
final readonly class IdentifyOnLogin
{
    public function __construct(private Mira $mira) {}

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        $this->mira->identify(
            userId: $user->getUserIdentifier(),
            traits: ['plan' => $user->getPlan()],
            externalIds: ['stripe_customer' => $user->getStripeCustomerId()], // links Stripe's money to this user
        );
    }
}
```

**3. What only your server knows.** Inject `MiraFive\Mira` anywhere:

```php
use MiraFive\Mira;

final class InvoicePaidHandler
{
    public function __construct(private readonly Mira $mira) {}

    public function __invoke(Invoice $invoice): void
    {
        // Money, in integer minor units: 4900 is 49.00 EUR.
        $this->mira->revenue(
            amount: $invoice->totalCents(),
            currency: $invoice->currency(),
            userId: $invoice->userId(),
            entryId: 'stripe:'.$invoice->stripeId(),                     // the Stripe connector's copy counts once
            eventId: Mira::eventIdFor('invoice:'.$invoice->id().':paid'), // a retried message counts once
        );
    }
}
```

Events wait in memory and leave after the response was sent, after a console command, after each
Messenger message, and on `kernel.reset` in worker runtimes (FrankenPHP, RoadRunner).

## Configuration

Every option has a default; create `config/packages/mirafive.yaml` only to change one:

```yaml
mirafive:
  enabled: true # false: nothing leaves the app, mirafive_script() prints nothing
  secret_key: "%env(default::MIRAFIVE_SECRET_KEY)%"
  public_key: "%env(default::MIRAFIVE_PUBLIC_KEY)%"
  host: "%env(default::MIRAFIVE_HOST)%" # empty: https://events.mirafive.io
  messenger: null # true (messenger.default_bus) or a bus id: send batches through Messenger
  cache: cache.app # a PSR-6 or PSR-16 pool that shares the delivery breaker; null for none
  spool: null # where events wait in an outage: a directory; null: a private temporary one; false: memory only
  script:
    src: null # default: the MIRA FIVE CDN, or {host}/sdk/v2/mira.js for another host
    integrity: null # a pinned release's sha384-… hash, with src set to that release's own URL
    consent: auto # auto, granted, denied, analytics, shopify
    autocapture: true # false, or parts to turn off: { forms: false, outbound: false }
  timeout_ms: 3000
  flush_deadline_ms: 3000
  max_retries: 2
  test: false # record instead of sending (see Testing)
```

Without a secret key nothing is sent and nothing is logged, which keeps local development quiet;
`bin/console mirafive:check` tells you why.

Sharing the delivery breaker through `cache` needs `psr/simple-cache` next to `symfony/cache`
(`composer require psr/simple-cache`); without it, each PHP process keeps its own breaker.

## API

Inject `MiraFive\Mira`. All methods take named arguments and never throw: problems are logged as
warnings on the `mirafive` Monolog channel.

| Method                                                                                        | What it sends                                                                                                                                       |
| --------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| `track(event, userId, anonymousId, properties, …)`                                            | A custom event. Names starting with `$` are reserved                                                                                                |
| `identify(userId, traits, externalIds, …)`                                                    | Who the user is. PII traits are encrypted at rest. `externalIds`: `stripe_customer`, `revenuecat_app_user`, `shopify_customer`, `shopware_customer` |
| `group(groupId, userId, traits, …)`                                                           | The company or account a user belongs to                                                                                                            |
| `revenue(amount, currency, entryId, entryKind, refundOf, product, subscription, …)`           | One revenue ledger entry, in integer minor units                                                                                                    |
| `touchpoint(kind, userId, channel, source, medium, campaign, answer, code, …)`                | A touchpoint that is not a visit: a survey answer, an offline contact, a code                                                                       |
| `retract(eventId, reason)`                                                                    | Withdraws an event sent before: a lead your CRM marked as spam                                                                                      |
| `with(userId, anonymousId, consent, context)`                                                 | A client with these defaults; the call's own values win                                                                                             |
| `Mira::eventIdFor('order:123:paid')`                                                          | A stable event id from your own key, identical in every MIRA FIVE SDK                                                                               |
| `flush()`                                                                                     | Sends now                                                                                                                                           |

Every event method also takes `eventId`, `timestamp` (a date, epoch seconds or milliseconds, or an
ISO string; past dates are fine for backfills), `consent` and `context` (`ip`, `userAgent`, `page`, `app`,
`locale`, `timezone`, `location`). The [sdk-php README](https://github.com/mirafive/sdk-php#api-reference)
documents every argument.

To send the request's IP (for geo, never stored) and user agent with every event:

```php
$mira = $this->mira->with(context: [
    'ip' => $request->getClientIp(),
    'userAgent' => $request->headers->get('User-Agent'),
]);
$mira->track(event: 'report_exported', userId: $user->getUserIdentifier());
```

### Revenue

```php
// A subscription payment (the first one and every renewal).
$this->mira->revenue(
    amount: 999,
    currency: 'EUR',
    userId: 'user_42',
    entryId: 'revenuecat:txn_1000000123',
    product: 'premium_monthly',
    subscription: ['id' => 'sub_42', 'interval' => 'month'], // or intervalCount, periodStart, periodEnd
);

// A refund takes the money back, and the credit of the channels that earned it.
$this->mira->revenue(
    amount: -999,
    currency: 'EUR',
    userId: 'user_42',
    entryKind: 'refund',
    entryId: 'revenuecat:txn_1000000123:refund',
    refundOf: 'revenuecat:txn_1000000123',
);
```

`entryKind` is `charge` (the default), `subscription_payment` (the default with `subscription`),
`refund` (the default for a negative amount), `dispute` or `dispute_won`. `amount` is what the
customer paid, VAT included. `19.99` is refused: send `1999`.

### Touchpoints

```php
// "How did you hear about us?" on your sign-up form.
$this->mira->touchpoint(
    kind: 'survey',
    userId: $user->getUserIdentifier(),
    source: $form->get('heardFrom')->getData(),     // podcast, instagram, a friend, …
    answer: $form->get('heardFromText')->getData(), // passes MIRA's PII guard
    eventId: Mira::eventIdFor('survey:'.$user->getUserIdentifier()),
);

// A trade fair contact from your CRM.
$this->mira->touchpoint(kind: 'offline', userId: 'user_42', channel: 'referral', source: 'trade_fair_2026', externalRef: 'hubspot:123');
```

A touchpoint needs a user or anonymous id and a `channel` or a `source`. Kinds: `survey`,
`offline`, `code`, `custom`.

## Consent tiers

Server events default to `not_applicable`: a paid invoice is a fact of your business. For events
that describe what a visitor did, pass what your consent banner recorded:

```php
$this->mira->track(event: 'search', userId: $id, consent: ['analytics' => true, 'marketing' => false]);
// or MiraFive\Consent::granted(), Consent::analyticsOnly(), Consent::denied()
```

| `consent` on the event                           | Tier    | What MIRA keeps                                                                               |
| ------------------------------------------------ | ------- | --------------------------------------------------------------------------------------------- |
| `not_applicable` (default), no `userId`          | T1      | The event, `anonymous_id` if given, geo from `context.ip` (the IP is discarded)               |
| `not_applicable` with `userId`                   | T2      | Plus `user_id`, traits (PII traits encrypted at rest), revenue per person                     |
| `{ analytics: 'granted' }`                       | T1 / T2 | As above                                                                                      |
| `{ analytics: 'granted', marketing: 'granted' }` | T3      | Plus click ids, and later forwarding to ad platforms                                          |
| `{ analytics: 'denied' \| 'unknown' }`           | T0      | No `user_id`, `anonymous_id` or `session_id`: the event counts, but is not linked to a person |

The browser SDK printed by `mirafive_script()` follows your consent banner itself (`consent: auto`).

## The script tag

```twig
{{ mirafive_script() }}
{{ mirafive_script({ consent: 'analytics', autocapture: { forms: false }, nonce: csp_nonce('script') }) }}
```

| Option        | Default                    | Meaning                                                                                                 |
| ------------- | -------------------------- | ------------------------------------------------------------------------------------------------------- |
| `consent`     | `script.consent`, `auto`   | `auto` follows the CMP; `granted`, `denied`, `analytics` (analytics yes, marketing no), or `shopify`    |
| `autocapture` | `script.autocapture`, true | `false` turns off all automatic events; or parts: `spa`, `engagement`, `outbound`, `downloads`, `forms` |
| `src`, `host` | from the config            | Where the SDK loads from and where it sends                                                             |
| `integrity`   | `script.integrity`         | Subresource Integrity of a pinned release; needs `src` set to that release's own URL                    |
| `debug`       | `false`                    | Logs what the SDK does to the browser console                                                           |
| `nonce`       | (none)                     | A Content Security Policy nonce for both tags                                                           |

It prints the tag the MIRA FIVE dashboard shows: a stub that queues `mira(…)` calls made before the
SDK has loaded, then the SDK from its current major version (`/sdk/v2/mira.js`), which gets fixes
but never a breaking release. Nothing is printed with `enabled: false` or without a public key. It
never breaks a page: a secret key, an unknown option or anything else that goes wrong prints
nothing and is logged as an error, and `bin/console mirafive:check` names it.

### An order and the visit it came from

A signed-in customer's events join by `userId`. For everyone else, `anonymousId` joins a server event
to the visitor in the browser, and with it to the ad or link that brought them. The script tag has the
id in `window.mira.anonymousId`, once the visitor allowed one. Send it with the form that leads to
the order:

```twig
<form id="checkout" method="post" action="/checkout">
  <input type="hidden" name="mira_id">
</form>
<script nonce="{{ csp_nonce('script') }}">
  document.getElementById("checkout").addEventListener("submit", (event) => {
    event.target.elements.mira_id.value = window.mira?.anonymousId ?? "";
  });
</script>
```

```php
// The amount comes from your own order, never from the request.
$this->mira->revenue(amount: $order->getTotal(), currency: 'EUR', entryId: 'shop:order:'.$order->getId(), anonymousId: $request->request->getString('mira_id'));
```

## Messenger and worker runtimes

To keep delivery off your web servers, send batches through Messenger:

```yaml
# config/packages/mirafive.yaml
mirafive:
  messenger: true # or the id of another bus

# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      mirafive: "%env(MESSENGER_TRANSPORT_DSN)%"
    routing:
      MiraFive\Symfony\Messenger\DeliverBatch: mirafive
```

Each batch becomes a `DeliverBatch` message. It carries no key: the worker sends with its own
`MIRAFIVE_SECRET_KEY`, so set it on workers too. While the ingest cannot be reached, Messenger tries
the message again for a day, whatever the transport's `retry_strategy` says: after 10 seconds at
first, every hour at the end, with the same events and sequence number, so a message handled twice
is counted once. After that, or when the ingest refuses the batch for good or the worker has no key,
it goes to the failure transport. Configure one (`framework.messenger.failure_transport`): without it
Messenger drops the message.

In worker runtimes (FrankenPHP, RoadRunner, Swoole), the client flushes on `kernel.terminate` and
on `kernel.reset` between requests.

### Outages

When the ingest, the network or your Messenger transport is down, events are written to a directory
on this server. The next request that delivers an event of its own sends them too, with the same
event ids and times, so nothing counts twice. An app that rarely sends events can call
`$mira->flush()` from a cron command.

By default the directory lies in the system's temporary directory, where only PHP's own user can read
it. That one outlives a deployment and `cache:clear`, but maybe not a restart of the server. If you
have a directory that outlives both, name it:

```yaml
mirafive:
  spool: "%kernel.project_dir%/var/mirafive" # share it between releases, like var/log
```

Lost is only what the disk does not take or does not survive: a full disk (the log names the
events), a process that is killed before it sent, a container that is removed. There, mount the
directory or use Messenger. The [sdk-php README](https://github.com/mirafive/sdk-php#outages) has the
whole list. The files hold the events as they are sent, personal data included, and never a key.

## Erasing a person (GDPR Art. 17)

```php
use MiraFive\Mira;
use MiraFive\MiraError;

public function eraseCustomer(Mira $mira, string $customerId): void
{
    $proof = $mira->deletePerson($customerId);
    $proof->requestId; // the deletion request, listed in the project's privacy log
    $proof->deleted;   // rows deleted per table
}
```

It erases the person with the same effect as the dashboard's People page: events, devices, traits,
ids in other systems and touchpoints. Revenue stays in the totals, without the person. Unlike the
event methods it runs now and throws a `MiraFive\MiraError`, so call it from a Messenger handler
and let Messenger retry what can succeed later: `$error->retryable` is true for a busy or
unreachable ingest, false for a wrong key or a bad id (throw `UnrecoverableMessageHandlingException`
then). The erasure is idempotent: an unknown or already erased person returns zero rows, so a retry
is always safe. Events that name the person afterwards are refused for 30 days: stop sending them.
See [`deletePerson`](https://github.com/mirafive/sdk-php#deletepersonstring-userid-personerasure) in
the sdk-php README. With `test: true` the client answers it with an empty proof.

## Testing

```yaml
# config/packages/mirafive.yaml
when@test:
  mirafive:
    test: true
```

```php
use MiraFive\Symfony\Test\InteractsWithMira;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CheckoutTest extends WebTestCase
{
    use InteractsWithMira;

    public function testCheckoutRecordsRevenue(): void
    {
        $client = static::createClient();
        $client->request('POST', '/checkout', ['plan' => 'pro']);

        static::mira()->assertTracked('checkout_completed');
        static::mira()->assertRevenue(fn (array $event) => $event['revenue']['amount'] === 4900);
        static::mira()->assertNoErrors();
    }
}
```

With `test: true` the client records instead of sending (no key needed). Input is checked exactly as
in production, so an event the ingest would refuse fails the test. `static::mira()` is a
`MiraFive\Testing\MiraFake`: `assertTracked(name, callback|times)`, `assertNotTracked`,
`assertIdentified`, `assertGrouped`, `assertRevenue`, `assertTouchpoint`, `assertNothingTracked`,
`assertNoErrors`; plus `events(?name)`, `errors()` and `clear()`. Callbacks get the wire event with
snake_case keys (`user_id`, `properties`, `revenue`, `traits`, `external_ids`).

## Troubleshooting

Start with `bin/console mirafive:check`: it shows the host, the keys and the delivery mode, and
asks the ingest whether the key works; nothing is stored or counted.

- **Nothing arrives, nothing is logged.** `MIRAFIVE_SECRET_KEY` is not set for this environment
  (check `bin/console debug:container --env-vars`).
- **`batch dropped: HTTP 401 unknown_key`.** The key is wrong, revoked or from another host.
- **`not delivered after 3 attempts: …; 2 events kept for a later flush`.** The ingest could not be
  reached. Nothing is lost: the events wait on the disk (see [Outages](#outages)).
- **`MIRAFIVE_SECRET_KEY holds a public key`.** Server code needs `mira_sk_…`; `mira_pk_…` is for
  the script tag.
- **`mirafive_script()` prints nothing.** The log and `bin/console mirafive:check` say why: most
  often `MIRAFIVE_PUBLIC_KEY` holds a secret key (rotate that key if a page was ever served with it
  elsewhere) or an option is misspelled.
- **Messages pile up.** Run `bin/console messenger:consume mirafive` with `MIRAFIVE_SECRET_KEY` set.
- **`revenue: amount must be an integer in minor units`.** Send cents: `1999`, not `19.99`.

## Development

```sh
composer install
composer check   # pint --test, phpstan (max, strict, Symfony extension), pest
```

## License

MIT, Cloo GmbH. See [LICENSE](LICENSE).

## For AI coding assistants

How to add MIRA FIVE to a Symfony app with this version of `mirafive/sdk-symfony`: the setup in
order, then the rules that hold for every MIRA FIVE SDK. Every option and the full API are in this
package's `README.md`.

**Setup, in this order**

1. **Install:** `composer require mirafive/sdk-symfony`. It needs PHP 8.3 and Symfony 7.4 or 8.
   Register `MiraFive\Symfony\MiraFiveBundle::class => ['all' => true]` in `config/bundles.php`
   if Flex did not. No configuration file is needed.
2. **Keys:** the public key (`mira_pk_…`) is `MIRAFIVE_PUBLIC_KEY` in `.env.local`. The secret key
   (`mira_sk_…`) is `MIRAFIVE_SECRET_KEY` in the server's environment or Symfony secrets, and the
   person puts it there: never ask for it in a conversation, and never write it into a template,
   JavaScript or the repository. The bundle refuses the wrong key in each place. A host that MIRA
   FIVE's setup names is `MIRAFIVE_HOST`; without one the default is right.
3. **Browser:** put `{{ mirafive_script() }}` inside `<head>` of `templates/base.html.twig`. Page
   views, route changes, engagement, outbound clicks, downloads and form submits are sent from
   then on; write no code for them. With a CSP, pass `{ nonce: csp_nonce('script') }`.
4. **Consent:** keep the default `consent: auto` (the option of `mirafive_script()` and of
   `mirafive.script.consent`). The script follows the site's consent banner. Without consent it
   stores nothing on the device and still counts, so never print or gate it behind consent
   yourself. A banner the site built itself calls
   `mira("consent", { analytics: true, marketing: false })` in the page, from its accept and
   decline handlers. `shopify` is for a Shopify storefront only.
5. **Identify:** after login, call `$mira->identify(userId: (string) $user->getId(), traits:
   ['plan' => $user->getPlan()])` on the injected `MiraFive\Mira` (for example in a
   `LoginSuccessEvent` listener). The id is the app's own user id, never an email: use
   `getUserIdentifier()` only where it is no email. Email, name and phone go into the traits,
   which MIRA FIVE encrypts at rest.
6. **Events:** `$mira->track(event: 'report_exported', userId: $id, properties: ['format' =>
   'csv'])` for what only the server knows. In a page that has the script tag, the browser takes
   `mira("track", "signup_started", { plan: "pro" })`. A result that must count exactly once (a
   sign-up, a lead, an order) is sent from the server. Which events count as conversions is set in
   MIRA FIVE, not in code.
7. **Server:** inject `MiraFive\Mira`; do not construct it. Events leave after the response, after
   a console command, after each Messenger message and on `kernel.reset` in worker runtimes
   (FrankenPHP, RoadRunner). To keep delivery off the web servers, set `mirafive.messenger: true`,
   route `MiraFive\Symfony\Messenger\DeliverBatch` to a transport and give the workers
   `MIRAFIVE_SECRET_KEY` too. Revenue comes only from here: `$mira->revenue(amount: 1999,
   currency: 'EUR', userId: 'user_42', entryId: 'stripe:in_123', eventId:
   Mira::eventIdFor('order:123:paid'))`.
8. **Check:** `bin/console mirafive:check` shows the host, the masked keys and the delivery mode,
   and asks the ingest whether the secret key works; it stores nothing and counts nothing. If
   `mirafive_script()` prints nothing, the log and the same command say why. MIRA FIVE then shows
   the source receiving: Sources in the dashboard, or `get_source_health` through MIRA FIVE's MCP
   server.

**Rules**

- **Money** is sent only from the server: integer minor units plus an ISO 4217 currency
  (`amount: 1999, currency: 'EUR'` is 19.99 EUR), never floats like `19.99`.
- **Count once:** give money an `entryId` from the payment provider (`stripe:in_123`), so the
  Stripe connector and retries do not double it. Give business events a stable id:
  `eventId: Mira::eventIdFor('order:123:paid')`. The same key gives the same id in every SDK.
- **Personal data** never goes into event names or properties.
- **Never block on analytics:** event methods return nothing and never throw. Do not wrap them in
  `try`, do not call `flush()` in a request (the bundle flushes after the response) and do not
  dispatch your own messages for them: set `mirafive.messenger` instead.
- **Outages** need no code: events that cannot be delivered wait on the server's disk and go with a
  later request. Where that disk does not last (containers), set `mirafive.spool` to a mounted
  directory, or `mirafive.messenger`.
- **Server facts and consent:** a paid invoice keeps the default `not_applicable`. For an event
  that describes what a visitor did, pass what the consent banner recorded, for example
  `consent: ['analytics' => true, 'marketing' => false]`.
- **Server events and visitors:** pass the browser's `window.mira.anonymousId` to the server, for
  example in a hidden field that is filled when the form is submitted, and set it as `anonymousId`
  on server events, so a purchase joins the visit and its source. It is `undefined` without
  consent: send nothing then.
