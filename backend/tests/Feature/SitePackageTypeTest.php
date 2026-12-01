<?php

/* *****************************************
File: SitePackageTypeTest.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-30
Description: 單站部署包「首次完整包／更新包」內容差異測試，見 DEVELOP.MD 6.8 第 8 點。
***************************************** */

namespace Tests\Feature;

use App\Hq\Site\Models\Site;
use App\Hq\Site\Services\SitePackageService;
use App\Support\Module\ModuleRegistryService;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\TestCase;

// 更新包會被現場直接覆蓋到運行中的程式目錄，這裡守住「更新包絕不能帶
// .env、storage/、上傳檔」這條線；完整包則必須帶齊首次啟動需要的 .env 與
// storage/ 骨架。兩種都要有模塊開通清單。
class SitePackageTypeTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workDir = storage_path('framework/testing/site-package-'.uniqid());

        // 不依賴主站資料庫：模塊依賴與開通清單直接給固定值。
        $this->app->instance(ModuleRegistryService::class, new class extends ModuleRegistryService
        {
            public function unmetDependenciesForSite(Site $site): array
            {
                return [];
            }

            public function enabledCodesForSite(Site $site): array
            {
                return ['auth'];
            }
        });
    }

    private ?string $uploadMarker = null;

    private bool $createdUploadDir = false;

    // 在開發庫 public/uploads 放一個標記檔，確認打包時真的會跳過（開發庫
    // 不一定有上傳檔，沒有這一步的話「不含 public/uploads」的斷言等於沒測）。
    private function plantUploadMarker(): void
    {
        $dir = public_path('uploads');
        $this->createdUploadDir = ! File::isDirectory($dir);
        File::ensureDirectoryExists($dir);
        $this->uploadMarker = "{$dir}/__site_package_test_".uniqid().'.txt';
        File::put($this->uploadMarker, 'marker');
    }

    protected function tearDown(): void
    {
        if ($this->uploadMarker !== null) {
            File::delete($this->uploadMarker);

            if ($this->createdUploadDir) {
                File::deleteDirectory(public_path('uploads'));
            }
        }

        File::deleteDirectory($this->workDir);

        parent::tearDown();
    }

    public function test_update_package_excludes_site_owned_files(): void
    {
        $this->plantUploadMarker();
        $output = "{$this->workDir}/update";
        $result = $this->packager()->package($this->site(), $output, SitePackageService::TYPE_UPDATE);

        $this->assertSame(SitePackageService::TYPE_UPDATE, $result['type']);
        $this->assertFileDoesNotExist("{$output}/.env");
        $this->assertDirectoryDoesNotExist("{$output}/storage");
        $this->assertDirectoryDoesNotExist("{$output}/public/uploads");
        $this->assertDirectoryDoesNotExist("{$output}/public/hq-assets");
        $this->assertDirectoryDoesNotExist("{$output}/public/vue-sites");
        $this->assertFileExists("{$output}/".SitePackageService::MODULE_LIST_PATH);
        $this->assertSame(['auth'], require "{$output}/".SitePackageService::MODULE_LIST_PATH);
        $this->assertStringContainsString('更新包（update）', File::get("{$output}/DEPLOY.md"));
        // 共用佇列任務與語系檔要帶，主站專用的開站任務不帶
        $this->assertFileExists("{$output}/app/Jobs/SendDashboardNotification.php");
        $this->assertFileDoesNotExist("{$output}/app/Jobs/ProvisionSiteJob.php");
        $this->assertFileExists("{$output}/lang/zh_TW/api.php");
    }

    public function test_full_package_includes_env_and_storage_skeleton(): void
    {
        $this->plantUploadMarker();
        $output = "{$this->workDir}/full";
        $this->packager()->package($this->site(), $output, SitePackageService::TYPE_FULL);

        $this->assertFileExists("{$output}/.env");
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:.+$/m', File::get("{$output}/.env"));
        // 所有密鑰都要自動產生（FACTORY_JWT_SECRET 少了會讓訪客機換 token 失敗）
        foreach (['JWT_SITE_SECRET', 'JWT_HQ_SECRET', 'FACTORY_JWT_SECRET'] as $key) {
            $this->assertMatchesRegularExpression("/^{$key}=[0-9a-f]{64}$/m", File::get("{$output}/.env"));
        }
        $this->assertDirectoryExists("{$output}/storage/framework/views");
        $this->assertDirectoryExists("{$output}/storage/logs");
        $this->assertDirectoryDoesNotExist("{$output}/public/uploads");
        $this->assertFileExists("{$output}/".SitePackageService::MODULE_LIST_PATH);
        $this->assertStringContainsString('首次完整包（full）', File::get("{$output}/DEPLOY.md"));
    }

    public function test_invalid_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->packager()->package($this->site(), "{$this->workDir}/bad", 'partial');
    }

    private function packager(): SitePackageService
    {
        return $this->app->make(SitePackageService::class);
    }

    private function site(): Site
    {
        return (new Site)->forceFill([
            'site_id' => 99,
            'code' => 'pkg_test',
            'name' => '打包測試站',
            'site_type' => 'standard',
            'vue_build_mode' => 'shared',
            'provision_status' => 'ready',
            'db_name' => 'base_site_pkg_test',
            'template_namespace' => 'pkg_test',
            'primary_domain' => null,
        ]);
    }
}
