<?php

namespace App\Events;

use App\Models\Email;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EmailUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $email;

    public function __construct(Email $email)
    {
        $this->email = $email;
    }

    public function broadcastOn()
    {
        return new Channel('emails');
    }

    public function broadcastWith()
    {
        return [
            'email' => [
                'id' => $this->email->id,
                'email' => $this->email->email,
                'status' => $this->email->status,
                'is_disposable' => $this->email->is_disposable,
                'reason' => $this->email->reason,
                'batch_id' => $this->email->batch_id,
                'created_at_diff' => $this->email->created_at->diffForHumans(),
            ]
        ];
    }
}
