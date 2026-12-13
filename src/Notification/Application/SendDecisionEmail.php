<?php

declare(strict_types=1);

namespace App\Notification\Application;

/**
 * Message Messenger (file "async") : envoyer l'e-mail de la notification designee.
 * Ne porte QUE l'identifiant : ni adresse, ni motif, ni nom ne transitent par la file.
 */
final readonly class SendDecisionEmail
{
    public function __construct(public string $notificationId)
    {
    }
}
