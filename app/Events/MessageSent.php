<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// ShouldBroadcast était importé mais jamais implémenté : broadcast() ne
// pousse réellement l'événement vers le driver de diffusion (Reverb) QUE si
// l'événement implémente cette interface - sans elle, l'appel se comportait
// comme un simple événement en mémoire, sans effet réseau. Concrètement, le
// chat "temps réel" ne l'était pas : un message n'apparaissait chez le
// destinataire qu'au prochain rechargement de la page, jamais en direct.
class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(public readonly Message $message) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(
                'chat.' . $this->message->group_id .
                '.' . min($this->message->sender_id, $this->message->receiver_id) .
                '.' . max($this->message->sender_id, $this->message->receiver_id)
            ),
        ];
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'body' => $this->message->body,
            'sender_id' => $this->message->sender_id,
            'sender_name' => $this->message->sender->display_name,
            'created_at' => $this->message->created_at->format('H:i'),
        ];
    }
}
