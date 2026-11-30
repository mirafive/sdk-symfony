<?php

declare(strict_types=1);

namespace MiraFive\Symfony\Command;

use MiraFive\Mira;
use MiraFive\MiraError;
use MiraFive\ScriptTag;
use MiraFive\Symfony\ClientFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Checks the keys and host: the ingest answers whether the key works and stores nothing. */
#[AsCommand(name: self::NAME, description: self::DESCRIPTION)]
final class CheckCommand extends Command
{
    public const string NAME = 'mirafive:check';

    public const string DESCRIPTION = 'Check the MIRA FIVE keys and host: the ingest validates a probe and stores nothing';

    /**
     * @param  array<array-key, mixed>  $script  the bundle's `script` configuration
     */
    public function __construct(private readonly ClientFactory $clients, private readonly ?string $publicKey = null, private readonly array $script = [])
    {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTION);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $key = $this->clients->secretKey();
        $public = trim($this->publicKey ?? '');

        $io->definitionList(
            ['Host' => $this->clients->host()],
            ['Secret key' => $key === '' ? '(none)' : self::mask($key)],
            ['Public key' => $public === '' ? '(none, mirafive_script() prints nothing)' : (ScriptTag::isSecretKey($public) ? '(a secret key!)' : self::mask($public))],
            ['Delivery' => $this->clients->queued() ? 'Messenger' : 'after the response'],
        );

        $problem = match (true) {
            ! $this->clients->switchedOn() => 'MIRA FIVE is switched off (mirafive.enabled: false).',
            ScriptTag::isSecretKey($public) => 'MIRAFIVE_PUBLIC_KEY holds a secret key. Use the public key (mira_pk_…); mirafive_script() refuses to print a secret key.',
            $key === '' => 'No secret key: set MIRAFIVE_SECRET_KEY to the project\'s secret key (mira_sk_…).',
            str_starts_with($key, Mira::PUBLIC_KEY_PREFIX) => 'MIRAFIVE_SECRET_KEY holds a public key (mira_pk_…). Server code needs the secret key (mira_sk_…).',
            default => $this->scriptProblem($public),
        };

        if ($problem !== null) {
            $io->error($problem);

            return self::FAILURE;
        }

        try {
            $this->clients->mira()->checkConnection();
        } catch (MiraError $error) {
            $io->error($error->getMessage());

            return self::FAILURE;
        }

        $io->success('The secret key and host work. Nothing was stored.');

        return self::SUCCESS;
    }

    private static function mask(string $key): string
    {
        return substr($key, 0, 12).'…';
    }

    /** Why `mirafive_script()` would print nothing with the configured settings, if it would. */
    private function scriptProblem(string $public): ?string
    {
        $problem = null;
        $autocapture = $this->script['autocapture'] ?? true;
        $setting = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        if (is_array($autocapture)) {
            $autocapture = array_combine(array_map(strval(...), array_keys($autocapture)), array_map(static fn (mixed $on): bool => $on === true, $autocapture));
        } elseif (! is_bool($autocapture)) {
            return 'mirafive_script() prints nothing: autocapture is true, false, or a map such as {forms: false}.';
        }

        ScriptTag::render(
            publicKey: $public,
            host: $this->clients->host(),
            src: $setting($this->script['src'] ?? null),
            consent: $setting($this->script['consent'] ?? null) ?? 'auto',
            autocapture: $autocapture,
            integrity: $setting($this->script['integrity'] ?? null),
            onError: static function (MiraError $error) use (&$problem): void {
                $problem = $error->getMessage();
            },
        );

        return $problem === null ? null : "mirafive_script() prints nothing: {$problem}.";
    }
}
