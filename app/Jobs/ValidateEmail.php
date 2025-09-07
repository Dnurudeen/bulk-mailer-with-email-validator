<?php
// app/Jobs/ValidateEmail.php
namespace App\Jobs;

use App\Events\EmailUpdated;
use App\Models\Email;
use App\Services\SMTPValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ValidateEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public $timeout = 30000;
    public $emailRecord;

    public function __construct(Email $email)
    {
        $this->emailRecord = $email;
    }

    public function handle(SMTPValidator $validator)
    {
        $email = $this->emailRecord; // this stays a model instance

        // run validation
        $res = $validator->validate($email->email);

        // Save results
        $email->update([
            'status' => $res['status'] ?? 'unknown',
            'reason' => $res['reason'] ?? null,
            'is_disposable' => $res['is_disposable'] ?? false,
            'is_catch_all_tested' => true
        ]);

        if ($email->batch && $email->batch->status === 'paused') {
            return; // do not process if batch is paused
        }

        event(new EmailUpdated($email->fresh()));
    }
}
