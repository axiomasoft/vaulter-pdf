<?php

declare(strict_types=1);

use Illuminate\Foundation\Application as Laravel;
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Foundation\Application;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Pdf\Exchange\PdfExchangeServiceProvider;
use Vaulter\Pdf\VaulterPdfServiceProvider;
use Vaulter\Testing\Support\SuiteDatabaseConnection;
use Vaulter\VaulterServiceProvider;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$configure = static function (Laravel $app): void {
    $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    $app['config']->set('database.default', 'pgsql');
    $app['config']->set('database.connections.pgsql', [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'vaulter_test',
        'username' => getenv('DB_USERNAME') ?: 'vaulter',
        'password' => getenv('DB_PASSWORD') ?: 'vaulter',
        'charset' => 'utf8',
        'prefix' => '',
        'prefix_indexes' => true,
        'search_path' => 'public',
        'sslmode' => 'prefer',
    ]);
    $app['config']->set('vaulter.ids.strategy', 'bigint');
    $app['config']->set('vaulter-drive.access.permission_driver', 'database');
    $app['config']->set('vaulter.routes.middleware.authenticated', []);
};

$fixture = new class($configure) extends Application
{
    public function __construct(private readonly Closure $configureRunner)
    {
        parent::__construct();
    }

    protected function defineEnvironment($app): void
    {
        ($this->configureRunner)($app);
    }
};

$app = $fixture->configure([
    'extra' => [
        'dont-discover' => ['*'],
        'providers' => [
            VaulterServiceProvider::class,
            VaulterMediaServiceProvider::class,
            VaulterDriveServiceProvider::class,
            VaulterDocumentsServiceProvider::class,
            VaulterPdfServiceProvider::class,
            PdfExchangeServiceProvider::class,
        ],
    ],
])->createApplication();

$exit = Artisan::call('migrate:fresh', [
    '--force' => true,
    '--realpath' => true,
    '--path' => SuiteDatabaseConnection::migrationPaths($app),
]);

echo Artisan::output();
exit($exit);
