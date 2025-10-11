<?php
// app/Jobs/ValidateEmail.php
namespace App\Jobs;

use App\Events\EmailUpdated;
use App\Models\Email;
use App\Services\AdvancedEmailValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Exception;
use Throwable;

class ValidateEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120; // 2 minutes
    public int $maxExceptions = 3;
    public $backoff = [30, 60, 120]; // Progressive backoff in seconds
    public $emailRecord;
    public $retryUntil;

    public function __construct(Email $email)
    {
        $this->emailRecord = $email;
        $this->retryUntil = now()->addHours(2); // Give up after 2 hours
    }

    public function handle(AdvancedEmailValidator $validator)
    {
        $email = $this->emailRecord;
        $validationStartTime = microtime(true);

        try {
            // Check if batch is paused before processing
            if ($email->batch && $email->batch->status === 'paused') {
                Log::info('Skipping email validation - batch is paused', [
                    'email_id' => $email->id,
                    'batch_id' => $email->batch_id
                ]);
                return;
            }

            // Mark as processing
            $email->update(['status' => 'processing']);

            Log::info('Starting email validation', [
                'email_id' => $email->id,
                'email' => $email->email,
                'attempt' => $this->attempts()
            ]);

            // Run advanced validation
            $result = $validator->validate($email->email);

            // Map advanced validation results to our simplified status
            $status = $this->mapValidationStatus($result['status']);

            // Prepare update data
            $updateData = [
                'status' => $status,
                'reason' => $result['reason'] ?? null,
                'is_disposable' => $result['is_disposable'] ?? false,
                'is_catch_all_tested' => true,
                'validation_metadata' => json_encode([
                    'risk_score' => $result['risk_score'] ?? 0,
                    'is_role' => $result['is_role'] ?? false,
                    'is_catch_all' => $result['is_catch_all'] ?? false,
                    'deliverable' => $result['deliverable'] ?? false,
                    'validation_time' => $result['validation_time'] ?? 0,
                    'validation_id' => $result['validation_id'] ?? null,
                    'checks' => $result['checks'] ?? [],
                    'cached' => $result['cached'] ?? false
                ])
            ];

            // Save results
            $email->update($updateData);

            $validationTime = round((microtime(true) - $validationStartTime) * 1000, 2);

            Log::info('Email validation completed', [
                'email_id' => $email->id,
                'email' => $email->email,
                'status' => $status,
                'validation_time' => $validationTime,
                'attempt' => $this->attempts(),
                'risk_score' => $result['risk_score'] ?? 0
            ]);

            // Broadcast update if batch is still running
            if (!$email->batch || $email->batch->status !== 'paused') {
                event(new EmailUpdated($email->fresh()));
            }
        } catch (Throwable $e) {
            $this->handleValidationError($email, $e, $validationStartTime);
        }
    }

    /**
     * Handle validation errors with proper logging and retry logic
     */
    protected function handleValidationError(Email $email, Throwable $e, float $startTime): void
    {
        $validationTime = round((microtime(true) - $startTime) * 1000, 2);
        $attempt = $this->attempts();

        Log::error('Email validation failed', [
            'email_id' => $email->id,
            'email' => $email->email,
            'attempt' => $attempt,
            'max_attempts' => $this->tries,
            'error' => $e->getMessage(),
            'validation_time' => $validationTime,
            'trace' => $e->getTraceAsString()
        ]);

        // If this is the final attempt, mark as failed
        if ($attempt >= $this->tries) {
            $email->update([
                'status' => 'failed',
                'reason' => 'Validation failed after ' . $this->tries . ' attempts: ' . $e->getMessage(),
                'validation_metadata' => json_encode([
                    'error' => $e->getMessage(),
                    'final_attempt' => $attempt,
                    'validation_time' => $validationTime,
                    'failed_at' => now()->toISOString()
                ])
            ]);

            Log::warning('Email marked as failed after max attempts', [
                'email_id' => $email->id,
                'email' => $email->email,
                'attempts' => $attempt
            ]);

            // Still broadcast the failed state
            if (!$email->batch || $email->batch->status !== 'paused') {
                event(new EmailUpdated($email->fresh()));
            }
        } else {
            // Mark as pending for retry
            $email->update([
                'status' => 'pending',
                'reason' => 'Retrying validation (attempt ' . ($attempt + 1) . '/' . $this->tries . ')'
            ]);
        }

        // Re-throw to trigger Laravel's retry mechanism
        throw $e;
    }

    /**
     * Map advanced validation status to our simplified status
     */
    protected function mapValidationStatus(string $advancedStatus): string
    {
        return match ($advancedStatus) {
            AdvancedEmailValidator::STATUS_VALID => 'valid',
            AdvancedEmailValidator::STATUS_INVALID => 'invalid',
            AdvancedEmailValidator::STATUS_DISPOSABLE => 'invalid',
            AdvancedEmailValidator::STATUS_ROLE => 'role',
            AdvancedEmailValidator::STATUS_CATCH_ALL => 'catch-all',
            AdvancedEmailValidator::STATUS_RISKY => 'risky',
            default => 'unknown'
        };
    }

    /**
     * Handle job failure
     */
    public function failed(Throwable $exception): void
    {
        $email = $this->emailRecord;

        Log::error('Email validation job permanently failed', [
            'email_id' => $email->id,
            'email' => $email->email,
            'error' => $exception->getMessage(),
            'attempts' => $this->attempts()
        ]);

        // Mark email as failed
        $email->update([
            'status' => 'failed',
            'reason' => 'Job failed permanently: ' . $exception->getMessage(),
            'validation_metadata' => json_encode([
                'job_failed' => true,
                'error' => $exception->getMessage(),
                'failed_at' => now()->toISOString(),
                'total_attempts' => $this->attempts()
            ])
        ]);

        // Broadcast the failed state
        if (!$email->batch || $email->batch->status !== 'paused') {
            event(new EmailUpdated($email->fresh()));
        }
    }

    /**
     * Calculate dynamic backoff based on attempt number
     */
    public function backoff(): array
    {
        return $this->backoff;
    }

    /**
     * Determine if the job should be retried based on the exception
     */
    public function retryUntil()
    {
        return $this->retryUntil;
    }
}
