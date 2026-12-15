<?php

if (!defined('_COOKIE_KEY_')) {
    define('_COOKIE_KEY_', 'test-cookie-key');
}

if (!class_exists('Configuration', false)) {
    // Only get() is stubbed; the tests seed values through $values.
    class Configuration
    {
        public static $values = array();

        public static function get($key)
        {
            return array_key_exists($key, self::$values) ? self::$values[$key] : false;
        }
    }
}
