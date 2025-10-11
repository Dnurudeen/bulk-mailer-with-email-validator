<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Exception;

class DisposableEmailService
{
    protected $config;
    protected $localList = [];
    protected $apiEndpoints;

    public function __construct()
    {
        $this->config = [
            'use_local_list' => config('email_validation.disposable.use_local_list', true),
            'use_api' => config('email_validation.disposable.use_api', true),
            'cache_ttl' => config('email_validation.disposable.cache_ttl', 86400), // 24 hours
            'timeout' => config('email_validation.disposable.timeout', 5),
        ];

        $this->apiEndpoints = [
            'kickbox' => config('email_validation.disposable.kickbox_api_key'),
            'disposable' => 'https://disposable.debounce.io/',
            'block_disposable' => 'https://block-disposable-email.com/easyapi/json/',
        ];

        $this->loadLocalList();
    }

    /**
     * Check if domain is disposable
     */
    public function isDisposable(string $domain): array
    {
        $domain = strtolower(trim($domain));
        $cacheKey = "disposable_check:{$domain}";

        // Check cache first
        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }

        $result = [
            'is_disposable' => false,
            'reason' => 'Not disposable',
            'source' => null,
            'confidence' => 0
        ];

        try {
            // Check local list first (fastest)
            if ($this->config['use_local_list']) {
                $localResult = $this->checkLocalList($domain);
                if ($localResult['is_disposable']) {
                    $result = $localResult;
                    Cache::put($cacheKey, $result, $this->config['cache_ttl']);
                    return $result;
                }
            }

            // Check via API if enabled
            if ($this->config['use_api']) {
                $apiResult = $this->checkViaAPI($domain);
                if ($apiResult['is_disposable']) {
                    $result = $apiResult;
                }
            }

            // Cache result
            Cache::put($cacheKey, $result, $this->config['cache_ttl']);
            return $result;
        } catch (Exception $e) {
            Log::warning('Disposable email check error', [
                'domain' => $domain,
                'error' => $e->getMessage()
            ]);

            return [
                'is_disposable' => false,
                'reason' => 'Check failed: ' . $e->getMessage(),
                'source' => 'error',
                'confidence' => 0,
                'error' => true
            ];
        }
    }

    /**
     * Check against local disposable domain list
     */
    protected function checkLocalList(string $domain): array
    {
        if (empty($this->localList)) {
            $this->loadLocalList();
        }

        $isDisposable = in_array($domain, $this->localList, true);

        return [
            'is_disposable' => $isDisposable,
            'reason' => $isDisposable ? 'Found in local disposable list' : 'Not in local disposable list',
            'source' => 'local_list',
            'confidence' => $isDisposable ? 95 : 0
        ];
    }

    /**
     * Check via external API
     */
    protected function checkViaAPI(string $domain): array
    {
        // Try multiple APIs for better coverage
        $apis = [
            'disposable_api' => [$this, 'checkDisposableAPI'],
            'block_disposable_api' => [$this, 'checkBlockDisposableAPI'],
        ];

        foreach ($apis as $apiName => $method) {
            try {
                $result = call_user_func($method, $domain);
                if ($result['is_disposable']) {
                    return $result;
                }
            } catch (Exception $e) {
                Log::debug("API {$apiName} failed for domain {$domain}", [
                    'error' => $e->getMessage()
                ]);
                continue;
            }
        }

        return [
            'is_disposable' => false,
            'reason' => 'Not disposable according to APIs',
            'source' => 'api_check',
            'confidence' => 70
        ];
    }

    /**
     * Check using disposable.debounce.io API
     */
    protected function checkDisposableAPI(string $domain): array
    {
        $response = Http::timeout($this->config['timeout'])
            ->get($this->apiEndpoints['disposable'], [
                'domain' => $domain
            ]);

        if ($response->successful()) {
            $data = $response->json();
            $isDisposable = isset($data['disposable']) && $data['disposable'] === true;

            return [
                'is_disposable' => $isDisposable,
                'reason' => $isDisposable ? 'Confirmed disposable by debounce.io' : 'Not disposable according to debounce.io',
                'source' => 'debounce_api',
                'confidence' => 90,
                'api_response' => $data
            ];
        }

        throw new Exception('Disposable API request failed: ' . $response->status());
    }

    /**
     * Check using block-disposable-email.com API
     */
    protected function checkBlockDisposableAPI(string $domain): array
    {
        $response = Http::timeout($this->config['timeout'])
            ->get($this->apiEndpoints['block_disposable'] . $domain);

        if ($response->successful()) {
            $data = $response->json();
            $isDisposable = isset($data['request_status']) && $data['request_status'] === 'success' &&
                isset($data['domain_status']) && $data['domain_status'] === 'block';

            return [
                'is_disposable' => $isDisposable,
                'reason' => $isDisposable ? 'Confirmed disposable by block-disposable-email.com' : 'Not disposable according to block-disposable-email.com',
                'source' => 'block_disposable_api',
                'confidence' => 85,
                'api_response' => $data
            ];
        }

        throw new Exception('Block disposable API request failed: ' . $response->status());
    }

    /**
     * Load local disposable domain list
     */
    protected function loadLocalList(): void
    {
        try {
            $listPath = storage_path('app/disposable_domains.txt');

            if (!file_exists($listPath)) {
                $this->downloadDisposableList($listPath);
            }

            if (file_exists($listPath)) {
                $contents = file_get_contents($listPath);
                $this->localList = array_filter(
                    array_map('trim', explode("\n", $contents)),
                    fn($domain) => !empty($domain) && !str_starts_with($domain, '#')
                );

                Log::info('Loaded disposable domain list', [
                    'count' => count($this->localList)
                ]);
            }
        } catch (Exception $e) {
            Log::error('Failed to load disposable domain list', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Download and update disposable domain list
     */
    protected function downloadDisposableList(string $path): void
    {
        try {
            // Download from a reliable source
            $sources = [
                'https://raw.githubusercontent.com/disposable/disposable-email-domains/master/domains.txt',
                'https://raw.githubusercontent.com/wesbos/burner-email-providers/master/emails.txt',
            ];

            foreach ($sources as $source) {
                try {
                    $response = Http::timeout(30)->get($source);
                    if ($response->successful()) {
                        file_put_contents($path, $response->body());
                        Log::info('Downloaded disposable domain list', [
                            'source' => $source,
                            'size' => strlen($response->body())
                        ]);
                        return;
                    }
                } catch (Exception $e) {
                    Log::warning('Failed to download from source', [
                        'source' => $source,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // Create a basic fallback list if download fails
            $fallbackList = [
                '10minutemail.com',
                'guerrillamail.com',
                'tempmail.org',
                'temp-mail.org',
                'throwaway.email',
                'maildrop.cc',
                'trashmail.com',
                'getnada.com',
                'yopmail.com'
            ];

            file_put_contents($path, implode("\n", $fallbackList));
            Log::info('Created fallback disposable domain list');
        } catch (Exception $e) {
            Log::error('Failed to create disposable domain list', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Update disposable domain list
     */
    public function updateList(): bool
    {
        try {
            $listPath = storage_path('app/disposable_domains.txt');

            // Backup existing list
            if (file_exists($listPath)) {
                copy($listPath, $listPath . '.backup');
            }

            $this->downloadDisposableList($listPath);
            $this->loadLocalList();

            // Clear related cache
            Cache::forget('disposable_check:*');

            return true;
        } catch (Exception $e) {
            Log::error('Failed to update disposable domain list', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Add domain to local list
     */
    public function addToLocalList(string $domain): bool
    {
        try {
            $domain = strtolower(trim($domain));

            if (!in_array($domain, $this->localList)) {
                $this->localList[] = $domain;

                $listPath = storage_path('app/disposable_domains.txt');
                file_put_contents($listPath, implode("\n", $this->localList));

                // Clear cache for this domain
                Cache::forget("disposable_check:{$domain}");

                return true;
            }

            return false;
        } catch (Exception $e) {
            Log::error('Failed to add domain to local list', [
                'domain' => $domain,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Get statistics
     */
    public function getStats(): array
    {
        return [
            'local_list_count' => count($this->localList),
            'last_update' => file_exists(storage_path('app/disposable_domains.txt'))
                ? filemtime(storage_path('app/disposable_domains.txt'))
                : null,
        ];
    }
}
