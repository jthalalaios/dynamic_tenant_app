<?php

use App\Reverb\PubSubIncomingMessageHandler;
use Laravel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use Laravel\Reverb\Servers\Reverb\Contracts\PubSubIncomingMessageHandler as PubSubIncomingMessageHandlerContract;

// Several Reverb replicas talk over Redis pub/sub. Metrics requests and replies (presence rosters,
// "is this user still connected elsewhere") carry no `application`; on PHP 8.6 Reverb's stock
// handler raised on them, which broke presence channels across nodes.

it('binds the pub/sub handler that survives messages without an application', function () {
    expect(app(PubSubIncomingMessageHandlerContract::class))->toBeInstanceOf(PubSubIncomingMessageHandler::class);
});

it('handles a metrics reply without an application, and still runs its listeners', function () {
    $handler = app(PubSubIncomingMessageHandlerContract::class);
    $received = null;
    $handler->listen('metric-key', function (array $event) use (&$received) {
        $received = $event['payload'];
    });

    $handler->handle(json_encode(['type' => 'metric-key', 'payload' => ['connections' => 1]]));

    expect($received)->toBe(['connections' => 1]);
});

it('documents why the override exists: the stock handler fails on such a message', function () {
    (new PusherPubSubIncomingMessageHandler)->handle(json_encode(['type' => 'metric-key', 'payload' => []]));
})->throws(ErrorException::class)->skip(PHP_VERSION_ID < 80600, 'unserialize("") only warns from PHP 8.6');

it('publishes to Reverb with short timeouts, so a hung node cannot hold a PHP worker', function () {
    $config = config('broadcasting.connections.reverb');

    expect($config['client_options']['connect_timeout'])->toBeLessThanOrEqual(5)
        ->and($config['client_options']['timeout'])->toBeLessThanOrEqual(10)
        ->and($config['options']['timeout'])->toBe($config['client_options']['timeout']);
});
