<?php

namespace App\Jobs;

use App\Models\Batch;
use App\Models\Email;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ProcessUploadedFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $batch;
    public $timeout = 3600; // 1 hour
    public $tries = 3;

    public function __construct(Batch $batch)
    {
        $this->batch = $batch;
    }

    public function handle()
    {
        try {
            Log::info('Processing batch', ['batch_id' => $this->batch->id]);

            $path = Storage::path($this->batch->file_path);
            if (!file_exists($path)) {
                throw new \Exception("File not found: {$path}");
            }

            $handle = fopen($path, 'r');
            $processed = 0;

            while (($line = fgetcsv($handle)) !== false) {
                $email = trim($line[0] ?? '');

                if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }

                $emailRecord = Email::create([
                    'email' => $email,
                    'batch_id' => $this->batch->id,
                    'status' => 'pending'
                ]);

                $processed++;
                
                // Dispatch validation job
                ValidateEmail::dispatch($emailRecord);
                
                event(new \App\Events\EmailUpdated($emailRecord));
                // if ($processed % 100 == 0) {
                //     Log::info("Processed {$processed} emails", ['batch_id' => $this->batch->id]);
                // }
            }

            fclose($handle);
            $this->batch->update(['status' => 'processing']);

            Log::info('Batch processing complete', [
                'batch_id' => $this->batch->id,
                'emails_processed' => $processed
            ]);
        } catch (\Exception $e) {
            Log::error('Batch processing failed', [
                'batch_id' => $this->batch->id,
                'error' => $e->getMessage()
            ]);

            $this->batch->update(['status' => 'failed']);
            throw $e;
        }
    }

    public function failed(\Throwable $exception)
    {
        Log::error('Job failed', [
            'batch_id' => $this->batch->id,
            'error' => $exception->getMessage()
        ]);

        $this->batch->update(['status' => 'failed']);
    }
}
