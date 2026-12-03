<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FinancialAccountInvitation extends Notification
{
    public function __construct(private string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Convite para uma conta financeira no Finba.se')
            ->line('Você recebeu um convite para participar de uma conta financeira no Finba.se.')
            ->action('Revisar convite', route('financial-account-invitations.show', $this->token))
            ->line('Entre com o endereço de e-mail que recebeu este convite. O convite expira em sete dias.');
    }
}
