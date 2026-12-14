<?php

namespace OrderFlow\Messaging;

final class RabbitMQConfig
{
    public static function host(): string
    {
        return (string) env('RABBITMQ_HOST', 'rabbitmq');
    }

    public static function port(): int
    {
        return (int) env('RABBITMQ_PORT', 5672);
    }

    public static function user(): string
    {
        return (string) env('RABBITMQ_USER', 'guest');
    }

    public static function password(): string
    {
        return (string) env('RABBITMQ_PASSWORD', 'guest');
    }

    public static function vhost(): string
    {
        return (string) env('RABBITMQ_VHOST', '/');
    }

    public static function exchange(): string
    {
        return (string) env('RABBITMQ_EXCHANGE', 'commerce.events');
    }
}
