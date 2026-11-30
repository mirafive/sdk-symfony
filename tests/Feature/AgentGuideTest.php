<?php

declare(strict_types=1);

const GUIDE_ROOT = __DIR__.'/../..';

it('keeps the README section equal to AGENT_GUIDE.md', function (): void {
    $guide = (string) file_get_contents(GUIDE_ROOT.'/AGENT_GUIDE.md');
    $readme = (string) file_get_contents(GUIDE_ROOT.'/README.md');
    $body = substr($guide, (int) strpos($guide, "\n\n") + 2);

    expect(str_ends_with($readme, "\n## For AI coding assistants\n\n".$body))
        ->toBeTrue('README.md differs from AGENT_GUIDE.md: edit the guide, then run `composer guide`.');
});

it('ships AGENT_GUIDE.md in the package archive', function (): void {
    $rules = (string) file_get_contents(GUIDE_ROOT.'/.gitattributes');

    expect($rules)->not->toMatch('#^/?AGENT_GUIDE\.md\s+export-ignore#m');
});
