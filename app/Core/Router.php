<?php

namespace App\Core;

/**
 * Simple URL router with parameter extraction.
 */
class Router
{
    /** @var array */
    private $routes = [];

    /**
     * Register a GET route.
     *
     * @param string $pattern URL pattern (e.g., '/projects/{id}')
     * @param string $handler Controller@method string
     * @return void
     */
    public function get($pattern, $handler)
    {
        $this->addRoute('GET', $pattern, $handler);
    }

    /**
     * Register a POST route.
     *
     * @param string $pattern
     * @param string $handler
     * @return void
     */
    public function post($pattern, $handler)
    {
        $this->addRoute('POST', $pattern, $handler);
    }

    /**
     * Add a route to the routing table.
     *
     * @param string $method
     * @param string $pattern
     * @param string $handler
     * @return void
     */
    private function addRoute($method, $pattern, $handler)
    {
        // Convert {param} to named regex groups (enforce digits for *id / *Id params)
        $regex = preg_replace_callback('/\{([a-zA-Z_]+)\}/', function ($m) {
            $name = $m[1];
            if ($name === 'id' || substr($name, -2) === 'Id') {
                return '(?P<' . $name . '>[0-9]+)';
            }
            return '(?P<' . $name . '>[^/]+)';
        }, $pattern);
        $regex = '#^' . $regex . '$#';

        $this->routes[] = [
            'method' => $method,
            'pattern' => $pattern,
            'regex' => $regex,
            'handler' => $handler,
        ];
    }

    /**
     * Dispatch the current request to the matching route handler.
     *
     * @param string $method HTTP method
     * @param string $uri Request URI path
     * @return mixed
     */
    public function dispatch($method, $uri)
    {
        // Normalize URI
        $uri = '/' . trim($uri, '/');
        if ($uri !== '/') {
            $uri = rtrim($uri, '/');
        }

        // HEAD is answered like GET (the web server sends headers only);
        // uptime monitors and link checkers use HEAD.
        $matchMethod = ($method === 'HEAD') ? 'GET' : $method;

        foreach ($this->routes as $route) {
            if ($route['method'] !== $matchMethod) {
                continue;
            }

            if (preg_match($route['regex'], $uri, $matches)) {
                // Extract named parameters
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

                // Parse handler string
                list($controllerName, $actionName) = explode('@', $route['handler']);
                $controllerClass = 'App\\Controllers\\' . $controllerName;

                if (!class_exists($controllerClass)) {
                    $msg = config('debug', false) ? 'Controller not found: ' . $controllerName : 'Internal server error.';
                    $this->sendError(500, $msg);
                    return;
                }

                $controller = new $controllerClass();

                if (!method_exists($controller, $actionName)) {
                    $msg = config('debug', false) ? 'Action not found: ' . $actionName : 'Internal server error.';
                    $this->sendError(500, $msg);
                    return;
                }

                return call_user_func_array([$controller, $actionName], $params);
            }
        }

        // No route matched
        $this->sendError(404, 'Page not found');
    }

    /**
     * Send an error response.
     *
     * @param int $code HTTP status code
     * @param string $message
     * @return void
     */
    private function sendError($code, $message)
    {
        http_response_code($code);
        View::render('errors/error', [
            'code' => $code,
            'message' => $message,
        ]);
    }
}
