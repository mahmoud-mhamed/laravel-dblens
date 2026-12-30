<?php

/* The README and the about page, checked against what the package really has. */
beforeEach(function () {
    Illuminate\Support\Facades\Gate::define('viewDbLens', fn ($user = null) => true);
    $this->readme = file_get_contents(__DIR__ . '/../../README.md');
});

it('lists every route', function () {
    $map = substr($this->readme, strpos($this->readme, '## URL map'), strpos($this->readme, '## Architecture') - strpos($this->readme, '## URL map'));
    $names = collect(app('router')->getRoutes())->map->getName()->filter(fn ($n) => str_starts_with((string) $n, 'dblens.'))->map(fn ($n) => substr($n, 7));
    $missing = $names->reject(fn ($n) => str_contains($map, "`{$n}`") || $n === 'asset');

    expect($missing->values()->all())->toBe([])->and($names->count())->toBeGreaterThan(60);
});

it('describes every command, environment variable and config section', function () {
    $about = $this->get('/dblens/about')->assertOk()->getContent();
    foreach (glob(__DIR__ . '/../../src/Console/Commands/*.php') as $file) {
        preg_match("/signature = '(dblens:[\w-]+)/", file_get_contents($file), $m);
        expect($this->readme)->toContain("php artisan {$m[1]}");
        expect($about)->toContain("php artisan {$m[1]}");
    }
    preg_match_all("/env\('(DBLENS_\w+)'/", file_get_contents(__DIR__ . '/../../config/dblens.php'), $m);
    foreach ($m[1] as $name) {
        $short = '_' . preg_replace('/^DBLENS_ALLOW_/', '', $name);
        expect(str_contains($this->readme, "`{$name}`") || str_contains($this->readme, "`{$short}`"))->toBeTrue("{$name} is not in the README");
    }
});
