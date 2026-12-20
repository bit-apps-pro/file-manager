<?php

declare(strict_types=1);

if (!class_exists('WP_Error')) {
    /**
     * The smallest WP_Error the drive HTTP tests need.
     */
    class WP_Error
    {
        private string $message;

        /**
         * Keeps the error message.
         */
        public function __construct(string $code = '', string $message = '')
        {
            $this->message = $message;
        }

        /**
         * Returns the error message.
         */
        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}
