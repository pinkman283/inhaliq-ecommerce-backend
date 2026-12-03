<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CmsPage;
use App\Models\Integration;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class AdminSettingsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $settings = Setting::all()->keyBy('key');
        return response()->json($settings);
    }

    public function update(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.*' => 'nullable',
        ]);

        $oldValues = [];
        $newValues = [];

        foreach ($validated['settings'] as $key => $val) {
            $setting = Setting::where('key', $key)->first();
            $valString = is_array($val) ? json_encode($val) : (string) $val;

            if ($setting) {
                $oldValues[$key] = $setting->value;
                $setting->update(['value' => $valString]);
                $newValues[$key] = $val;
            } else {
                Setting::create([
                    'key' => $key,
                    'value' => $valString,
                    'group' => 'general',
                    'label' => ucwords(str_replace('_', ' ', $key)),
                ]);
                $newValues[$key] = $val;
            }
        }

        // Keep VAT and Tax settings synchronized
        if (isset($newValues['vat_enabled'])) {
            $isVat = filter_var($newValues['vat_enabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
            Setting::set('vat_enabled', $isVat, 'tax', 'boolean', 'VAT Enabled');
            Setting::set('tax_enabled', $isVat, 'tax', 'boolean', 'Tax Enabled');
        }
        if (isset($newValues['vat_rate'])) {
            $rateStr = (string) $newValues['vat_rate'];
            Setting::set('vat_rate', $rateStr, 'tax', 'number', 'Default VAT Rate (%)');
            Setting::set('tax_rate', $rateStr, 'tax', 'number', 'Sales Tax Rate (%)');
        } elseif (isset($newValues['tax_rate']) && !isset($newValues['vat_rate'])) {
            $rateStr = (string) $newValues['tax_rate'];
            Setting::set('vat_rate', $rateStr, 'tax', 'number', 'Default VAT Rate (%)');
        }

        // Keep currency and currency_symbol synchronized
        if (isset($newValues['currency_symbol'])) {
            Setting::set('currency_symbol', (string) $newValues['currency_symbol'], 'general', 'string', 'Currency Symbol');
        } elseif (isset($newValues['currency'])) {
            $sym = $newValues['currency'] === 'BDT' ? '৳' : ($newValues['currency'] === 'USD' ? '$' : ($newValues['currency'] === 'EUR' ? '€' : ($newValues['currency'] === 'GBP' ? '£' : '$')));
            Setting::set('currency_symbol', $sym, 'general', 'string', 'Currency Symbol');
        }

        // Keep store_brand_name and split_reveal_title in sync if store_name is updated
        if (isset($newValues['store_name']) && !empty($newValues['store_name'])) {
            $brand = $newValues['store_name'];
            Setting::set('store_brand_name', $brand, 'theme', 'string', 'Store Brand Name');
            $currentSplitTitle = Setting::get('split_reveal_title', 'AETHER');
            $oldBrandName = $oldValues['store_name'] ?? 'AETHER';
            if ($currentSplitTitle === 'AETHER' || $currentSplitTitle === $oldBrandName) {
                Setting::set('split_reveal_title', $brand, 'theme', 'Split Reveal Title');
            }
        }

        // Synchronize shipping rates with shipping_zones
        if (isset($newValues['standard_shipping_rate']) || isset($newValues['priority_shipping_rate'])) {
            $zones = \App\Services\ShippingZoneResolver::getConfiguredZones();
            $changed = false;
            foreach ($zones as &$zone) {
                if ($zone['id'] === 'inside_dhaka' && isset($newValues['standard_shipping_rate'])) {
                    $zone['rate'] = (float) $newValues['standard_shipping_rate'];
                    $changed = true;
                }
                if ($zone['id'] === 'outside_dhaka' && isset($newValues['priority_shipping_rate'])) {
                    $zone['rate'] = (float) $newValues['priority_shipping_rate'];
                    $changed = true;
                }
            }
            if ($changed) {
                Setting::set('shipping_zones', json_encode($zones));
            }
        }

        \Illuminate\Support\Facades\Cache::forget('api_storefront_theme_settings');

        AuditLog::log(
            $request->user(),
            'settings.updated',
            'Setting',
            null,
            "Updated system store and operational settings.",
            $oldValues,
            $newValues
        );

        return response()->json([
            'message' => 'Settings updated successfully',
            'settings' => Setting::all()->keyBy('key'),
        ]);
    }

    /**
     * Get all structured enterprise setting groups
     */
    public function getExtendedSettings(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $settings = Setting::all()->keyBy('key');

        $decode = function ($key, $default = null) use ($settings) {
            if (!isset($settings[$key])) return $default;
            $val = $settings[$key]->value;
            $decoded = json_decode($val, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $val;
        };

        return response()->json([
            'shipping_zones' => $decode('shipping_zones', []),
            'order_statuses' => $decode('order_statuses', []),
            'seo_meta' => $decode('seo_meta', []),
            'pwa_manifest' => $decode('pwa_manifest', []),
            'notification_templates' => $decode('notification_templates', []),
            'business_contact' => $decode('business_contact', []),
            'mail_senders' => $decode('mail_senders', []),
            'mail_configuration' => $decode('mail_configuration', []),
            'general' => [
                'store_name' => $settings['store_name']->value ?? 'AETHER Audio',
                'support_email' => $settings['support_email']->value ?? 'ops@aether-audio.test',
                'currency' => $settings['currency']->value ?? 'BDT',
                'tax_rate' => $settings['tax_rate']->value ?? ($settings['vat_rate']->value ?? '8.0'),
                'vat_rate' => $settings['vat_rate']->value ?? ($settings['tax_rate']->value ?? '8.0'),
                'vat_enabled' => isset($settings['vat_enabled']) ? filter_var($settings['vat_enabled']->value, FILTER_VALIDATE_BOOLEAN) : (isset($settings['tax_enabled']) ? filter_var($settings['tax_enabled']->value, FILTER_VALIDATE_BOOLEAN) : true),
                'free_shipping_threshold' => $settings['free_shipping_threshold']->value ?? '3000',
                'standard_shipping_rate' => $settings['standard_shipping_rate']->value ?? '60',
                'priority_shipping_rate' => $settings['priority_shipping_rate']->value ?? '120',
            ],
            'system_info' => [
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'PHP CLI Server',
                'environment' => app()->environment(),
                'cache_driver' => config('cache.default', 'file'),
                'database_driver' => config('database.default'),
            ]
        ]);
    }

    /**
     * Save a specific settings group
     */
    public function updateGroup(Request $request, string $group): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $data = $request->input('data');
        if (is_null($data)) {
            return response()->json(['message' => 'Data payload is required.'], 422);
        }

        $valString = is_array($data) ? json_encode($data) : (string) $data;

        $setting = Setting::updateOrCreate(
            ['key' => $group],
            [
                'value' => $valString,
                'group' => $group,
                'label' => ucwords(str_replace('_', ' ', $group)),
            ]
        );

        AuditLog::log(
            $request->user(),
            "settings.{$group}.updated",
            'Setting',
            $setting->id,
            "Updated configuration for group: {$group}"
        );

        if ($group === 'shipping_zones' && is_array($data)) {
            foreach ($data as $z) {
                if (($z['id'] ?? '') === 'inside_dhaka' && isset($z['rate'])) {
                    Setting::set('standard_shipping_rate', (string) $z['rate']);
                }
                if (($z['id'] ?? '') === 'outside_dhaka' && isset($z['rate'])) {
                    Setting::set('priority_shipping_rate', (string) $z['rate']);
                }
            }
            \Illuminate\Support\Facades\Cache::forget('api_storefront_theme_settings');
        }

        return response()->json([
            'message' => "Settings for '{$group}' saved successfully.",
            'data' => is_array($data) ? $data : json_decode($valString, true) ?? $valString,
        ]);
    }

    /**
     * Clear application cache, views, and routes
     */
    public function clearCache(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $type = $request->input('type', 'all');
        $cleared = [];

        try {
            if ($type === 'all' || $type === 'cache') {
                Artisan::call('cache:clear');
                $cleared[] = 'Application Cache';
            }
            if ($type === 'all' || $type === 'config') {
                Artisan::call('config:clear');
                $cleared[] = 'Configuration Cache';
            }
            if ($type === 'all' || $type === 'route') {
                Artisan::call('route:clear');
                $cleared[] = 'Route Cache';
            }
            if ($type === 'all' || $type === 'view') {
                Artisan::call('view:clear');
                $cleared[] = 'Compiled Blade Views';
            }

            AuditLog::log(
                $request->user(),
                'system.cache_cleared',
                'System',
                null,
                "Flushed system caches: " . implode(', ', $cleared)
            );

            return response()->json([
                'success' => true,
                'message' => 'System caches successfully flushed: ' . implode(', ', $cleared),
                'cleared_components' => $cleared,
                'timestamp' => now()->toISOString(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to flush caches: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Dynamic sitemap XML generation
     */
    public function generateSitemap(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $seoSetting = Setting::where('key', 'seo_meta')->first();
        $seoMeta = $seoSetting && is_array($seoSetting->value) ? $seoSetting->value : [];
        $baseUrl = !empty($seoMeta['canonical_base_url']) ? rtrim($seoMeta['canonical_base_url'], '/') : config('app.url', 'https://inhaliq.com');
        $urls = [];

        // Static routes
        $urls[] = ['loc' => $baseUrl . '/', 'priority' => '1.0', 'changefreq' => 'daily'];
        $urls[] = ['loc' => $baseUrl . '/products', 'priority' => '0.9', 'changefreq' => 'daily'];
        $urls[] = ['loc' => $baseUrl . '/brands', 'priority' => '0.8', 'changefreq' => 'weekly'];
        $urls[] = ['loc' => $baseUrl . '/promotions', 'priority' => '0.8', 'changefreq' => 'weekly'];
        $urls[] = ['loc' => $baseUrl . '/blog', 'priority' => '0.7', 'changefreq' => 'weekly'];
        $urls[] = ['loc' => $baseUrl . '/about', 'priority' => '0.6', 'changefreq' => 'monthly'];
        $urls[] = ['loc' => $baseUrl . '/contact', 'priority' => '0.6', 'changefreq' => 'monthly'];
        $urls[] = ['loc' => $baseUrl . '/faq', 'priority' => '0.6', 'changefreq' => 'monthly'];

        // Products
        $products = Product::select('id', 'slug', 'updated_at')->where('is_active', true)->take(500)->get();
        foreach ($products as $p) {
            $slug = $p->slug ?? "product-{$p->id}";
            $urls[] = [
                'loc' => $baseUrl . '/products/' . $slug,
                'lastmod' => $p->updated_at ? $p->updated_at->toAtomString() : now()->toAtomString(),
                'priority' => '0.9',
                'changefreq' => 'daily',
            ];
        }

        // Categories
        $categories = Category::select('id', 'slug', 'updated_at')->get();
        foreach ($categories as $c) {
            $urls[] = [
                'loc' => $baseUrl . '/category/' . $c->slug,
                'lastmod' => $c->updated_at ? $c->updated_at->toAtomString() : now()->toAtomString(),
                'priority' => '0.8',
                'changefreq' => 'weekly',
            ];
        }

        // Brands
        $brands = Brand::select('id', 'slug', 'updated_at')->get();
        foreach ($brands as $b) {
            $urls[] = [
                'loc' => $baseUrl . '/brand/' . $b->slug,
                'lastmod' => $b->updated_at ? $b->updated_at->toAtomString() : now()->toAtomString(),
                'priority' => '0.7',
                'changefreq' => 'weekly',
            ];
        }

        // Blog Posts
        $posts = BlogPost::select('id', 'slug', 'updated_at')->where('status', 'published')->get();
        foreach ($posts as $post) {
            $urls[] = [
                'loc' => $baseUrl . '/blog/' . $post->slug,
                'lastmod' => $post->updated_at ? $post->updated_at->toAtomString() : now()->toAtomString(),
                'priority' => '0.7',
                'changefreq' => 'weekly',
            ];
        }

        // CMS Pages
        $pages = CmsPage::select('id', 'slug', 'updated_at')->where('is_active', true)->get();
        foreach ($pages as $page) {
            $urls[] = [
                'loc' => $baseUrl . '/pages/' . $page->slug,
                'lastmod' => $page->updated_at ? $page->updated_at->toAtomString() : now()->toAtomString(),
                'priority' => '0.5',
                'changefreq' => 'monthly',
            ];
        }

        return response()->json([
            'success' => true,
            'total_urls' => count($urls),
            'sitemap_url' => $baseUrl . '/sitemap.xml',
            'counts' => [
                'products' => $products->count(),
                'categories' => $categories->count(),
                'brands' => $brands->count(),
                'posts' => $posts->count(),
                'pages' => $pages->count(),
                'static' => 8,
            ],
            'generated_at' => now()->toIso8601String(),
            'entries_sample' => array_slice($urls, 0, 15),
        ]);
    }

    /**
     * Public dynamic sitemap.xml endpoint
     */
    public function sitemapXml(): Response
    {
        $seoSetting = Setting::where('key', 'seo_meta')->first();
        $seoMeta = $seoSetting && is_array($seoSetting->value) ? $seoSetting->value : [];
        $baseUrl = !empty($seoMeta['canonical_base_url']) ? rtrim($seoMeta['canonical_base_url'], '/') : config('app.url', 'https://inhaliq.com');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        $addUrl = function ($loc, $lastmod = null, $changefreq = 'weekly', $priority = '0.8') use (&$xml) {
            $lastmod = $lastmod ?? date('Y-m-d');
            $xml .= '<url>';
            $xml .= '<loc>' . htmlspecialchars($loc) . '</loc>';
            $xml .= '<lastmod>' . $lastmod . '</lastmod>';
            $xml .= '<changefreq>' . $changefreq . '</changefreq>';
            $xml .= '<priority>' . $priority . '</priority>';
            $xml .= '</url>';
        };

        $addUrl($baseUrl . '/', date('Y-m-d'), 'daily', '1.0');
        $addUrl($baseUrl . '/products', date('Y-m-d'), 'daily', '0.9');
        $addUrl($baseUrl . '/brands', date('Y-m-d'), 'weekly', '0.8');
        $addUrl($baseUrl . '/promotions', date('Y-m-d'), 'weekly', '0.8');
        $addUrl($baseUrl . '/blog', date('Y-m-d'), 'weekly', '0.7');
        $addUrl($baseUrl . '/about', date('Y-m-d'), 'monthly', '0.6');
        $addUrl($baseUrl . '/contact', date('Y-m-d'), 'monthly', '0.6');
        $addUrl($baseUrl . '/faq', date('Y-m-d'), 'monthly', '0.6');

        $products = Product::select('id', 'slug', 'updated_at')->where('is_active', true)->take(500)->get();
        foreach ($products as $p) {
            $slug = $p->slug ?? "product-{$p->id}";
            $addUrl($baseUrl . '/products/' . $slug, $p->updated_at ? $p->updated_at->format('Y-m-d') : null, 'daily', '0.9');
        }

        $categories = Category::select('id', 'slug', 'updated_at')->get();
        foreach ($categories as $c) {
            $addUrl($baseUrl . '/category/' . $c->slug, $c->updated_at ? $c->updated_at->format('Y-m-d') : null, 'weekly', '0.8');
        }

        $brands = Brand::select('id', 'slug', 'updated_at')->get();
        foreach ($brands as $b) {
            $addUrl($baseUrl . '/brand/' . $b->slug, $b->updated_at ? $b->updated_at->format('Y-m-d') : null, 'weekly', '0.7');
        }

        $posts = BlogPost::select('id', 'slug', 'updated_at')->where('status', 'published')->get();
        foreach ($posts as $post) {
            $addUrl($baseUrl . '/blog/' . $post->slug, $post->updated_at ? $post->updated_at->format('Y-m-d') : null, 'weekly', '0.7');
        }

        $pages = CmsPage::select('id', 'slug', 'updated_at')->where('is_active', true)->get();
        foreach ($pages as $page) {
            $addUrl($baseUrl . '/pages/' . $page->slug, $page->updated_at ? $page->updated_at->format('Y-m-d') : null, 'monthly', '0.5');
        }

        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    /**
     * Public tracking scripts config (Meta Pixel, Google Tag Manager)
     */
    public function publicTrackingScripts(): JsonResponse
    {
        $gtm = Integration::where('provider', 'google_tag_manager')->where('is_enabled', true)->first();
        $ga4 = Integration::where('provider', 'ga4')->where('is_enabled', true)->first();
        $meta = Integration::where('provider', 'meta_pixel')->where('is_enabled', true)->first();

        $gtmSettings = $gtm?->settings ?? [];
        $ga4Settings = $ga4?->settings ?? [];
        $metaSettings = $meta?->settings ?? [];

        $rawContainerId = $gtm?->credentials['container_id'] ?? null;
        $validContainerId = (is_string($rawContainerId) && preg_match('/^GTM-[A-Z0-9]{4,16}$/i', $rawContainerId))
            ? $rawContainerId
            : null;

        $rawDataLayer = $gtmSettings['data_layer_name'] ?? 'dataLayer';
        $validDataLayer = (is_string($rawDataLayer) && preg_match('/^[a-zA-Z_$][a-zA-Z0-9_$]{0,49}$/', $rawDataLayer))
            ? $rawDataLayer
            : null;

        $rawMeasurementId = $ga4?->credentials['measurement_id'] ?? null;
        $validMeasurementId = (is_string($rawMeasurementId) && preg_match('/^G-[A-Z0-9]{6,16}$/i', $rawMeasurementId))
            ? strtoupper($rawMeasurementId)
            : null;

        $rawPixelId = $meta?->credentials['pixel_id'] ?? null;
        $validPixelId = (is_string($rawPixelId) && preg_match('/^[0-9]{5,25}$/', $rawPixelId))
            ? $rawPixelId
            : null;

        $normalizeEventSettings = fn (array $src): array => [
            'auto_pageview' => (bool) ($src['auto_pageview'] ?? true),
            'track_view_content' => (bool) ($src['track_view_content'] ?? true),
            'track_search' => (bool) ($src['track_search'] ?? true),
            'track_add_to_cart' => (bool) ($src['track_add_to_cart'] ?? true),
            'track_initiate_checkout' => (bool) ($src['track_initiate_checkout'] ?? true),
            'track_add_payment_info' => (bool) ($src['track_add_payment_info'] ?? true),
            'track_purchase' => (bool) ($src['track_purchase'] ?? true),
        ];

        $ga4ServerEnabled = (bool) (
            $ga4
            && $validMeasurementId !== null
            && !empty(trim((string) ($ga4->credentials['api_secret'] ?? '')))
        );

        return response()->json([
            'gtm' => [
                'enabled' => (bool) ($gtm && $validContainerId !== null && $validDataLayer !== null),
                'container_id' => $validContainerId,
                'data_layer_name' => $validDataLayer ?? 'dataLayer',
                'settings' => $normalizeEventSettings($gtmSettings),
            ],
            'ga4' => [
                'enabled' => (bool) ($ga4 && $validMeasurementId !== null),
                'measurement_id' => $validMeasurementId,
                'server_enabled' => $ga4ServerEnabled,
                'settings' => array_merge($normalizeEventSettings($ga4Settings), [
                    'disable_browser_when_gtm_active' => (bool) ($ga4Settings['disable_browser_when_gtm_active'] ?? false),
                ]),
            ],
            'meta_pixel' => [
                'enabled' => (bool) ($meta && $validPixelId !== null),
                'pixel_id' => $validPixelId,
                'settings' => $normalizeEventSettings($metaSettings),
            ],
        ]);
    }

    /**
     * Create an instantaneous raw SQL snapshot of the database.
     */
    public function createBackup(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $backupDir = storage_path('app/backups');
        if (!File::isDirectory($backupDir)) {
            File::makeDirectory($backupDir, 0755, true, true);
        }

        $timestamp = date('Y-m-d_His');
        $filename = "backup_ecommerce_{$timestamp}.sql";
        $filePath = "{$backupDir}/{$filename}";

        $tables = DB::select('SHOW TABLES');
        $dbName = config('database.connections.mysql.database', 'ecommerce');
        $tableKey = "Tables_in_{$dbName}";

        $handle = fopen($filePath, 'w');
        fwrite($handle, "-- E-Commerce Database Snapshot\n");
        fwrite($handle, "-- Generated At: " . date('Y-m-d H:i:s') . "\n");
        fwrite($handle, "-- Database: {$dbName}\n\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        $exportedCount = 0;
        foreach ($tables as $tableObj) {
            $table = $tableObj->$tableKey ?? current((array) $tableObj);
            if (!$table) continue;

            $createTableRes = DB::select("SHOW CREATE TABLE `{$table}`");
            $createStatement = $createTableRes[0]->{'Create Table'} ?? null;

            if ($createStatement) {
                fwrite($handle, "-- ----------------------------\n");
                fwrite($handle, "-- Table structure for {$table}\n");
                fwrite($handle, "-- ----------------------------\n");
                fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
                fwrite($handle, $createStatement . ";\n\n");
            }

            $rows = DB::table($table)->get();
            if ($rows->count() > 0) {
                fwrite($handle, "-- Records of {$table}\n");
                foreach ($rows as $row) {
                    $rowArray = (array) $row;
                    $values = array_map(function ($val) {
                        if ($val === null) return 'NULL';
                        return "'" . addslashes((string) $val) . "'";
                    }, array_values($rowArray));
                    
                    $columns = array_map(function ($col) {
                        return "`{$col}`";
                    }, array_keys($rowArray));

                    fwrite($handle, "INSERT INTO `{$table}` (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ");\n");
                }
                fwrite($handle, "\n");
            }
            $exportedCount++;
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);

        $size = filesize($filePath);

        return response()->json([
            'success' => true,
            'message' => "Database snapshot successfully created ({$exportedCount} tables exported).",
            'backup' => [
                'filename' => $filename,
                'size_bytes' => $size,
                'size_human' => $size >= 1048576 ? round($size / 1048576, 2) . ' MB' : round($size / 1024, 2) . ' KB',
                'tables_count' => $exportedCount,
                'created_at' => date('Y-m-d H:i:s'),
                'download_url' => url("/api/admin/system/backups/download/{$filename}"),
            ],
        ]);
    }

    /**
     * List all database snapshots.
     */
    public function listBackups(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $backupDir = storage_path('app/backups');
        if (!File::isDirectory($backupDir)) {
            File::makeDirectory($backupDir, 0755, true, true);
        }

        $files = File::files($backupDir);
        $backups = [];

        foreach ($files as $file) {
            if ($file->getExtension() === 'sql' || $file->getExtension() === 'zip') {
                $filename = $file->getFilename();
                $size = $file->getSize();
                $backups[] = [
                    'filename' => $filename,
                    'size_bytes' => $size,
                    'size_human' => $size >= 1048576 
                        ? round($size / 1048576, 2) . ' MB' 
                        : round($size / 1024, 2) . ' KB',
                    'created_at' => date('Y-m-d H:i:s', $file->getMTime()),
                    'download_url' => url("/api/admin/system/backups/download/{$filename}"),
                ];
            }
        }

        usort($backups, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

        $dbStats = [
            'database' => config('database.connections.mysql.database', 'ecommerce'),
            'total_users' => DB::table('users')->count(),
            'total_orders' => DB::table('orders')->count(),
            'total_products' => DB::table('products')->count(),
            'total_invoices' => DB::table('sales_invoices')->count(),
            'backup_count' => count($backups),
            'last_backup' => $backups[0]['created_at'] ?? 'Never',
        ];

        return response()->json([
            'backups' => $backups,
            'stats' => $dbStats,
        ]);
    }

    /**
     * Download backup file.
     */
    public function downloadBackup(Request $request, string $filename)
    {
        $this->checkPermission($request, 'settings.manage');

        $safeName = basename($filename);
        $filePath = storage_path("app/backups/{$safeName}");

        if (!File::exists($filePath)) {
            return response()->json(['message' => 'Backup file not found.'], 404);
        }

        return response()->download($filePath, $safeName, [
            'Content-Type' => 'application/sql',
        ]);
    }

    /**
     * Delete backup file.
     */
    public function deleteBackup(Request $request, string $filename): JsonResponse
    {
        $this->checkPermission($request, 'settings.manage');

        $safeName = basename($filename);
        $filePath = storage_path("app/backups/{$safeName}");

        if (File::exists($filePath)) {
            File::delete($filePath);
            return response()->json(['success' => true, 'message' => "Backup {$safeName} deleted."]);
        }

        return response()->json(['message' => 'Backup file not found.'], 404);
    }
}
