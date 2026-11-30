<?php

namespace App\Services\Notifications;

class DefaultTemplates
{
    /** Variables: {{name}} {{order_number}} {{total}} {{track_url}} {{tracking_number}} {{carrier}} {{reason}} {{payment_instructions}} {{store}} */
    public static function all(): array
    {
        return [
            'order.placed' => ['Order {{order_number}} received', "Hi {{name}},\n\nThanks for your order {{order_number}} ({{total}}).\n\n{{payment_instructions}}\nTrack it any time: {{track_url}}\n\n{{store}}"],
            'order.payment_received' => ['Payment received for {{order_number}}', "Hi {{name}},\n\nWe received your payment for order {{order_number}} ({{total}}). We'll start preparing it now.\n\nTrack it: {{track_url}}\n\n{{store}}"],
            'order.transfer_rejected' => ['Problem with your transfer for {{order_number}}', "Hi {{name}},\n\nWe could not confirm your bank transfer for order {{order_number}}.\nReason: {{reason}}\n\nYou can upload a new proof of payment or choose another payment method: {{track_url}}\n\n{{store}}"],
            'order.payment_reminder' => ['Reminder: complete payment for {{order_number}}', "Hi {{name}},\n\nYour order {{order_number}} ({{total}}) is still waiting for payment and will be released soon.\nComplete it here: {{track_url}}\n\n{{store}}"],
            'order.processing' => ['We are preparing order {{order_number}}', "Hi {{name}},\n\nOrder {{order_number}} is being prepared.\n\n{{store}}"],
            'order.shipped' => ['Order {{order_number}} has shipped', "Hi {{name}},\n\nGood news: order {{order_number}} is on its way.\nCarrier: {{carrier}}\nTracking number: {{tracking_number}}\nFollow it: {{track_url}}\n\n{{store}}"],
            'order.delivered' => ['Order {{order_number}} was delivered', "Hi {{name}},\n\nOrder {{order_number}} has been delivered. We hope you love it!\n\n{{store}}"],
            'order.cancelled' => ['Order {{order_number}} was cancelled', "Hi {{name}},\n\nOrder {{order_number}} has been cancelled.\n{{reason}}\n\n{{store}}"],
            'order.refunded' => ['Refund issued for {{order_number}}', "Hi {{name}},\n\nA refund of {{refund_amount}} was issued for order {{order_number}}.\n\n{{store}}"],
            'cart.abandoned' => ['You left something in your cart', "Hi {{name}},\n\nYour cart is waiting: {{cart_url}}\n\n{{store}}"],
            'staff.invite' => ['You have been invited to {{store}}', "Hello {{name}},\n\n{{inviter}} invited you to help run {{store}}.\nAccept the invitation: {{invite_url}}\n\nThis link expires in 72 hours."],
        ];
    }
}
