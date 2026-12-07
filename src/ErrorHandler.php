<?php

namespace Crunz;

use Crunz\Logger\LoggerFactory;
use Crunz\Configuration\Configurable; 

class ErrorHandler extends Singleton {
    
    use Configurable;

    /**
     * Instance of the logger
     *
     * @var \Crunz\Logger
     */
    protected $logger;

    /**
     * Instance of the Mailer
     *
     * @var \Crunz\Mailer
     */
    protected $mailer;

    protected $delegateFatalErrors = false;

    /**
     * Catch Fatal Errors
     *
     */
     public function __construct()
     {
        $this->configurable();

        $this->logger = LoggerFactory::makeOne([
            'notice' => $this->config('errors_log_file'),
        ]);

        $this->mailer = new Mailer();
     }    

    /**
     * Catch Fatal Errors
     *
     * Registers a handler only to mirror non-fatal diagnostics (warnings/notices/
     * deprecations) onto STDERR as they happen, so a closure that logs several
     * diagnostics before ultimately failing still surfaces all of them in the
     * composite STDERR captured by a failed event's report. For non-suppressed errors
     * the handler returns false so PHP still populates error_get_last() for them exactly
     * as if no handler were registered: that is what lets catchErrors() below
     * independently log/email non-fatal diagnostics from a *successful* closure, where
     * nothing else ever reads the child's STDERR. Errors suppressed via @ or
     * error_reporting() are instead fully handled (return true) so they stay suppressed
     * end-to-end, matching PHP's normal semantics.
     */
    public function set($delegateFatalErrors = false)
    {
        $this->delegateFatalErrors = $delegateFatalErrors;
        if ($delegateFatalErrors) {
            set_error_handler([$this, 'reportManagedError']);
        }
        ob_start([&$this, 'catchErrors']);
    }

    public function reportManagedError($type, $message, $file, $line)
    {
        // A managed closure's own code could re-enable PHP's native diagnostic display/
        // logging (e.g. via ini_set) before raising an error. Reassert both as disabled on
        // every invocation so PHP's native handler - which still runs after this one
        // returns false - never prints or logs the raw (unsanitized) message/file itself.
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');

        if (!(error_reporting() & $type)) {
            // The error is suppressed (via @ or error_reporting()); fully handle it as a
            // no-op so it is neither reported here nor later picked up through
            // error_get_last() by catchErrors(), matching PHP's normal suppression
            // semantics.
            return true;
        }

        if (!in_array($type, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            $deprecated = in_array($type, [E_DEPRECATED, E_USER_DEPRECATED], true);
            $error = [
                'type' => $type,
                'message' => $message,
                'file' => $file,
                'line' => $line,
            ];
            fwrite(STDERR, $this->formatError($error, false, $deprecated) . PHP_EOL);
        }

        return false;
    }

    /**
     * Determine the type of the output
     *
     * @param  string $buffer
     *
     * @return Boolean
     */
    public function catchErrors($buffer)
    {
        $error = error_get_last();
        if ($error !== null) {
            $fatal = in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
            if ($fatal && $this->delegateFatalErrors) {
                fwrite(STDERR, $this->formatError($error) . PHP_EOL);
                return $buffer;
            }
            error_clear_last();
            $deprecated = in_array($error['type'], [E_DEPRECATED, E_USER_DEPRECATED], true);
            $level = $fatal ? 'error' : ($deprecated ? 'notice' : 'warning');
            $message = $this->formatError($error, $fatal, $deprecated);
            $this->logger->write($message, $level);

            // Send error as email as configured
            if ($this->config('email_errors')) {
                $this->mailer->send(
                    'Crunz: reporting PHP ' . ($fatal ? 'Fatal error' : ($deprecated ? 'deprecation' : 'warning/notice')),
                    $message
                );
            }
        }

        return $buffer;       
    }

    private function formatError(array $error, $fatal = null, $deprecated = false)
    {
        if ($fatal === null) {
            $fatal = in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        }

        $file = $this->formatErrorFile($error['file']);
        $message = str_replace($error['file'], $file, $error['message']);

        return sprintf(
            'PHP %s (type %d): %s in %s on line %d',
            $fatal ? 'fatal error' : ($deprecated ? 'deprecation' : 'warning/notice'),
            $error['type'],
            $message,
            $file,
            $error['line']
        );
    }

    private function formatErrorFile($file)
    {
        if (strpos($file, 'laravel-serializable-closure://') === 0) {
            return 'serialized-closure:' . hash('sha256', $file);
        }

        return $file;
    }

}