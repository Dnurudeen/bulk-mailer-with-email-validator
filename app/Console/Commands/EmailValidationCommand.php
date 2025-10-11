<?php

namespace App\Console\Commands;

use App\Services\AdvancedEmailValidator;
use App\Services\DisposableEmailService;
use App\Services\OptimizedSMTPValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class EmailValidationCommand extends Command
{
    protected $signature = 'email:validate 
                           {email? : Email address to validate}
                           {--test : Run a comprehensive test suite}
                           {--stats : Show validation statistics}
                           {--clear-cache : Clear validation cache}
                           {--update-disposable : Update disposable email list}
                           {--bulk= : Validate emails from file}';

    protected $description = 'Advanced email validation management and testing';

    public function handle(
        AdvancedEmailValidator $validator,
        DisposableEmailService $disposableService,
        OptimizedSMTPValidator $smtpValidator
    ): int {
        if ($this->option('stats')) {
            return $this->showStats($validator, $disposableService, $smtpValidator);
        }

        if ($this->option('clear-cache')) {
            return $this->clearCache();
        }

        if ($this->option('update-disposable')) {
            return $this->updateDisposableList($disposableService);
        }

        if ($this->option('test')) {
            return $this->runTests($validator);
        }

        if ($bulkFile = $this->option('bulk')) {
            return $this->validateBulk($validator, $bulkFile);
        }

        if ($email = $this->argument('email')) {
            return $this->validateSingle($validator, $email);
        }

        $this->info('Email Validation System');
        $this->info('Usage: php artisan email:validate [email] [options]');
        $this->info('Options:');
        $this->info('  --test             Run comprehensive test suite');
        $this->info('  --stats            Show validation statistics');
        $this->info('  --clear-cache      Clear validation cache');
        $this->info('  --update-disposable Update disposable email list');
        $this->info('  --bulk=file        Validate emails from file');

        return self::SUCCESS;
    }

    protected function validateSingle(AdvancedEmailValidator $validator, string $email): int
    {
        $this->info("Validating: {$email}");
        $this->line('');

        $startTime = microtime(true);
        $result = $validator->validate($email);
        $duration = round((microtime(true) - $startTime) * 1000, 2);

        // Display results
        $this->displayResult($result, $duration);

        return self::SUCCESS;
    }

    protected function validateBulk(AdvancedEmailValidator $validator, string $filePath): int
    {
        if (!file_exists($filePath)) {
            $this->error("File not found: {$filePath}");
            return self::FAILURE;
        }

        $emails = array_filter(
            array_map('trim', file($filePath, FILE_IGNORE_NEW_LINES)),
            fn($email) => !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
        );

        if (empty($emails)) {
            $this->error('No valid emails found in file');
            return self::FAILURE;
        }

        $count = count($emails);
        $this->info("Validating {$count} emails from {$filePath}");
        $this->line('');

        $results = [];
        $progressBar = $this->output->createProgressBar($count);
        $progressBar->start();

        foreach ($emails as $email) {
            $result = $validator->validate($email);
            $results[] = [
                'email' => $email,
                'status' => $result['status'],
                'reason' => $result['reason'] ?? '',
                'risk_score' => $result['risk_score'] ?? 0,
                'time' => $result['validation_time'] ?? 0
            ];
            $progressBar->advance();
        }

        $progressBar->finish();
        $this->line('');
        $this->line('');

        // Summary
        $statusCounts = array_count_values(array_column($results, 'status'));
        $totalResults = count($results);
        $this->table(
            ['Status', 'Count', 'Percentage'],
            collect($statusCounts)->map(function ($statusCount, $status) use ($totalResults) {
                return [
                    ucfirst($status),
                    $statusCount,
                    round(($statusCount / $totalResults) * 100, 1) . '%'
                ];
            })->toArray()
        );

        // Export results
        $outputFile = pathinfo($filePath, PATHINFO_FILENAME) . '_results.csv';
        $this->exportResults($results, $outputFile);
        $this->info("Results exported to: {$outputFile}");

        return self::SUCCESS;
    }

    protected function runTests(AdvancedEmailValidator $validator): int
    {
        $this->info('Running comprehensive email validation tests...');
        $this->line('');

        $testEmails = [
            // Valid emails
            'test@gmail.com' => 'Should be valid',
            'user@outlook.com' => 'Should be valid',

            // Invalid syntax
            'invalid.email' => 'Invalid syntax',
            'test@' => 'Invalid syntax',
            '@domain.com' => 'Invalid syntax',

            // Disposable emails
            'test@10minutemail.com' => 'Disposable email',
            'user@guerrillamail.com' => 'Disposable email',

            // Role accounts
            'admin@example.com' => 'Role account',
            'noreply@example.com' => 'Role account',

            // Non-existent domains
            'test@thisisnotarealdomain12345.com' => 'Non-existent domain',
        ];

        $results = [];
        foreach ($testEmails as $email => $expected) {
            $this->info("Testing: {$email} ({$expected})");

            $startTime = microtime(true);
            $result = $validator->validate($email);
            $duration = round((microtime(true) - $startTime) * 1000, 2);

            $results[] = [
                'email' => $email,
                'expected' => $expected,
                'status' => $result['status'],
                'reason' => $result['reason'] ?? '',
                'duration' => $duration,
                'cached' => $result['cached'] ?? false
            ];

            $this->line("  Status: {$result['status']} ({$duration}ms)");
            if ($result['cached'] ?? false) {
                $this->line('  [CACHED]');
            }
            $this->line('');
        }

        // Summary table
        $this->table(
            ['Email', 'Expected', 'Actual', 'Duration (ms)', 'Cached'],
            collect($results)->map(function ($result) {
                return [
                    $result['email'],
                    $result['expected'],
                    $result['status'],
                    $result['duration'],
                    $result['cached'] ? 'Yes' : 'No'
                ];
            })->toArray()
        );

        return self::SUCCESS;
    }

    protected function showStats(
        AdvancedEmailValidator $validator,
        DisposableEmailService $disposableService,
        OptimizedSMTPValidator $smtpValidator
    ): int {
        $this->info('Email Validation System Statistics');
        $this->line('');

        // Advanced validator stats
        $validatorStats = $validator->getStats();
        $this->line('Validator Statistics:');
        foreach ($validatorStats as $key => $value) {
            $this->line("  {$key}: {$value}");
        }
        $this->line('');

        // Disposable service stats
        $disposableStats = $disposableService->getStats();
        $this->line('Disposable Email Service:');
        foreach ($disposableStats as $key => $value) {
            if ($key === 'last_update' && $value) {
                $value = date('Y-m-d H:i:s', $value);
            }
            $this->line("  {$key}: {$value}");
        }
        $this->line('');

        // SMTP validator stats
        $smtpStats = $smtpValidator->getStats();
        $this->line('SMTP Validator:');
        foreach ($smtpStats as $key => $value) {
            if (is_array($value)) {
                $value = implode(', ', $value);
            }
            $this->line("  {$key}: {$value}");
        }

        return self::SUCCESS;
    }

    protected function clearCache(): int
    {
        $this->info('Clearing email validation cache...');

        $patterns = [
            'email_validation:*',
            'disposable_check:*',
            'email_validation_*'
        ];

        foreach ($patterns as $pattern) {
            Cache::forget($pattern);
        }

        $this->info('Cache cleared successfully');
        return self::SUCCESS;
    }

    protected function updateDisposableList(DisposableEmailService $service): int
    {
        $this->info('Updating disposable email domain list...');

        if ($service->updateList()) {
            $this->info('Disposable email list updated successfully');
            $stats = $service->getStats();
            $this->info("Total domains: {$stats['local_list_count']}");
        } else {
            $this->error('Failed to update disposable email list');
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function displayResult(array $result, float $duration): void
    {
        $this->table(
            ['Property', 'Value'],
            [
                ['Email', $result['email']],
                ['Status', $result['status']],
                ['Reason', $result['reason'] ?? 'N/A'],
                ['Risk Score', $result['risk_score'] ?? 0],
                ['Disposable', $result['is_disposable'] ? 'Yes' : 'No'],
                ['Role Account', $result['is_role'] ? 'Yes' : 'No'],
                ['Catch-all', $result['is_catch_all'] ? 'Yes' : 'No'],
                ['Deliverable', $result['deliverable'] ? 'Yes' : 'No'],
                ['Validation Time', $duration . 'ms'],
                ['Cached', $result['cached'] ? 'Yes' : 'No'],
            ]
        );

        if (!empty($result['checks'])) {
            $this->line('');
            $this->info('Detailed Checks:');
            foreach ($result['checks'] as $check => $data) {
                $this->line("  {$check}: " . json_encode($data, JSON_PRETTY_PRINT));
            }
        }
    }

    protected function exportResults(array $results, string $filename): void
    {
        $handle = fopen($filename, 'w');
        fputcsv($handle, ['Email', 'Status', 'Reason', 'Risk Score', 'Validation Time (ms)']);

        foreach ($results as $result) {
            fputcsv($handle, [
                $result['email'],
                $result['status'],
                $result['reason'],
                $result['risk_score'],
                $result['time']
            ]);
        }

        fclose($handle);
    }
}
