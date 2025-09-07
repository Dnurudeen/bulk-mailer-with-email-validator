<?php

namespace App\Http\Controllers;

use App\Jobs\ValidateEmail;
use App\Models\Batch;
use App\Models\Email;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EmailController extends Controller
{
    public function index(Request $request)
    {
        $currentBatchId = $request->get('batch_id');
        $emails = null; // empty by default

        if ($currentBatchId) {
            $emails = Email::with('batch')
                ->where('batch_id', $currentBatchId)
                ->oldest()
                ->paginate(20)
                ->withQueryString();
        }

        $batches = Batch::latest()->get();

        // Get status counts only for selected batch
        $statusCounts = Email::when($currentBatchId, function ($query) use ($currentBatchId) {
            return $query->where('batch_id', $currentBatchId);
        })
            ->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status')
            ->get();

        return view('emails.index', compact('emails', 'batches', 'statusCounts', 'currentBatchId'));
    }


    // upload CSV
    // public function upload(Request $request)
    // {
    //     $request->validate([
    //         'file' => 'required|file|mimes:csv,txt'
    //     ]);

    //     $batch = Batch::create([
    //         'name' => 'Batch ' . now()->format('Y-m-d H:i:s'),
    //         'status' => 'running',
    //     ]);

    //     $path = $request->file('file')->getRealPath();
    //     $handle = fopen($path, 'r');
    //     if ($handle === false) return back()->with('error', 'Cannot read file.');

    //     while (($line = fgetcsv($handle, 0, ',')) !== false) {
    //         $candidate = trim($line[0] ?? '');
    //         if (!$candidate) continue;

    //         $validator = Validator::make(['email' => $candidate], ['email' => 'required|email|max:255']);
    //         if ($validator->fails()) continue;

    //         $email = Email::firstOrCreate(
    //             ['email' => $candidate, 'batch_id' => $batch->id],
    //             ['status' => 'pending']
    //         );

    //         if ($email->status === 'pending') {
    //             ValidateEmail::dispatch($email)->onQueue('default');
    //         }
    //     }
    //     fclose($handle);

    //     return back()->with('success', 'File queued for validation.');
    // }
    public function upload(Request $request)
    {
        try {
            $request->validate([
                'file' => 'required|file|mimes:csv,txt'
            ]);

            $file = $request->file('file');
            \Log::info('File upload started', [
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime' => $file->getMimeType()
            ]);

            $path = $file->store('uploads');
            if (!$path) {
                throw new \Exception('Failed to store file');
            }

            $batch = Batch::create([
                'name' => 'Batch ' . now()->format('Y-m-d H:i:s'),
                'status' => 'queued',  // This must match one of the allowed statuses
                'file_path' => $path,
            ]);

            \Log::info('Batch created', [
                'batch_id' => $batch->id,
                'file_path' => $path
            ]);

            \App\Jobs\ProcessUploadedFile::dispatch($batch);

            return back()->with('success', 'File uploaded and queued for processing.');
        } catch (\Exception $e) {
            \Log::error('Upload failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Upload failed: ' . $e->getMessage());
        }
    }


    // pause/save batch
    public function saveBatch($batchId)
    {
        $batch = Batch::findOrFail($batchId);
        $batch->update(['status' => 'paused']);
        return back()->with('success', "Batch {$batch->id} has been paused and saved.");
    }

    // resume batch
    public function resumeBatch($batchId)
    {
        $batch = Batch::findOrFail($batchId);
        $batch->update(['status' => 'running']);

        // re-dispatch all pending jobs in this batch
        $pendingEmails = $batch->emails()->where('status', 'pending')->get();
        foreach ($pendingEmails as $email) {
            ValidateEmail::dispatch($email)->onQueue('default');
        }

        return back()->with('success', "Batch {$batch->id} has been resumed.");
    }

    // delete batch and all associated emails
    public function deleteBatch(Batch $batch)
    {
        try {
            // Delete all associated emails first
            $batch->emails()->delete();

            // Then delete the batch
            $batch->delete();

            return back()->with('success', "Batch {$batch->id} and all associated emails have been deleted.");
        } catch (\Exception $e) {
            return back()->with('error', "Failed to delete batch: {$e->getMessage()}");
        }
    }

    // poll statuses (AJAX)
    public function statuses(Request $request)
    {
        Log::info('Checking batch emails', [
            'batch_id' => $request->batch_id,
            'exists' => Email::where('batch_id', $request->batch_id)->exists(),
            'count' => Email::where('batch_id', $request->batch_id)->count()
        ]);

        $query = Email::where('batch_id', $request->batch_id)
            ->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status');

        $counts = $query->get();

        Log::info('Status query results:', [
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
            'results' => $counts->toArray()
        ]);

        return response()->json($counts);
    }

    // export CSV results
    public function export(Request $request)
    {
        $batchId = $request->get('batch_id');

        $query = Email::orderBy('id');

        if ($batchId) {
            $query->where('batch_id', $batchId);
        }

        $emails = $query->get();

        $filename = 'emails_export_' . ($batchId ? 'batch_' . $batchId . '_' : '') . date('Ymd_His') . '.csv';

        $response = new \Symfony\Component\HttpFoundation\StreamedResponse(function () use ($emails) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['email', 'status', 'reason', 'is_disposable', 'created_at']);

            foreach ($emails as $e) {
                fputcsv($handle, [
                    $e->email,
                    $e->status,
                    $e->reason,
                    $e->is_disposable ? 'yes' : 'no',
                    $e->created_at,
                ]);
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', "attachment; filename={$filename}");

        return $response;
    }


    public function clear(Request $request)
    {
        $batchId = $request->get('batch_id');

        if ($batchId) {
            // Delete only emails in this batch
            Email::where('batch_id', $batchId)->delete();

            return redirect()->route('emails.index', ['batch_id' => $batchId])
                ->with('success', "All emails from batch {$batchId} have been deleted successfully.");
        }

        // Fallback: delete all emails if no batch selected
        Email::truncate();

        return redirect()->route('emails.index')
            ->with('success', 'All emails have been deleted successfully.');
    }

    // delete batch and all associated emails
    // public function deleteBatchTwo($batchId)
    // {
    //     try {
    //         $batch = Batch::findOrFail($batchId);

    //         // Delete all associated emails
    //         $batch->emails()->delete();

    //         // Delete the batch itself
    //         $batch->delete();

    //         return back()->with('success', "Batch {$batchId} and all its emails have been deleted.");
    //     } catch (\Exception $e) {
    //         return back()->with('error', "Failed to delete batch: {$e->getMessage()}");
    //     }
    // }
}
