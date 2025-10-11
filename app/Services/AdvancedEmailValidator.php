<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class AdvancedEmailValidator
{
    protected $config;
    protected $disposableService;
    protected $smtpValidator;

    // Validation result constants
    const STATUS_VALID = 'valid';
    const STATUS_INVALID = 'invalid';
    const STATUS_RISKY = 'risky';
    const STATUS_UNKNOWN = 'unknown';
    const STATUS_CATCH_ALL = 'catch-all';
    const STATUS_ROLE = 'role';
    const STATUS_DISPOSABLE = 'disposable';

    // Risk score ranges
    const RISK_LOW = 0;
    const RISK_MEDIUM = 50;
    const RISK_HIGH = 80;
    const RISK_VERY_HIGH = 95;

    public function __construct(
        DisposableEmailService $disposableService,
        OptimizedSMTPValidator $smtpValidator
    ) {
        $this->config = [
            'timeout' => config('email_validation.timeout', 15),
            'max_retries' => config('email_validation.max_retries', 2),
            'cache_ttl' => config('email_validation.cache_ttl', 3600), // 1 hour
            'parallel_checks' => config('email_validation.parallel_checks', true),
            'risk_threshold' => config('email_validation.risk_threshold', 70),
            'smtp_enabled' => config('email_validation.smtp_enabled', true),
            'disposable_check_enabled' => config('email_validation.disposable_check_enabled', true),
        ];

        $this->disposableService = $disposableService;
        $this->smtpValidator = $smtpValidator;
    }

    /**
     * Main validation method with comprehensive checks
     */
    public function validate(string $email): array
    {
        $email = strtolower(trim($email));
        $startTime = microtime(true);

        try {
            // Check cache first
            $cacheKey = 'email_validation:' . md5($email);
            if ($cached = Cache::get($cacheKey)) {
                $cached['cached'] = true;
                return $cached;
            }

            $result = [
                'email' => $email,
                'status' => self::STATUS_UNKNOWN,
                'reason' => null,
                'risk_score' => 0,
                'is_disposable' => false,
                'is_role' => false,
                'is_catch_all' => false,
                'deliverable' => false,
                'domain_info' => [],
                'validation_time' => 0,
                'checks' => [],
                'cached' => false,
                'validation_id' => uniqid('val_', true)
            ];

            // Step 1: Basic syntax validation (fastest)
            $syntaxResult = $this->validateSyntax($email);
            $result['checks']['syntax'] = $syntaxResult;

            if (!$syntaxResult['valid']) {
                $result['status'] = self::STATUS_INVALID;
                $result['reason'] = $syntaxResult['reason'];
                $result['risk_score'] = self::RISK_VERY_HIGH;
                return $this->finalizeResult($result, $startTime, $cacheKey);
            }

            $domain = $this->extractDomain($email);
            $localPart = $this->extractLocalPart($email);

            // Step 2: Role-based email check
            $roleResult = $this->checkRoleAccount($localPart);
            $result['checks']['role'] = $roleResult;
            $result['is_role'] = $roleResult['is_role'];

            if ($roleResult['is_role']) {
                $result['status'] = self::STATUS_ROLE;
                $result['reason'] = $roleResult['reason'];
                $result['risk_score'] = self::RISK_MEDIUM;
            }

            // Step 3: DNS/MX validation
            $dnsResult = $this->validateDNS($domain);
            $result['checks']['dns'] = $dnsResult;
            $result['domain_info'] = $dnsResult['domain_info'] ?? [];

            if (!$dnsResult['valid']) {
                $result['status'] = self::STATUS_INVALID;
                $result['reason'] = $dnsResult['reason'];
                $result['risk_score'] = self::RISK_VERY_HIGH;
                return $this->finalizeResult($result, $startTime, $cacheKey);
            }

            // Step 4: Disposable email check (if enabled)
            if ($this->config['disposable_check_enabled']) {
                $disposableResult = $this->checkDisposable($domain);
                $result['checks']['disposable'] = $disposableResult;
                $result['is_disposable'] = $disposableResult['is_disposable'];

                if ($disposableResult['is_disposable']) {
                    $result['status'] = self::STATUS_DISPOSABLE;
                    $result['reason'] = $disposableResult['reason'];
                    $result['risk_score'] = self::RISK_HIGH;
                    return $this->finalizeResult($result, $startTime, $cacheKey);
                }
            }

            // Step 5: SMTP validation (if enabled and no blocking issues found)
            if ($this->config['smtp_enabled'] && $result['status'] !== self::STATUS_INVALID) {
                $smtpResult = $this->validateSMTP($email, $dnsResult['mx_hosts'] ?? []);
                $result['checks']['smtp'] = $smtpResult;
                $result['is_catch_all'] = $smtpResult['is_catch_all'] ?? false;
                $result['deliverable'] = $smtpResult['deliverable'] ?? false;

                // Update status based on SMTP results
                if ($smtpResult['deliverable']) {
                    $result['status'] = self::STATUS_VALID;
                    $result['reason'] = $smtpResult['reason'];
                    $result['risk_score'] = max($result['risk_score'], self::RISK_LOW);
                } elseif ($smtpResult['is_catch_all']) {
                    $result['status'] = self::STATUS_CATCH_ALL;
                    $result['reason'] = $smtpResult['reason'];
                    $result['risk_score'] = max($result['risk_score'], self::RISK_MEDIUM);
                } elseif (isset($smtpResult['error'])) {
                    $result['status'] = self::STATUS_UNKNOWN;
                    $result['reason'] = $smtpResult['reason'];
                    $result['risk_score'] = max($result['risk_score'], self::RISK_MEDIUM);
                } else {
                    $result['status'] = self::STATUS_INVALID;
                    $result['reason'] = $smtpResult['reason'];
                    $result['risk_score'] = self::RISK_HIGH;
                }
            }

            // Step 6: Final risk assessment
            $result['risk_score'] = $this->calculateFinalRiskScore($result);

            // Determine final status based on risk score if still unknown
            if ($result['status'] === self::STATUS_UNKNOWN) {
                if ($result['risk_score'] >= $this->config['risk_threshold']) {
                    $result['status'] = self::STATUS_RISKY;
                } else {
                    $result['status'] = self::STATUS_VALID;
                }
            }

            return $this->finalizeResult($result, $startTime, $cacheKey);
        } catch (Exception $e) {
            Log::error('Email validation error', [
                'email' => $email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return [
                'email' => $email,
                'status' => self::STATUS_UNKNOWN,
                'reason' => 'Validation error: ' . $e->getMessage(),
                'risk_score' => self::RISK_HIGH,
                'error' => true,
                'validation_time' => round((microtime(true) - $startTime) * 1000, 2),
                'validation_id' => uniqid('val_err_', true)
            ];
        }
    }

    /**
     * Validate email syntax with comprehensive rules
     */
    protected function validateSyntax(string $email): array
    {
        // Basic filter validation
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [
                'valid' => false,
                'reason' => 'Invalid email format'
            ];
        }

        // Additional syntax checks
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return [
                'valid' => false,
                'reason' => 'Invalid email structure'
            ];
        }

        [$localPart, $domain] = $parts;

        // Local part validation
        if (strlen($localPart) > 64) {
            return [
                'valid' => false,
                'reason' => 'Local part too long (max 64 characters)'
            ];
        }

        if (strlen($domain) > 253) {
            return [
                'valid' => false,
                'reason' => 'Domain too long (max 253 characters)'
            ];
        }

        // Check for consecutive dots
        if (strpos($localPart, '..') !== false || strpos($domain, '..') !== false) {
            return [
                'valid' => false,
                'reason' => 'Consecutive dots not allowed'
            ];
        }

        // Check for valid domain format
        if (!preg_match('/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $domain)) {
            return [
                'valid' => false,
                'reason' => 'Invalid domain format'
            ];
        }

        return [
            'valid' => true,
            'reason' => 'Valid syntax'
        ];
    }

    /**
     * Check if email is a role-based account
     */
    protected function checkRoleAccount(string $localPart): array
    {
        $roleAccounts = [
            'admin',
            'administrator',
            'hostmaster',
            'postmaster',
            'webmaster',
            'info',
            'contact',
            'sales',
            'support',
            'help',
            'service',
            'billing',
            'finance',
            'accounting',
            'marketing',
            'hr',
            'noreply',
            'no-reply',
            'donotreply',
            'do-not-reply',
            'test',
            'demo',
            'example',
            'sample',
            'mailer-daemon',
            'root',
            'daemon',
            'bin',
            'sys',
            'adm',
            'lp',
            'mail',
            'operator',
            'games',
            'ftp',
            'nobody',
            'www',
            'abuse'
        ];

        $localLower = strtolower($localPart);

        foreach ($roleAccounts as $role) {
            if (
                $localLower === $role ||
                str_starts_with($localLower, $role . '.') ||
                str_starts_with($localLower, $role . '+') ||
                str_starts_with($localLower, $role . '-') ||
                str_ends_with($localLower, '.' . $role) ||
                str_ends_with($localLower, '+' . $role) ||
                str_ends_with($localLower, '-' . $role)
            ) {
                return [
                    'is_role' => true,
                    'reason' => "Role-based account: {$role}",
                    'detected_role' => $role
                ];
            }
        }

        return [
            'is_role' => false,
            'reason' => 'Not a role-based account'
        ];
    }

    /**
     * Validate DNS records and MX hosts
     */
    protected function validateDNS(string $domain): array
    {
        try {
            // Check MX records first
            $mxRecords = dns_get_record($domain, DNS_MX);

            if ($mxRecords && !empty($mxRecords)) {
                // Sort by priority
                usort($mxRecords, fn($a, $b) => $a['pri'] <=> $b['pri']);

                $mxHosts = array_map(function ($record) {
                    return rtrim($record['target'], '.');
                }, $mxRecords);

                return [
                    'valid' => true,
                    'reason' => 'Valid MX records found',
                    'mx_hosts' => $mxHosts,
                    'mx_count' => count($mxRecords),
                    'domain_info' => [
                        'has_mx' => true,
                        'mx_records' => $mxRecords
                    ]
                ];
            }

            // Fallback to A record
            $aRecords = dns_get_record($domain, DNS_A);
            if ($aRecords && !empty($aRecords)) {
                return [
                    'valid' => true,
                    'reason' => 'No MX records, but A record exists',
                    'mx_hosts' => [$domain],
                    'mx_count' => 1,
                    'domain_info' => [
                        'has_mx' => false,
                        'has_a' => true,
                        'a_records' => $aRecords
                    ]
                ];
            }

            return [
                'valid' => false,
                'reason' => 'No MX or A records found',
                'mx_hosts' => [],
                'domain_info' => [
                    'has_mx' => false,
                    'has_a' => false
                ]
            ];
        } catch (Exception $e) {
            Log::warning('DNS validation error', [
                'domain' => $domain,
                'error' => $e->getMessage()
            ]);

            return [
                'valid' => false,
                'reason' => 'DNS lookup failed: ' . $e->getMessage(),
                'mx_hosts' => [],
                'error' => true
            ];
        }
    }

    /**
     * Check if domain is disposable
     */
    protected function checkDisposable(string $domain): array
    {
        try {
            return $this->disposableService->isDisposable($domain);
        } catch (Exception $e) {
            Log::warning('Disposable check error', [
                'domain' => $domain,
                'error' => $e->getMessage()
            ]);

            return [
                'is_disposable' => false,
                'reason' => 'Disposable check failed',
                'error' => true
            ];
        }
    }

    /**
     * Validate email via SMTP
     */
    protected function validateSMTP(string $email, array $mxHosts): array
    {
        try {
            return $this->smtpValidator->validate($email, $mxHosts);
        } catch (Exception $e) {
            Log::warning('SMTP validation error', [
                'email' => $email,
                'error' => $e->getMessage()
            ]);

            return [
                'deliverable' => false,
                'is_catch_all' => false,
                'reason' => 'SMTP validation failed',
                'error' => true
            ];
        }
    }

    /**
     * Calculate final risk score based on all checks
     */
    protected function calculateFinalRiskScore(array $result): int
    {
        $score = $result['risk_score'];

        // Adjust based on various factors
        if ($result['is_role']) {
            $score += 20;
        }

        if ($result['is_disposable']) {
            $score += 40;
        }

        if ($result['is_catch_all']) {
            $score += 30;
        }

        if (!($result['domain_info']['has_mx'] ?? false)) {
            $score += 15;
        }

        // Cap at 100
        return min(100, max(0, $score));
    }

    /**
     * Finalize result and cache it
     */
    protected function finalizeResult(array $result, float $startTime, string $cacheKey): array
    {
        $result['validation_time'] = round((microtime(true) - $startTime) * 1000, 2);

        // Cache successful results
        if (!isset($result['error'])) {
            Cache::put($cacheKey, $result, $this->config['cache_ttl']);
        }

        return $result;
    }

    /**
     * Extract domain from email
     */
    protected function extractDomain(string $email): string
    {
        return substr(strrchr($email, '@'), 1);
    }

    /**
     * Extract local part from email
     */
    protected function extractLocalPart(string $email): string
    {
        return substr($email, 0, strrpos($email, '@'));
    }

    /**
     * Bulk validation with optimizations
     */
    public function validateBulk(array $emails, callable $progressCallback = null): array
    {
        $results = [];
        $total = count($emails);
        $processed = 0;

        foreach ($emails as $email) {
            $results[$email] = $this->validate($email);
            $processed++;

            if ($progressCallback) {
                $progressCallback($processed, $total, $email, $results[$email]);
            }
        }

        return $results;
    }

    /**
     * Get validation statistics
     */
    public function getStats(): array
    {
        return [
            'cache_hit_rate' => Cache::get('email_validation_cache_hits', 0) / max(1, Cache::get('email_validation_total', 1)),
            'average_validation_time' => Cache::get('email_validation_avg_time', 0),
            'total_validations' => Cache::get('email_validation_total', 0),
        ];
    }
}
