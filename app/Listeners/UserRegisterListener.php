<?php

namespace App\Listeners;

use App\Events\UserRegisterEvent;
use App\Services\SpadSmsService;

class UserRegisterListener
{
    /**
     * Create the event listener.
     *
     * @return void
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     *
     * @param  \App\Events\UserRegisterEvent  $event
     * @return void
     */
    public function handle(UserRegisterEvent $event)
    {
        $user = $event->user;
        $userId = (int) $user->getKey();
        // Keep the manager's network call off the signup response path.
        app()->terminating(static function () use ($userId) {
            app(SpadSmsService::class)->notifyNewRegistration($userId);
        });
        app(SpadSmsService::class)->notify(
            'registration',(string)$user->mobile,[], 'registration:'.$user->id
        );
    }
}
