<?php

// Azure starts php-fpm only when startup.sh ends, while nginx already answers visitors, so
// every slow step before the background block is a "502 Bad Gateway" on each deploy and restart.

it('boots nothing slow before PHP can serve', function () {
    $script = str_replace("\r\n", "\n", file_get_contents(__DIR__.'/../../startup.sh'));
    $foreground = strstr($script, "\n(\n", true);

    expect($foreground)->not->toBeFalse();

    $commands = implode("\n", preg_grep('/^\s*#/', explode("\n", $foreground), PREG_GREP_INVERT));

    expect($commands)->not->toContain('artisan')->not->toContain('composer')->not->toContain('chmod -R')
        // The previous release's config and compiled views must still be gone by the first request.
        ->and($commands)->toContain('rm -f /home/site/wwwroot/bootstrap/cache/*.php /home/site/wwwroot/storage/framework/views/*.php');
});

it('runs every later block in the background', function () {
    $script = str_replace("\r\n", "\n", file_get_contents(__DIR__.'/../../startup.sh'));

    expect(preg_match_all('/^\($/m', $script))->toBe(preg_match_all('/^\).*&$/m', $script));
});
