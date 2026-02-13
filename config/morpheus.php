<?php

return [

    // Models whose guest records are transferred: class names, and directories
    // to search for models that use Morpheus\HasGuestOwnership. Directories must
    // be inside a PSR-4 autoload directory. null searches app/Models.
    'models' => null,

    // The guest token travels in this header, for clients that send it (empty at
    // first), or else in this cookie. The header wins when both are sent.
    // null turns either off.
    'header' => 'X-Guest-Token',
    'cookie' => 'morpheus_guest',

    // Minutes a token is valid. Each response renews it.
    'token_lifetime' => 60 * 24 * 30,

    // Minutes the guest cookie lives after the visitor's last request.
    'cookie_lifetime' => 60 * 24 * 30,

    // A Morpheus\Contracts\GuestIdentifier class that replaces the header and
    // cookie. It can wrap Morpheus\Http\HeaderCookieIdentifier.
    'identifier' => null,

    // Middleware groups that identify guests. [] to add the
    // Morpheus\Http\Middleware\IdentifyGuest middleware yourself.
    'middleware' => ['web', 'api'],

    // Guards checked, in order, for a logged-in user. Guards your app doesn't
    // define are skipped. On routes for users of other guards, such as an admin
    // panel, add Morpheus\Http\Middleware\WithoutGuests so no guest is created.
    'guards' => ['web', 'sanctum', 'api'],

    // Transfer the guest when a user logs in on one of the guards above or, for
    // token logins, on their first request that still sends a guest ID. false
    // to call Morpheus::guest()?->transferTo($user) yourself.
    'auto_transfer' => true,

    // Run each transfer in a database transaction. false for databases without
    // transactions, like a standalone MongoDB.
    'transactions' => true,

    // Cache store for the transfer locks. null uses the default store; with
    // several servers, it must be one they share, and it must support locks.
    'lock_store' => null,

    // Seconds a transfer may hold its locks. A transfer still running when they
    // expire rolls back and fails. Inside your own database transaction, the
    // locks are held until it ends, so it must end within this time too.
    'lock_seconds' => 60,

    // Seconds a transfer waits for another transfer of the same guest or user.
    'lock_wait_seconds' => 10,

];
