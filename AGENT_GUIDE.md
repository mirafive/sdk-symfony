# mirafive/sdk-symfony: guide for coding agents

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
