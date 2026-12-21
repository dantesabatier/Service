<?php

declare(strict_types=1);

namespace Sabatier\Service;

/** @internal */
final class JSONWebTokenCoderStrategyRegistrar
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        $classes = [JSONWebTokenHS256EncoderStrategy::class, JSONWebTokenHS256DecoderStrategy::class, JSONWebTokenRS256EncoderStrategy::class, JSONWebTokenRS256DecoderStrategy::class, JSONWebTokenMLDSA44EncoderStrategy::class, JSONWebTokenMLDSA44DecoderStrategy::class, JSONWebTokenMLDSA65EncoderStrategy::class, JSONWebTokenMLDSA65DecoderStrategy::class, JSONWebTokenMLDSA87EncoderStrategy::class, JSONWebTokenMLDSA87DecoderStrategy::class];
        $factory = JSONWebTokenCoderStrategyFactory::shared();
        foreach ($classes as $class) {
            $factory->register($class);
        }
        self::$registered = true;
    }
}
