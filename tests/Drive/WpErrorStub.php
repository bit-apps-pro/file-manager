<?php

declare(strict_types=1);

if (!class_exists('WP_Error')) {
    /**
     * The smallest WP_Error the drive and backup tests need.
     */
    class WP_Error
    {
        private string $code;

        private string $message;

        /**
         * @var mixed
         */
        private $data;

        /**
         * Keeps the error code, message and data.
         *
         * @param mixed $data
         */
        public function __construct(string $code = '', string $message = '', $data = '')
        {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        /**
         * Returns the error code.
         */
        public function get_error_code(): string
        {
            return $this->code;
        }

        /**
         * Returns the error message.
         */
        public function get_error_message(): string
        {
            return $this->message;
        }

        /**
         * Returns the error data.
         *
         * @return mixed
         */
        public function get_error_data()
        {
            return $this->data;
        }
    }
}
