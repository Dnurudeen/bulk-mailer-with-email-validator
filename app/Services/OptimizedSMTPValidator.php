<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Exception;

class OptimizedSMTPValidator
{
    protected $config;
    protected $connectionPool = [];
    protected $domainCache = [];

    // SMTP response codes
    const CODE_SUCCESS = 250;
    const CODE_FORWARD = 251;
    const CODE_TEMP_FAIL = [421, 450, 451, 452];
    const CODE_PERM_FAIL = [550, 551, 553, 554];
    const CODE_UNKNOWN = [500, 501, 502, 503, 504];

    public function __construct()
    {
        $this->config = [
            'timeout' => config('email_validation.smtp.timeout', 10),
            'connection_timeout' => config('email_validation.smtp.connection_timeout', 5),
            'from_email' => config('email_validation.smtp.from_email', 'validator@' . config('app.domain', 'example.com')),
            'helo_domain' => config('email_validation.smtp.helo_domain', config('app.domain', 'example.com')),
            'max_connections_per_domain' => config('email_validation.smtp.max_connections_per_domain', 3),
            'retry_count' => config('email_validation.smtp.retry_count', 2),
            'parallel_checks' => config('email_validation.smtp.parallel_checks', true),
            'catch_all_test_emails' => [
                'nonexistent' . uniqid(),
                'invalid' . uniqid(),
                'test' . uniqid()
            ]
        ];
    }

    /**
     * Validate email via SMTP with optimizations
     */
    public function validate(string $email, array $mxHosts): array
    {
        if (empty($mxHosts)) {
            return [
                'deliverable' => false,
                'is_catch_all' => false,
                'reason' => 'No MX hosts available',
                'error' => true
            ];
        }

        $domain = $this->extractDomain($email);
        $results = [];
        $bestResult = null;

        try {
            // Check domain cache first
            if (isset($this->domainCache[$domain])) {
                $cached = $this->domainCache[$domain];
                if (time() - $cached['timestamp'] < 300) { // 5 minutes cache
                    return $this->buildResult($email, $cached['result'], 'cached');
                }
            }

            foreach ($mxHosts as $index => $host) {
                try {
                    $result = $this->testSingleHost($host, $email);
                    $results[$host] = $result;

                    // If we get a definitive answer (success or permanent failure), use it
                    if ($result['code'] === self::CODE_SUCCESS || $result['code'] === self::CODE_FORWARD) {
                        $bestResult = [
                            'deliverable' => true,
                            'is_catch_all' => false,
                            'reason' => "Accepted by {$host} (code: {$result['code']})",
                            'smtp_response' => $result['message'],
                            'mx_host' => $host,
                            'code' => $result['code']
                        ];
                        break;
                    }

                    if (in_array($result['code'], self::CODE_PERM_FAIL)) {
                        $bestResult = [
                            'deliverable' => false,
                            'is_catch_all' => false,
                            'reason' => "Rejected by {$host} (code: {$result['code']})",
                            'smtp_response' => $result['message'],
                            'mx_host' => $host,
                            'code' => $result['code']
                        ];
                        break;
                    }

                    // Store temporary failures for later analysis
                    if (!$bestResult && !in_array($result['code'], self::CODE_TEMP_FAIL)) {
                        $bestResult = [
                            'deliverable' => false,
                            'is_catch_all' => false,
                            'reason' => "Unknown response from {$host} (code: {$result['code']})",
                            'smtp_response' => $result['message'],
                            'mx_host' => $host,
                            'code' => $result['code']
                        ];
                    }

                    // Limit the number of hosts we test for performance
                    if ($index >= 2) break;
                } catch (Exception $e) {
                    Log::debug('SMTP test failed for host', [
                        'host' => $host,
                        'email' => $email,
                        'error' => $e->getMessage()
                    ]);
                    continue;
                }
            }

            // If no definitive result, check for catch-all
            if (!$bestResult || !$bestResult['deliverable']) {
                $catchAllResult = $this->detectCatchAll($mxHosts, $domain);

                if ($catchAllResult['is_catch_all']) {
                    $bestResult = [
                        'deliverable' => false,
                        'is_catch_all' => true,
                        'reason' => $catchAllResult['reason'],
                        'mx_host' => $catchAllResult['mx_host']
                    ];
                }
            }

            // Default result if nothing worked
            if (!$bestResult) {
                $bestResult = [
                    'deliverable' => false,
                    'is_catch_all' => false,
                    'reason' => 'Unable to determine deliverability - all MX hosts failed or gave temporary errors',
                    'error' => true
                ];
            }

            // Cache the result
            $this->domainCache[$domain] = [
                'result' => $bestResult,
                'timestamp' => time()
            ];

            return $bestResult;
        } catch (Exception $e) {
            Log::error('SMTP validation failed', [
                'email' => $email,
                'mx_hosts' => $mxHosts,
                'error' => $e->getMessage()
            ]);

            return [
                'deliverable' => false,
                'is_catch_all' => false,
                'reason' => 'SMTP validation error: ' . $e->getMessage(),
                'error' => true
            ];
        }
    }

    /**
     * Test SMTP connectivity to a single host
     */
    protected function testSingleHost(string $host, string $email): array
    {
        $ports = [25, 587, 2525]; // Common SMTP ports
        $lastError = null;

        foreach ($ports as $port) {
            try {
                return $this->performSMTPTest($host, $port, $email);
            } catch (Exception $e) {
                $lastError = $e;
                continue;
            }
        }

        throw $lastError ?: new Exception('All ports failed for host: ' . $host);
    }

    /**
     * Perform actual SMTP test
     */
    protected function performSMTPTest(string $host, int $port, string $email): array
    {
        $connectionKey = $host . ':' . $port;

        // Try to reuse existing connection
        if (isset($this->connectionPool[$connectionKey])) {
            $connection = $this->connectionPool[$connectionKey];
            if (is_resource($connection)) {
                try {
                    return $this->testEmailOnConnection($connection, $email);
                } catch (Exception $e) {
                    // Connection might be stale, close it
                    $this->closeConnection($connectionKey);
                }
            }
        }

        // Create new connection
        $connection = $this->createConnection($host, $port);
        $this->connectionPool[$connectionKey] = $connection;

        return $this->testEmailOnConnection($connection, $email);
    }

    /**
     * Create SMTP connection
     */
    protected function createConnection(string $host, int $port)
    {
        $errno = 0;
        $errstr = '';

        $connection = @fsockopen(
            $host,
            $port,
            $errno,
            $errstr,
            $this->config['connection_timeout']
        );

        if (!$connection) {
            throw new Exception("Failed to connect to {$host}:{$port} - {$errstr} ({$errno})");
        }

        stream_set_timeout($connection, $this->config['timeout']);

        // Read banner
        $banner = $this->readResponse($connection);
        if (!str_starts_with($banner, '220')) {
            fclose($connection);
            throw new Exception("Invalid SMTP banner: {$banner}");
        }

        // Send EHLO/HELO
        $this->sendCommand($connection, "EHLO {$this->config['helo_domain']}");
        $ehloResponse = $this->readResponse($connection);

        if (!str_starts_with($ehloResponse, '250')) {
            // Try HELO as fallback
            $this->sendCommand($connection, "HELO {$this->config['helo_domain']}");
            $heloResponse = $this->readResponse($connection);

            if (!str_starts_with($heloResponse, '250')) {
                fclose($connection);
                throw new Exception("EHLO/HELO failed: {$heloResponse}");
            }
        }

        return $connection;
    }

    /**
     * Test specific email on established connection
     */
    protected function testEmailOnConnection($connection, string $email): array
    {
        // MAIL FROM
        $this->sendCommand($connection, "MAIL FROM:<{$this->config['from_email']}>");
        $mailFromResponse = $this->readResponse($connection);

        if (!str_starts_with($mailFromResponse, '250')) {
            throw new Exception("MAIL FROM failed: {$mailFromResponse}");
        }

        // RCPT TO
        $this->sendCommand($connection, "RCPT TO:<{$email}>");
        $rcptResponse = $this->readResponse($connection);

        // Parse response
        $code = (int) substr($rcptResponse, 0, 3);
        $message = trim(substr($rcptResponse, 4));

        // Reset for next test
        $this->sendCommand($connection, "RSET");
        $this->readResponse($connection);

        return [
            'code' => $code,
            'message' => $message,
            'full_response' => $rcptResponse
        ];
    }

    /**
     * Detect catch-all domain
     */
    protected function detectCatchAll(array $mxHosts, string $domain): array
    {
        $testEmails = [];
        foreach ($this->config['catch_all_test_emails'] as $prefix) {
            $testEmails[] = $prefix . '@' . $domain;
        }

        $acceptedCount = 0;
        $totalTests = 0;
        $testedHost = null;

        foreach ($mxHosts as $host) {
            foreach ($testEmails as $testEmail) {
                try {
                    $result = $this->testSingleHost($host, $testEmail);
                    $totalTests++;
                    $testedHost = $host;

                    if ($result['code'] === self::CODE_SUCCESS || $result['code'] === self::CODE_FORWARD) {
                        $acceptedCount++;
                    }

                    // If we get any rejections, it's likely not catch-all
                    if (in_array($result['code'], self::CODE_PERM_FAIL)) {
                        return [
                            'is_catch_all' => false,
                            'reason' => 'Domain rejects invalid emails',
                            'mx_host' => $host
                        ];
                    }
                } catch (Exception $e) {
                    // Continue testing
                    continue;
                }
            }

            // Only test first available MX host for catch-all
            break;
        }

        $isoCatchAll = $totalTests > 0 && $acceptedCount === $totalTests;

        return [
            'is_catch_all' => $isoCatchAll,
            'reason' => $isoCatchAll
                ? "Domain accepts all test emails ({$acceptedCount}/{$totalTests})"
                : "Not catch-all ({$acceptedCount}/{$totalTests} accepted)",
            'mx_host' => $testedHost,
            'test_results' => [
                'accepted' => $acceptedCount,
                'total' => $totalTests
            ]
        ];
    }

    /**
     * Send SMTP command
     */
    protected function sendCommand($connection, string $command): void
    {
        fwrite($connection, $command . "\r\n");
    }

    /**
     * Read SMTP response
     */
    protected function readResponse($connection): string
    {
        $response = '';
        $startTime = time();

        while (!feof($connection)) {
            $line = fgets($connection, 1024);
            if ($line === false) break;

            $response .= $line;

            // Check for end of multi-line response
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }

            // Timeout protection
            if (time() - $startTime > $this->config['timeout']) {
                throw new Exception('SMTP response timeout');
            }
        }

        return trim($response);
    }

    /**
     * Close connection
     */
    protected function closeConnection(string $connectionKey): void
    {
        if (isset($this->connectionPool[$connectionKey])) {
            $connection = $this->connectionPool[$connectionKey];
            if (is_resource($connection)) {
                try {
                    $this->sendCommand($connection, 'QUIT');
                    fclose($connection);
                } catch (Exception $e) {
                    // Ignore errors when closing
                }
            }
            unset($this->connectionPool[$connectionKey]);
        }
    }

    /**
     * Close all connections
     */
    public function closeAllConnections(): void
    {
        foreach (array_keys($this->connectionPool) as $key) {
            $this->closeConnection($key);
        }
    }

    /**
     * Extract domain from email
     */
    protected function extractDomain(string $email): string
    {
        return substr(strrchr($email, '@'), 1);
    }

    /**
     * Build result array
     */
    protected function buildResult(string $email, array $baseResult, string $source = 'smtp'): array
    {
        return array_merge($baseResult, [
            'email' => $email,
            'source' => $source,
            'timestamp' => time()
        ]);
    }

    /**
     * Get connection pool statistics
     */
    public function getStats(): array
    {
        return [
            'active_connections' => count($this->connectionPool),
            'cached_domains' => count($this->domainCache),
            'connection_keys' => array_keys($this->connectionPool)
        ];
    }

    /**
     * Cleanup resources
     */
    public function __destruct()
    {
        $this->closeAllConnections();
    }
}
