<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->checkout = sys_get_temp_dir().'/owl-release-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->checkout.'/.git/refs/heads');
    File::put($this->checkout.'/.git/HEAD', "ref: refs/heads/main\n");
    File::put($this->checkout.'/.git/refs/heads/main', "9697bd6e6bbddd4c3c954c0cd8ef29135c1d4d1e\n");

    $this->basePath = $this->app->basePath();
});

afterEach(function () {
    $this->app->setBasePath($this->basePath);
    unset($_ENV['OWL_VERSION'], $_SERVER['OWL_VERSION']);
    File::deleteDirectory($this->checkout);
});

function owlConfigVersion(): ?string
{
    return (require __DIR__.'/../../config/owl.php')['version'];
}

it('defaults the version to the short SHA of the app checkout', function () {
    $this->app->setBasePath($this->checkout);

    expect(owlConfigVersion())->toBe('9697bd6');
});

it('prefers an explicit OWL_VERSION', function () {
    $this->app->setBasePath($this->checkout);
    $_ENV['OWL_VERSION'] = $_SERVER['OWL_VERSION'] = '2026.12.1';

    expect(owlConfigVersion())->toBe('2026.12.1');
});

it('has no version without a git checkout', function () {
    expect(owlConfigVersion())->toBeNull();
});
