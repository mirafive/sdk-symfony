<?php

declare(strict_types=1);

use MiraFive\Symfony\Tests\Support\TestKernel;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

function twig(TestKernel $kernel, string $template): string
{
    $twig = $kernel->getContainer()->get('test.service_container')?->get('twig');
    assert($twig instanceof Environment);

    return $twig->createTemplate($template)->render();
}

it('prints the browser SDK with the public key', function (): void {
    $kernel = $this->boot();

    expect($this->serve($kernel, Request::create('/page'))->getContent())->toBe(<<<'HTML'
        <script>
          window.mira = window.mira || function () {
            (mira.q = mira.q || []).push(arguments);
          };
        </script>
        <script async src="https://ingest.test/sdk/v2/mira.js"
          data-key="mira_pk_live_123"></script>
        HTML);
});

it('loads from the CDN for the default host', function (): void {
    $kernel = $this->boot(['host' => null]);

    expect(twig($kernel, '{{ mirafive_script() }}'))->toContain('src="https://cdn.mirafive.io/sdk/v2/mira.js"'."\n".'  data-host="https://events.mirafive.io"');
});

it('pins a release with its integrity hash, and follows Shopify\'s consent', function (): void {
    $kernel = $this->boot(['script' => ['src' => 'https://ingest.test/sdk/mira@2.5.0.js', 'integrity' => 'sha384-abc', 'consent' => 'shopify']]);

    expect(twig($kernel, '{{ mirafive_script() }}'))->toContain(<<<'HTML'
        <script async src="https://ingest.test/sdk/mira@2.5.0.js"
          integrity="sha384-abc"
          crossorigin="anonymous"
          data-key="mira_pk_live_123"
          data-consent="shopify"></script>
        HTML);
});

it('takes consent and autocapture from the config and the function', function (): void {
    $kernel = $this->boot(['script' => ['consent' => 'analytics', 'autocapture' => ['forms' => false]]]);

    expect(twig($kernel, '{{ mirafive_script() }}'))->toContain('data-consent="analytics"'."\n".'  data-forms="false"')
        ->and(twig($kernel, "{{ mirafive_script({consent: 'granted', autocapture: false, nonce: 'abc'}) }}"))
        ->toContain('data-consent="granted"')
        ->toContain('data-autocapture="false"')
        ->toContain('<script nonce="abc">');
});

it('prints nothing without a public key or when switched off', function (array $config): void {
    expect(twig($this->boot($config), '{{ mirafive_script() }}'))->toBe('');
})->with([
    'no key' => [['public_key' => null]],
    'switched off' => [['enabled' => false]],
]);

it('never prints a secret key', function (): void {
    $kernel = $this->boot(['public_key' => 'mira_sk_live_secretTail']);

    expect(twig($kernel, '<p>{{ mirafive_script() }}</p>'))->toBe('<p></p>')
        ->and($kernel->getContainer()->get('logger')->lines)->toBe(['error [mirafive] the script tag was not printed: refused to print a secret key (mira_sk_…) into a page: set MIRAFIVE_PUBLIC_KEY to the public key (mira_pk_…)']);
});

it('renders the page and logs instead of throwing for a wrong option', function (string $call, string $logged): void {
    $kernel = $this->boot();

    expect(twig($kernel, "<p>{$call}</p>"))->toBe('<p></p>')
        ->and($kernel->getContainer()->get('logger')->lines)->toHaveCount(1)
        ->and($kernel->getContainer()->get('logger')->lines[0])->toContain($logged);
})->with([
    'unknown option' => ["{{ mirafive_script({mode: 'full'}) }}", 'mirafive_script() does not know mode'],
    'unknown consent' => ["{{ mirafive_script({consent: 'always'}) }}", 'script consent must be one of'],
    'autocapture not a map' => ["{{ mirafive_script({autocapture: 'none'}) }}", 'autocapture is true, false, or a map'],
    'unknown autocapture part' => ['{{ mirafive_script({autocapture: {clicks: false}}) }}', 'script autocapture takes'],
    'bad host' => ["{{ mirafive_script({host: 'events.mirafive.io'}) }}", 'the script host must be an origin'],
]);
