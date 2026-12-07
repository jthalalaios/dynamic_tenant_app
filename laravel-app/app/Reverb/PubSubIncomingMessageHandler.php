<?php

namespace App\Reverb;

use Laravel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;

/**
 * Reverb's Redis pub/sub handler, fixed for PHP 8.6 (laravel/reverb 1.14.0 and main are affected).
 *
 * The stock handler unserializes `application` from every message, but the metrics requests and
 * replies the nodes exchange to answer cluster-wide questions (presence rosters, "is this user
 * still connected on another node", the HTTP API's channel queries) carry none. PHP 8.6 made
 * unserialize('') emit a warning, which Laravel turns into an exception: the receiving node then
 * never answers, so with several Reverb replicas presence channels break (no roster, members
 * dropped right after joining) and HTTP API queries come back incomplete.
 *
 * A message without an application gets a serialized null instead, which is exactly what the
 * stock handler meant to work with (none of those message types reads it). Everything else is
 * the vendor code, unchanged. Remove once Reverb guards the missing key itself.
 */
class PubSubIncomingMessageHandler extends PusherPubSubIncomingMessageHandler
{
    public function handle(string $payload): void
    {
        $event = json_decode($payload, associative: true, flags: JSON_THROW_ON_ERROR);

        if (is_array($event) && ! isset($event['application'])) {
            $event['application'] = serialize(null);
            $payload = json_encode($event, JSON_THROW_ON_ERROR);
        }

        parent::handle($payload);
    }
}
