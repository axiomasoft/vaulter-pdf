<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Pdf\Exchange\PdfExchangeServiceProvider;
use Vaulter\Pdf\Support\PdfBinaryInspector;
use Vaulter\Pdf\VaulterPdfServiceProvider;
use Vaulter\Testing\Concerns\RefreshesDatabaseForSchemaVariant;
use Vaulter\Testing\Concerns\UsesSuiteDatabase;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\ValueObjects\Access\Actor;
use Vaulter\VaulterServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshesDatabaseForSchemaVariant;
    use UsesSuiteDatabase;

    /**
     * @param  Application              $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            VaulterServiceProvider::class,
            VaulterMediaServiceProvider::class,
            VaulterDriveServiceProvider::class,
            VaulterDocumentsServiceProvider::class,
            VaulterPdfServiceProvider::class,
            PdfExchangeServiceProvider::class,
        ];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $this->pinSuiteConnection($app);
        $this->pinOpenSuite($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('vaulter-drive.access.permission_driver', 'database');
        $app['config']->set('vaulter.routes.middleware.authenticated', []);
        $app['config']->set('auth.providers.users.model', TestUser::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->migrateSuiteDatabase();
    }

    protected function makeUser(int $id): TestUser
    {
        $user = new TestUser;
        $user->forceFill(['id' => $id, 'name' => 'User '.$id, 'email' => 'user'.$id.'@vaulter.test']);
        $user->exists = true;

        return $user;
    }

    protected function grantRole(NodeSnapshot $node, TestUser $user, string $role = RoleRegistry::OWNER): void
    {
        AccessTestHelpers::grant(
            node: $node,
            role: $role,
            subjectId: $user->getKey(),
            subjectType: $user->getMorphClass(),
        );
    }

    protected function uploadPdf(
        DriveHandle $drive,
        TestUser $owner,
        string $filename = 'contract.pdf',
        ?string $pdfBytes = null,
    ): NodeSnapshot {
        $bytes = $pdfBytes ?? PdfBinaryInspector::buildDerivedPdf([
            'Page 1: Service Agreement Total 12 345,67 RUB',
            'Page 2: Signatures and Acceptance Terms',
        ], $filename);

        return $drive->actingAs($owner)->files()->upload(
            UploadSource::fromString($bytes, $filename),
        );
    }

    protected function contextFor(DriveHandle $drive, TestUser $user): DriveContext
    {
        return DriveContext::for($drive->model(), Actor::user($user), 'corr-test-'.$user->getKey());
    }
}
