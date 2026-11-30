<?php

namespace IN10\ApiGatewayDrupal\Controllers;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use IN10\ApiGatewayDrupal\Services\DataService;
use IN10\ApiGatewayDrupal\Services\IncludeService;

class DrupalController extends Controller
{
    // Drupal's JSON:API returns at most 50 items per request.
    private const SITEMAP_PAGE_SIZE = 50;

    /**
     * Handle form post
     *
     * @return void
     */
    public function handleForm(Request $request, string $locale, string $id) // Todo: check if still used
    {
        if ($settings = DataService::getParagraphType($request, $locale, $id)) {
            $class = config('forms.types.' . $settings->form_type);
            $form = new $class($request, $settings);

            return $form->send();
        } else {
            abort(404);
        }
    }

    /**
     * Load data for settings
     */
    public function getSettings(Request $request, string $locale): JsonResponse
    {
        $dataservice = new DataService();

        return $dataservice->getSettings($request, $locale);
    }

    /**
     * Load data for menu
     */
    public function getMenu(Request $request, string $locale, string $type): JsonResponse
    {
        return DataService::getMenuJson($request, $locale, $type);
    }

    /**
     * Load specific Drupal content
     */
    public function getContentType(Request $request, string $locale, ?string $slug = null): JsonResponse
    {
        $type = $request->route()->getName();

        if ($request->has('nid') && $request->has('rid')) {
            // Preview node based on specific revision id
            return DataService::getContentTypePreviewJson($request, $locale, $type);
        }

        return DataService::getContentTypeJson($request, $locale, $type, $slug);
    }

    /**
     * Load drupal complete sitemap based on .env vars
     */
    public function getIncludes(): JsonResponse
    {
        $all = IncludeService::all();

        if ($all === null) {
            return new JsonResponse(['data' => null, 'statusCode' => 503, 'statusText' => 'Includes not available'], 503);
        }

        $types = array_filter(array_keys(config('cms.types', [])), fn ($type) => isset($all[$type]));
        $includes = array_combine($types, array_map(fn ($type) => $all[$type], $types));

        return new JsonResponse(['data' => $includes, 'statusCode' => 200, 'statusText' => 'OK']);
    }

    public function getSitemap(Request $request)
    {
        // Try to get sitemap from S3 bucket first
        if (config('cms.sitemap.folder')) {
            $sitemapUrl = 'https://' . config('filesystems.disks.s3.url') . '/xmlsitemap/' . config('cms.sitemap.folder') . '/1.xml';
            $sitemapData = @file_get_contents($sitemapUrl);

            if ($sitemapData !== false) {
                return response($sitemapData)->header('Content-Type', 'text/xml');
            }
        }

        // Fallback: build sitemap from Drupal content
        $cacheKey = 'items';

        Cache::remember($cacheKey, 3600, function () {
            return $this->fillMap();
        });

        return response()->view('api-gateway-drupal::sitemap', [
            'posts' => Cache::get($cacheKey),
        ])->header('Content-Type', 'text/xml');
    }

    // Drupal sends the edit date as an ISO 8601 string.
    private function formatDate($date): ?string
    {
        return $date ? Carbon::parse($date)->toAtomString() : null;
    }

    private function fillMap()
    {
        $items = [];
        foreach (config('app.supported_locales') as $locale) {
            foreach (array_keys(config('cms.types')) as $type) {
                $page = 1;

                // Same test as the langcode filter on the content endpoints: a type
                // that is exempt there holds items that belong to every locale.
                $perLanguage = config('cms.langcode_filter.enabled', true)
                    && !in_array($type, config('cms.langcode_filter.except_types', []), true);

                while (1) {
                    if ($data = $this->fetchPageForType($page, $locale, $type)) {
                        $data->each(function ($item) use ($locale, $perLanguage, &$items) {
                            // Without a translation Drupal returns the item in its original
                            // language, and the page does not exist under this locale.
                            if ($perLanguage && isset($item->langcode) && $item->langcode !== $locale) {
                                return;
                            }

                            $url = config('app.website_url') . (($locale === config('app.base_locale', 'nl')) ? $item->slug : '/' . $locale . $item->slug);
                            if (Carbon::now()->timestamp >= strtotime($item->publish_date)) {
                                $lastModified = $item->edit_date;

                                $items[] = [$url, $this->formatDate($lastModified), 1.0, 'weekly'];
                            }
                        });
                    } else {
                        break;
                    }

                    ++$page;
                }
            }
        }

        return $items;
    }

    private function fetchPageForType(int $page, $locale, $type)
    {
        // Sorted on node id: without a fixed order two pages can overlap.
        return DataService::getContentTypeByQuery([
            'page' => ['offset' => ($page - 1) * self::SITEMAP_PAGE_SIZE, 'limit' => self::SITEMAP_PAGE_SIZE],
            'sort' => 'drupal_internal__nid',
        ], $locale, $type);
    }
}
