<?php

namespace Crunz;

use Symfony\Component\Process\ProcessUtils;

class Schedule
{
    /**
     * All of the events on the schedule.
     *
     * @var array
     */
    protected $events = [];

    /**
     * The array of callbacks to be run before all the events are finished
     *
     * @var array
     */
    protected $beforeCallbacks = [];

    /**
     * The array of callbacks to be run after all the event is finished.
     *
     * @var array
     */
    protected $afterCallbacks = [];

    /**
     * The array of callbacks to call in case of an error.
     * @var array
     */
    protected $errorCallbacks = [];

    /**
     * Add a new event to the schedule object.
     *
     * @param  string  $command
     *
     * @param  array  $parameters
     *
     * @return \Crunz\Event
     */
    public function run($command, array $parameters = [])
    {
        if (is_string($command) && count($parameters)) {
            $command .= ' ' . $this->compileParameters($parameters);
        }

        if ($command instanceof \Closure) {
            $command = $this->detachLeakedCommandScope($command);
        }

        $this->events[] = $event = new Event($this->id(), $command);

        return $event;
    }

    /**
     * Detach a closure from an accidentally inherited Console\Command scope.
     *
     * A task file is loaded via `require` from inside a
     * Console\Command::execute() method so that the file's top-level code
     * can read $this->arguments (e.g. db/client_url). A side effect of
     * PHP's require/include semantics is that any closure literal defined
     * in that file silently inherits the executing method's $this and
     * class scope, even though task closures never rely on it (they
     * capture what they need via `use (...)`).
     *
     * This was harmless before PHP 8.4: laravel/serializable-closure only
     * used the leaked scope's namespace when ReflectionFunction::getName()
     * returned exactly '{closure}', which anonymous closures always did.
     * PHP 8.4 changed closures to report a unique name
     * ('{closure:file:line}'), so that check is never true anymore, and
     * the library now always substitutes the leaked scope's namespace for
     * the closure's own (correctly empty/global) namespace. Any
     * unqualified class reference inside the closure (e.g. an
     * application model referenced without a leading backslash) is then
     * rewritten under that scope's namespace and fails to resolve when
     * unserialized in the child process.
     *
     * Only closures whose leaked scope is one of Crunz's own Command
     * classes are detached; closures deliberately bound to an
     * application object (e.g. returned from one of its methods) keep
     * their binding untouched.
     *
     * @param  \Closure $command
     *
     * @return \Closure
     */
    private function detachLeakedCommandScope(\Closure $command)
    {
        $scope = (new \ReflectionFunction($command))->getClosureScopeClass();

        if (null === $scope || 0 !== strpos($scope->getName(), 'Crunz\\Console\\Command\\')) {
            return $command;
        }

        return \Closure::bind($command, null, null);
    }

    /**
     * Generate a unique task id
     *
     * @return string
     */
    protected function id()
    {
        while (true) {
            $id = uniqid();
            if (!array_key_exists($id, $this->events)) {
                return $id;
            }
        }
    }

    /**
     * Compile parameters for a command.
     *
     * @param  array  $parameters
     *
     * @return string
     */
    protected function compileParameters(array $parameters)
    {    
        return implode(' ', array_map(function($value, $key) {
            return is_numeric($key) ? $value : $key . '=' . (is_numeric($value) ? $value : ProcessUtils::escapeArgument($value));
        }, $parameters, array_keys($parameters)));
    }

    /**
     * Register a callback to ping a given URL before the job runs.
     *
     * @param  string  $url
     *
     * @return $this
     */
    public function pingBefore($url)
    {
        return $this->before(function () use ($url) {
            (new HttpClient)->get($url);
        });
    }

    /**
     * Register a callback to ping a given URL after the job runs.
     *
     * @param  string  $url
     *
     * @return $this
     */
    public function thenPing($url)
    {
        return $this->then(function () use ($url) {
            (new HttpClient)->get($url);
        });
    }

    /**
     * Register a callback to be called before the operation.
     *
     * @param  \Closure  $callback
     *
     * @return $this
     */
    public function before(\Closure $callback)
    {
        $this->beforeCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @param  \Closure  $callback
     *
     * @return $this
     */
    public function after(\Closure $callback)
    {
        return $this->then($callback);
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @param  \Closure  $callback
     *
     * @return $this
     */
    public function then(\Closure $callback)
    {
        $this->afterCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to call in case of an error
     *
     * @param  \Closure $callback
     *
     * @return $this
     */
    public function onError(\Closure $callback)
    {
        $this->errorCallbacks[] = $callback;

        return $this;
    }


    /**
     * Return all registered before callbacks
     *
     * @return array
     */
    public function beforeCallbacks()
    {
        return $this->beforeCallbacks;
    }

    /**
     * Return all registered after callbacks
     *
     * @return array
     */
    public function afterCallbacks()
    {
        return $this->afterCallbacks;
    }

    /**
     * Return all registered error callbacks
     *
     * @return array
     */
    public function errorCallbacks()
    {
        return $this->errorCallbacks;
    }

    /**
     * Get or set the events of the schedule object
     *
     * @param  array $events
     *
     * @return array
     */
    public function events(Array $events = null)
    {
        if (!is_null($events)) {
            return $this->events = $events;
        }
        
        return $this->events;
    }

    /**
     * Get all of the events on the schedule that are due.
     *
     * @return array
     */
    public function dueEvents()
    {   
        return array_filter($this->events, function ($event) {
            return $event->isDue();
        });
    }

    /**
     * Dismiss an event after it is finished
     *
     * @param  int $key
     *
     * @return $this
     */
    public function dismissEvent($key)
    {
        unset($this->events[$key]);

        return $this;
    }
}
