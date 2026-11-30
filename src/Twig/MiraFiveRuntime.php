<?php

declare(strict_types=1);

namespace MiraFive\Symfony\Twig;

use MiraFive\MiraError;
use MiraFive\ScriptTag;
use MiraFive\Symfony\ClientFactory;
use Psr\Log\LoggerInterface;
use Throwable;
use Twig\Extension\RuntimeExtensionInterface;

/** What `{{ mirafive_script() }}` prints: the browser SDK with the public key. */
final readonly class MiraFiveRuntime implements RuntimeExtensionInterface
{
    private const array OPTIONS = ['consent', 'autocapture', 'src', 'integrity', 'host', 'debug', 'nonce'];

    /**
     * @param  array<array-key, mixed>  $script  the bundle's `script` configuration
     */
    public function __construct(
        private ClientFactory $clients,
        private ?string $publicKey,
        private array $script = [],
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * Nothing when disabled or without a public key. It never throws into the page: a secret key,
     * an unknown option or anything else that goes wrong prints nothing and is logged.
     *
     * @param  array<array-key, mixed>  $options  consent ('auto', 'granted', 'denied', 'analytics', 'shopify'), autocapture (bool or {forms: false, …}), src, integrity, host, debug, nonce
     */
    public function script(array $options = []): string
    {
        try {
            if (! $this->clients->switchedOn()) {
                return '';
            }

            $unknown = array_diff(array_keys($options), self::OPTIONS);

            if ($unknown !== []) {
                throw new MiraError('mirafive_script() does not know '.implode(', ', $unknown).'; it takes '.implode(', ', self::OPTIONS).'.', reason: 'config');
            }

            return ScriptTag::render(
                publicKey: $this->publicKey ?? '',
                host: self::string($options, 'host') ?? $this->clients->host(),
                src: self::string($options, 'src') ?? self::string($this->script, 'src'),
                consent: self::string($options, 'consent') ?? self::string($this->script, 'consent') ?? 'auto',
                autocapture: self::autocapture($options['autocapture'] ?? $this->script['autocapture'] ?? true),
                debug: ($options['debug'] ?? false) === true,
                nonce: self::string($options, 'nonce'),
                integrity: self::string($options, 'integrity') ?? self::string($this->script, 'integrity'),
                onError: $this->log(...),
            );
        } catch (Throwable $exception) {
            $this->log($exception);

            return '';
        }
    }

    /** The message only: a trace would carry the arguments, the key among them. */
    private function log(Throwable $problem): void
    {
        try {
            $this->logger?->error('[mirafive] the script tag was not printed: '.$problem->getMessage());
        } catch (Throwable) {
            // A broken logger must not break the page either.
        }
    }

    /**
     * @return bool|array<string, bool>
     *
     * @throws MiraError
     */
    private static function autocapture(mixed $value): bool|array
    {
        if (is_bool($value)) {
            return $value;
        }

        if (! is_array($value)) {
            throw new MiraError('mirafive_script() autocapture is true, false, or a map such as {forms: false}.', reason: 'config');
        }

        $switches = [];

        foreach ($value as $name => $on) {
            $switches[(string) $name] = $on === true;
        }

        return $switches;
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private static function string(array $values, string $name): ?string
    {
        $value = $values[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
