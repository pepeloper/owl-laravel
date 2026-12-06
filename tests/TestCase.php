<?php

namespace Pepeloper\Owl\Tests;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Pepeloper\Owl\OwlServiceProvider;
use Pepeloper\Owl\Testing\FakeTransport;
use Pepeloper\Owl\Transport\Transport;

abstract class TestCase extends Orchestra
{
    /** @var array<string, mixed> Overrides applied to the next application boot. */
    protected static array $owlConfig = [];

    protected FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepare();
    }

    protected function tearDown(): void
    {
        static::$owlConfig = [];

        parent::tearDown();
    }

    /**
     * Reboot the application with different Owl config.
     *
     * @param  array<string, mixed>  $config
     */
    public function withOwlConfig(array $config): static
    {
        static::$owlConfig = $config;

        $this->refreshApplication();
        $this->prepare();

        return $this;
    }

    protected function getPackageProviders($app): array
    {
        return [OwlServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.failed.driver', 'null');

        $app['config']->set('owl', array_merge($app['config']->get('owl'), [
            'enabled' => true,
            'endpoint' => 'http://collector.test:4318',
            'token' => 'secret-token',
        ], static::$owlConfig));
    }

    protected function prepare(): void
    {
        $this->app->instance(Transport::class, $this->transport = new FakeTransport);

        // Laravel only maps Symfony's console events to CommandStarting and
        // CommandFinished outside unit tests; do it here like a real artisan run.
        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password')->default('');
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
}
