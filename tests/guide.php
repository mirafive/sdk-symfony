<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$guide = (string) file_get_contents($root.'/AGENT_GUIDE.md');
$readme = (string) file_get_contents($root.'/README.md');
$heading = "## For AI coding assistants\n\n";
$at = strpos($readme, $heading);
$body = substr($guide, (int) strpos($guide, "\n\n") + 2);

if ($at === false) {
    fwrite(STDERR, "README.md has no \"## For AI coding assistants\" section\n");
    exit(1);
}

file_put_contents($root.'/README.md', substr($readme, 0, $at).$heading.$body);
