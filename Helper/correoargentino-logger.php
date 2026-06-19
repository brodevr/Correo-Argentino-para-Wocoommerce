<?php

defined('ABSPATH') || exit;

/**
 * Logger helper for Correo Argentino plugin.
 *
 * Writes to WooCommerce's built-in logger (WooCommerce > Estado > Registros).
 * Source/channel: 'correoargentino'
 */
class CorreoArgentinoLogger
{
    const SOURCE = 'correoargentino';

    /**
     * @return WC_Logger
     */
    private static function logger(): WC_Logger
    {
        return wc_get_logger();
    }

    /**
     * Log an informational message.
     *
     * @param string $message
     * @param array  $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::logger()->info(self::format($message, $context), ['source' => self::SOURCE]);
    }

    /**
     * Log a debug message.
     *
     * @param string $message
     * @param array  $context
     */
    public static function debug(string $message, array $context = []): void
    {
        self::logger()->debug(self::format($message, $context), ['source' => self::SOURCE]);
    }

    /**
     * Log a warning message.
     *
     * @param string $message
     * @param array  $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::logger()->warning(self::format($message, $context), ['source' => self::SOURCE]);
    }

    /**
     * Log an error message.
     *
     * @param string $message
     * @param array  $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::logger()->error(self::format($message, $context), ['source' => self::SOURCE]);
    }

    /**
     * Format message with optional context data as JSON.
     *
     * @param string $message
     * @param array  $context
     * @return string
     */
    private static function format(string $message, array $context = []): string
    {
        if (empty($context)) {
            return $message;
        }
        return $message . ' | ' . wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
