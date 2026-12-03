<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public Order $order;
    public ?string $guestAccessUrl = null;

    public function __construct(Order $order, ?string $guestAccessToken = null)
    {
        $this->order = $order->loadMissing('items');
        if (!empty($guestAccessToken)) {
            $frontendUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/');
            $this->guestAccessUrl = $frontendUrl
                . '/order-confirmed?order_number=' . urlencode($this->order->order_number)
                . '#access_token=' . urlencode($guestAccessToken);
        }
    }

    public function envelope(): Envelope
    {
        $storeName = Setting::get('store_name', 'INHALIQ');
        return new Envelope(
            subject: "Order Confirmed #{$this->order->order_number} - {$storeName}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order_confirmation',
            with: [
                'order' => $this->order,
                'items' => $this->order->items,
                'guestAccessUrl' => $this->guestAccessUrl,
            ],
        );
    }
}
