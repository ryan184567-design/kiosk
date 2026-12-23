<?php

/* *****************************************
File: SitePackageService.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 單一客戶現場部署打包的共用邏輯，見 README 6.8。
***************************************** */

namespace App\Hq\Site\Services;

use App\Hq\Site\Models\Site;
use App\Support\Module\ModuleRegistryService;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

// 單一客戶現場部署打包的共用邏輯，見 README 6.8。核心原則：保留客製化
// 目錄結構，只做「篩選」不做「合併攤平」。
//
// CLI（site:package）與主站後台（POST /api/hq/sites/{siteId}/package）共用
// 同一份，不讓兩邊各寫一套。這種「要複製哪些目錄／要排除哪些目錄」的規則
// 一旦分岔，最糟的後果是某天從後台輸出的部署包悄悄夾帶了其他客戶的客製化
// 程式碼，而 CLI 輸出的是乾淨的，兩邊行為不一致卻沒地方看得出來。
class SitePackageService
{
    // 共用程式碼：原封不動整包複製，見 6.8 第 1 點。主站專屬的 app/Hq 與
    // database/hq 刻意不在清單內（單站部署不需要站點管理功能）。
    // app/Api、app/Web 刻意不在這份清單——這兩個目錄底下的模組原始碼要
    // 依購買狀態逐一篩選（見 copyModules()），不是整包複製；
    // app/Web/Sso、app/Web/Front 這種不對應任何 modules 登記的既有骨架
    // 目錄，在 copyModules() 裡另外處理，一律複製。
    private const SHARED_PATHS = [
        'app/Support',
        'app/Plugins',
        'app/Console',
        'app/Models',
        'app/Providers',
        'app/Http',
        // 共用佇列任務（例 SendDashboardNotification：儀錶板上報）。主站專用的
        // ProvisionSiteJob 依賴 app/Hq，在 EXCLUDED_PATHS 排除。
        'app/Jobs',
        // 語系檔：少了它所有 __() 都會直接顯示鍵值（例 api.guest_kiosk.kiosk_id_missing）。
        'lang',
        'config',
        'database/migrations',
        'database/seeders',
        'database/factories',
        'routes',
        'bootstrap',
        'public',
        'resources/views',
        'resources/vue_src',
        // 子站後台原始碼：admin:build 需要。主站後台 vue_src_hq 與
        // vite.hq.config.js 刻意不帶（單站部署包不含站點管理）。
        'resources/vue_src_admin',
        // 公司端口原始碼（訪客模組各公司帳號登入 /company）：company:build 需要。
        'resources/vue_src_company',
        'resources/css',
        'resources/js',
        'artisan',
        'composer.json',
        'composer.lock',
        // 前端建置需要：現場 npm ci 後才能 admin:build／vue:build。
        // package.json 內的 hq:* scripts 會留著但無對應原始碼，不影響其他 script。
        'package.json',
        'package-lock.json',
        'vite.config.js',
        'vite.vue.config.js',
        'vite.admin.config.js',
        'vite.company.config.js',
        // 附上完整的環境變數範本：匯出時產生的 .env 就是從它改寫而來，
        // 現場工程師也能從它看出有哪些可調整的設定（原本只給五行 .env.package
        // 提示，結果是現場得自己拼一份殘缺的 .env，缺 APP_KEY 直接起不來）。
        '.env.example',
        // 現場一鍵更新腳本（只帶現場用的兩支，開發用的 update-dev／package-site 不帶）
        'scripts/update-site.ps1',
        'scripts/update-site.sh',
    ];

    // 部署包類型，見 DEVELOP.MD 6.8 第 8 點：
    // - full（首次完整包）：給「現場還沒有任何部署」時用，附自動產生的 .env
    //   與 storage/ 空目錄骨架，解開即可依 DEPLOY.md 啟動。
    // - update（更新包）：給「現場已在運行」時用，只含程式碼，刻意不含 .env
    //   與 storage/——現場若把整包直接覆蓋上去，也不會蓋掉現場的 APP_KEY／
    //   JWT 密鑰、資料庫設定、log、session 與上傳檔案。
    // 預設是 update：誤用更新包做首次部署頂多啟動不了（缺 .env），誤用完整包
    // 做更新卻可能讓現場所有登入與加密資料失效，兩者代價差很多。
    public const TYPE_FULL = 'full';

    public const TYPE_UPDATE = 'update';

    public const TYPES = [self::TYPE_FULL, self::TYPE_UPDATE];

    // 單站模塊開通清單在部署包內的位置（見 writeSiteModuleList()）。放在
    // bootstrap/ 而不是 storage/：更新包不帶 storage/，清單卻必須隨每次更新
    // 一起換新（模塊開通狀態可能變了）。
    public const MODULE_LIST_PATH = 'bootstrap/site_modules.php';

    // 任何類型的部署包都不帶的路徑（相對專案根目錄），複製時直接跳過，不是
    // 複製完再刪——大量上傳檔若先完整複製一次，打包會又慢又佔空間。另外
    // 符號連結一律略過（例如 public/storage 指向 storage/app/public）。
    // storage/ 與 .env 本來就不在 SHARED_PATHS 內，由 package() 依類型決定
    // 要不要產生。
    private const EXCLUDED_PATHS = [
        'public/uploads',      // 現場上傳檔（config/filesystems.php 的 public disk）
        'public/storage',      // storage:link 產生的連結
        'public/hot',          // Vite dev server 標記檔，帶到現場會讓頁面去連開發機
        'public/hq-assets',    // 主站後台建置產物，單站部署包不含主站
        'public/vue-sites',    // 各站獨立前台建置產物，含其他客戶的客製化頁面
        'app/Jobs/ProvisionSiteJob.php', // 主站開站任務，依賴 app/Hq
        self::MODULE_LIST_PATH, // 由 writeSiteModuleList() 依本站重新產生
    ];

    // storage/ 骨架（僅首次完整包），見 6.8：Laravel 需要這些目錄才能運作
    // （尤其 framework/views 是 Blade 編譯輸出、logs 是寫 log、
    // framework/sessions 與 cache/data 是 session/cache 落地位置）。只建立空目錄
    // 與 .gitignore，不複製開發機的內容。與 site:storage-init 指令的清單一致。
    private const STORAGE_DIRECTORIES = [
        'storage/app',
        'storage/app/private',
        'storage/app/public',
        'storage/framework',
        'storage/framework/cache',
        'storage/framework/cache/data',
        'storage/framework/sessions',
        'storage/framework/testing',
        'storage/framework/views',
        'storage/logs',
    ];

    public function __construct(private readonly ModuleRegistryService $moduleRegistry) {}

    // 輸出目錄預設位置，見 6.8：輸出到獨立目錄，不影響原開發庫。資料夾名稱
    // 帶類型與時間，一眼看得出是完整包還是更新包，重複輸出也不會撞到既有目錄。
    public function defaultOutputPath(string $siteCode, string $type): string
    {
        return storage_path("app/packages/{$siteCode}_{$type}_".now()->format('Ymd_His'));
    }

    // 把後台傳入的「輸出資料夾」解析成實際路徑，只接受儲存在
    // storage/app/packages 底下的相對路徑——這支 API 是給主站超級管理員用
    // 的，但讓一個 HTTP 請求帶著任意絕對路徑去寫檔（例如系統目錄）仍然是不
    // 必要的風險，能收斂就收斂。CLI 走 --output 時不經過這裡，現場工程師要
    // 直接輸出到 D:\deploy\xxx 仍然可以（見 6.8、18 第 16 點）。
    /**
     * @throws InvalidArgumentException 資料夾格式不合法（含 .. 或非英數底線斜線）
     */
    public function resolveOutputPath(Site $site, ?string $folder, string $type): string
    {
        $folder = trim((string) $folder);

        if ($folder === '') {
            return $this->defaultOutputPath($site->code, $type);
        }

        if (! preg_match('/^[A-Za-z0-9._\-\/]+$/', $folder) || str_contains($folder, '..')) {
            throw new InvalidArgumentException(__('hq.packaging.invalid_output'));
        }

        return storage_path('app/packages/'.trim($folder, '/'));
    }

    /**
     * 產生單站部署包，回傳輸出位置與檔案統計供後台/CLI 顯示。
     *
     * @param  string  $type  self::TYPE_FULL（首次完整包）或 self::TYPE_UPDATE（更新包）
     * @return array{output_path: string, type: string, file_count: int, size_bytes: int}
     *
     * @throws InvalidArgumentException 類型不合法、站點尚未就緒，或輸出目錄已存在（避免覆蓋）
     */
    public function package(Site $site, string $output, string $type = self::TYPE_UPDATE): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException(__('hq.packaging.invalid_type'));
        }

        // 建置中/失敗的子站連自己的資料庫都還沒好，輸出的部署包在現場也跑不
        // 起來，直接擋掉比讓人生成一包不能用的東西好。CLI 過去沒有這層檢查，
        // 這裡補上並在 README 6.8 說明。
        if ($site->provision_status !== 'ready') {
            throw new InvalidArgumentException(__('hq.packaging.site_not_ready'));
        }

        // 依賴檢查：已開通模組的依賴必須也實際開通（見
        // ModuleRegistryService::unmetDependenciesForSite），否則部署包的
        // 模組清單跟主站後台的開通狀態對不上，現場功能可能被擋或缺原始碼。
        $unmet = $this->moduleRegistry->unmetDependenciesForSite($site);

        if ($unmet !== []) {
            $details = implode('；', array_map(
                fn (string $code, array $missing) => "{$code} → ".implode('、', $missing),
                array_keys($unmet),
                $unmet
            ));

            throw new InvalidArgumentException(__('hq.packaging.unmet_dependencies', ['details' => $details]));
        }

        if (File::isDirectory($output)) {
            throw new InvalidArgumentException(__('hq.packaging.output_exists', ['path' => $output]));
        }

        File::ensureDirectoryExists($output);

        $this->copyShared($output);
        $this->copyModules($output, $site);
        $this->copySiteSpecific($output, $site->code);
        $this->excludeOtherSites($output, $site->code);

        $this->cleanBootstrapCache($output);
        $this->writeSiteModuleList($output, $site);

        // 只有首次完整包才產生 .env 與 storage/ 骨架（見 TYPE_FULL 註解）：
        // 沒有這兩樣，全新現場一定會撞到 storage 不存在、.env 缺 APP_KEY；
        // 但更新包帶著它們，現場整包覆蓋時就會蓋掉現場設定與資料。
        if ($type === self::TYPE_FULL) {
            $this->writeStorageSkeleton($output);
            $this->writeEnvFile($output, $site);
        }

        $this->writeDeployGuide($output, $site, $type);

        $files = File::allFiles($output, true);

        return [
            'output_path' => $output,
            'type' => $type,
            'file_count' => count($files),
            'size_bytes' => (int) array_sum(array_map(fn ($file) => $file->getSize(), $files)),
        ];
    }

    private function copyShared(string $output): void
    {
        foreach (self::SHARED_PATHS as $path) {
            $source = base_path($path);

            if (! File::exists($source)) {
                continue;
            }

            $target = "{$output}/{$path}";

            if (File::isDirectory($source)) {
                $this->copyFiltered($source, $target, $path);
            } else {
                File::ensureDirectoryExists(dirname($target));
                File::copy($source, $target);
            }
        }
    }

    // 依模組購買狀態（含依賴展開，見 ModuleRegistryService::enabledCodesForSite）
    // 逐一篩選 app/Api、app/Web 底下的模組原始碼，不是像其他共用目錄一樣
    // 整包複製（見 SHARED_PATHS 註解）——基礎包一定在，沒買的模組原始碼
    // 不會出現在部署包裡，見 README 6.8/6.9。app/Sites/{site_code} 客製化
    // 目錄完全不受這裡影響（見 copySiteSpecific()）：客製化本來就等於
    // 客戶已經買了，不跟這套購買篩選掛鉤。
    private function copyModules(string $output, Site $site): void
    {
        $manifests = $this->moduleRegistry->scanManifests();
        $enabled = array_flip($this->moduleRegistry->enabledCodesForSite($site));

        foreach ($manifests as $code => $manifest) {
            if (! isset($enabled[$code])) {
                continue;
            }

            $this->copyDirectoryIfExists("app/Api/{$manifest['dir']}", $output);

            // 這個模組宣告在哪些端口有選單，對應可能存在的
            // app/Web/{Portal}/{目錄} 衛星頁面（見 module.json 的
            // menus[].portal），一併帶走——「模組可能在多個端口都有頁面」
            // 就是靠這裡把每個端口各自的頁面目錄都篩進來。
            foreach (array_unique(array_column($manifest['menus'], 'portal')) as $portal) {
                $portalDir = Str::studly($portal);
                $this->copyDirectoryIfExists("app/Web/{$portalDir}/{$manifest['dir']}", $output);
            }
        }

        // 不對應任何模組登記、純骨架用途的既有目錄（SSO 落地頁、前台骨架），
        // 不受這套篩選影響，一律複製；日後若新增其他這類「跟模組無關的
        // app/Web 骨架目錄」，記得補進這個清單，否則會被漏掉。
        foreach (['app/Web/Sso', 'app/Web/Front'] as $path) {
            $this->copyDirectoryIfExists($path, $output);
        }
    }

    // $path 為相對專案根目錄的路徑，複製到部署包內的同一位置。
    private function copyDirectoryIfExists(string $path, string $output): void
    {
        $source = base_path($path);

        if (File::isDirectory($source)) {
            $this->copyFiltered($source, "{$output}/{$path}", $path);
        }
    }

    // 逐層複製目錄，跳過 EXCLUDED_PATHS 與符號連結。不用 File::copyDirectory()
    // 是因為它無法排除子路徑，且會跟著符號連結把連結目標整包複製進來。
    // $relative 是 $source 相對專案根目錄的路徑，用來比對 EXCLUDED_PATHS。
    private function copyFiltered(string $source, string $target, string $relative): void
    {
        File::ensureDirectoryExists($target);

        foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $item) {
            $name = $item->getFilename();
            $childRelative = "{$relative}/{$name}";

            if ($item->isLink() || in_array($childRelative, self::EXCLUDED_PATHS, true)) {
                continue;
            }

            if ($item->isDir()) {
                $this->copyFiltered($item->getPathname(), "{$target}/{$name}", $childRelative);
            } else {
                File::copy($item->getPathname(), "{$target}/{$name}");
            }
        }
    }

    private function copySiteSpecific(string $output, string $siteCode): void
    {
        $siteStudly = Str::studly($siteCode);

        $pairs = [
            "app/Sites/{$siteStudly}",
            "resources/views/sites/{$siteCode}",
            "resources/vue_src/src/site-overrides/{$siteCode}",
            "database/sites/{$siteCode}",
        ];

        foreach ($pairs as $path) {
            $this->copyDirectoryIfExists($path, $output);
        }
    }

    private function excludeOtherSites(string $output, string $siteCode): void
    {
        // 保險起見，複製共用目錄時若不小心帶到其他站的客製化子目錄，這裡強制清掉，
        // 見 6.8 第 1 點「排除其他客戶的客製化目錄」。
        foreach (['app/Sites', 'database/sites'] as $base) {
            $dir = "{$output}/{$base}";

            if (! File::isDirectory($dir)) {
                continue;
            }

            foreach (File::directories($dir) as $sub) {
                if (basename($sub) !== Str::studly($siteCode) && basename($sub) !== $siteCode) {
                    File::deleteDirectory($sub);
                }
            }
        }
    }

    // 建立 storage/ 骨架（僅首次完整包）。.gitignore 比照開發庫（能複製就複製，
    // 沒得複製時用 Laravel 官方骨架的內容），讓現場不用自己猜要建哪些目錄。
    private function writeStorageSkeleton(string $output): void
    {
        foreach (self::STORAGE_DIRECTORIES as $dir) {
            File::ensureDirectoryExists("{$output}/{$dir}");

            $source = base_path("{$dir}/.gitignore");
            $target = "{$output}/{$dir}/.gitignore";

            if (File::exists($source)) {
                File::copy($source, $target);

                continue;
            }

            File::put($target, "*\n!.gitignore\n");
        }
    }

    // 清掉開發機帶來的 bootstrap 快取（packages.php／services.php／config.php／
    // routes-*.php）。這些是「這台開發機當時的 vendor 內容」的快照，現場
    // composer install 後的 vendor 不一定相同，帶著跑輕則載入不存在的
    // provider、重則直接開不起來；.gitignore 保留，目錄本身要留著。
    private function cleanBootstrapCache(string $output): void
    {
        $dir = "{$output}/bootstrap/cache";

        if (! File::isDirectory($dir)) {
            return;
        }

        foreach (File::files($dir) as $file) {
            if ($file->getFilename() !== '.gitignore') {
                File::delete($file->getPathname());
            }
        }
    }

    // 產生可直接使用的 .env（僅首次完整包），見 6.8 第 3 點。以 .env.example 為底改寫，
    // 而不是自己拼一份五行設定——原本那種做法導致現場只知道資料庫要填什麼，
    // 其餘（APP_KEY、JWT secret、SESSION_DRIVER…）全缺，抄漏一個就 500。
    private function writeEnvFile(string $output, Site $site): void
    {
        $template = base_path('.env.example');
        $contents = File::exists($template)
            ? File::get($template)
            : "APP_NAME=WebBase\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\n";

        $overrides = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'API_DOCS_ENABLED' => 'false',
            'APP_URL' => $site->primary_domain ? "http://{$site->primary_domain}" : 'http://localhost',
            // 每個部署包各自產生，不沿用開發機的密鑰（避免客戶機房拿到開發用密鑰，
            // 也讓各客戶之間的 token/加密資料無法互通）。
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'JWT_SITE_SECRET' => bin2hex(random_bytes(32)),
            'JWT_HQ_SECRET' => bin2hex(random_bytes(32)),
            // 廠商 App（訪客機）換 token 用；少了它 /api/factory/token 直接 500
            'FACTORY_JWT_SECRET' => bin2hex(random_bytes(32)),
            'DB_DATABASE' => $site->db_name,
            'MULTI_SITE_ENABLED' => 'false',
            'SITE_ID' => (string) $site->site_id,
            'SITE_TEMPLATE_NAMESPACE' => $site->template_namespace,
        ];

        $header = <<<'TXT'
        # ------------------------------------------------------------------
        # 本檔由主站 site:package 匯出時自動產生（見 README 6.8 第 3 點）。
        # DB_HOST/DB_PORT/DB_USERNAME/DB_PASSWORD、APP_URL 請依現場環境調整；
        # API_DOCS_ENABLED=false 預設關閉 Swagger 文件，如需開放請明確改為 true。
        # APP_KEY 與 JWT_*_SECRET 已自動產生，部署後請勿隨意更換。
        # 現場部署步驟見同目錄的 DEPLOY.md。
        # ------------------------------------------------------------------

        TXT;

        File::put("{$output}/.env", $header.$this->applyEnvOverrides($contents, $overrides));
    }

    // 把 .env 範本裡對應的鍵換成指定值；範本裡是註解狀態（# KEY=）也要能就地
    // 取代成生效行，沒這個鍵就附加到檔案最後。
    private function applyEnvOverrides(string $contents, array $overrides): string
    {
        foreach ($overrides as $key => $value) {
            $pattern = '/^#?\s*'.preg_quote($key, '/').'=.*$/m';
            $line = "{$key}={$value}";

            $contents = preg_match($pattern, $contents)
                ? preg_replace_callback($pattern, fn () => $line, $contents, 1)
                : rtrim($contents, "\r\n")."\n{$line}\n";
        }

        return $contents;
    }

    // 把「這個站買了哪些模塊」固化進部署包，見 6.9、6.8。
    //
    // 為什麼需要：模塊開通清單（modules／site_modules）只存在主站資料庫，而
    // 部署包刻意不含 app/Hq 與主站資料庫。若不固化這份清單，單站環境根本無法
    // 判斷哪些模塊已購買——實際上就是「共用層查不到 modules 而直接 500」。
    // 固化之後，ModuleAccessService 在單站模式改讀這個檔案，6.9 的「依模塊
    // 購買、子站需個別開通」在現場仍然成立，不會因為換成單站就整組解鎖。
    // 完整包與更新包都會產生（位置見 MODULE_LIST_PATH）：更新時開通狀態可能已變。
    private function writeSiteModuleList(string $output, Site $site): void
    {
        $enabled = $this->moduleRegistry->enabledCodesForSite($site);
        sort($enabled);

        $content = "<?php\n\n"
            ."// 由主站 site:package 匯出時產生，見 DEVELOP.MD 6.8、6.9：\n"
            ."// 這份部署包已開通的模塊代碼清單（含核心模塊），內容固定，現場不需修改。\n"
            .'return '.var_export($enabled, true).";\n";

        File::put("{$output}/".self::MODULE_LIST_PATH, $content);
    }

    // 現場部署說明（見 6.8）：從 resources/deploy/DEPLOY.md 範本置換站點資訊後
    // 放到部署包根目錄。步驟內容寫在範本檔案而不是程式碼裡，方便維運團隊直接
    // 改文件、不用動程式。
    private function writeDeployGuide(string $output, Site $site, string $type): void
    {
        $template = resource_path('deploy/DEPLOY.md');

        if (! File::exists($template)) {
            return;
        }

        $typeLabel = $type === self::TYPE_FULL ? '首次完整包（full）' : '更新包（update）';

        File::put(
            "{$output}/DEPLOY.md",
            str_replace(
                ['{{site_code}}', '{{site_name}}', '{{site_id}}', '{{db_name}}', '{{site_type}}', '{{vue_build_mode}}', '{{package_type}}'],
                [$site->code, $site->name, (string) $site->site_id, (string) $site->db_name, (string) $site->site_type, (string) $site->vue_build_mode, $typeLabel],
                File::get($template),
            )
        );
    }
}
